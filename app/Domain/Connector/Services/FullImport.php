<?php

declare(strict_types=1);

namespace Leantime\Domain\Connector\Services;

use Illuminate\Support\Facades\Cache;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Domain\Connector\Repositories\FullImport as FullImportRepository;
use Leantime\Domain\Setting\Services\SettingCache;

/**
 * Brings the rows of a full export into an empty Leantime.
 *
 * Everything keeps its id, so whatever points at something else still does. That is only possible when
 * nothing is there yet. Nobody has a password afterwards.
 *
 * Carries no @api tags on purpose: it writes past all permissions and is only for setting up a Leantime.
 */
class FullImport
{
    private const BATCH = 500;

    /** @var array<string, array<int, array<string, mixed>>> Rows that wait to be written, by table. */
    private array $waiting = [];

    /** @var array<int, string> The settings that were written. */
    private array $settings = [];

    public function __construct(
        private readonly FullImportRepository $repository,
        private readonly SettingCache $settingCache,
    ) {}

    /**
     * Writes all rows, or none when anything goes wrong.
     *
     * @param  iterable<string, array<string, mixed>>  $rows  The rows of the file, each with its section as the key.
     * @param  array<string, array{table: string, fields: array<string, string>}>  $sections  What a section and its fields are in the database.
     * @param  string  $settings  A regular expression for the settings that may be imported.
     * @param  string  $from  The address the file comes from. Links and images in texts lead there.
     * @param  string  $to  The address of this Leantime.
     * @return array{imported: array<string, int>, skipped: array<string, int>} Numbers of rows by section. Skipped are the ones this Leantime has no place for.
     *
     * @throws ValidationException When there is data already, or a row is not as it should be.
     */
    public function bringIn(iterable $rows, array $sections, string $settings, string $from, string $to): array
    {
        $this->waiting = [];
        $this->settings = [];

        try {
            return $this->repository->allOrNothing(fn (): array => $this->write($rows, $sections, $settings, rtrim($from, '/'), rtrim($to, '/')));
        } finally {
            $this->forgetSettings();
        }
    }

    /**
     * @param  iterable<string, array<string, mixed>>  $rows
     * @param  array<string, array{table: string, fields: array<string, string>}>  $sections
     * @return array{imported: array<string, int>, skipped: array<string, int>}
     */
    private function write(iterable $rows, array $sections, string $settings, string $from, string $to): array
    {
        $tables = array_diff(array_column($sections, 'table'), ['zp_settings']);
        foreach ($tables as $table) {
            if (! $this->repository->isEmpty($table)) {
                throw self::refuse('not_empty');
            }
        }

        $limits = array_map($this->repository->textLimits(...), array_combine($tables, $tables));
        $imported = [];
        $skipped = [];
        $highest = 0;
        foreach ($rows as $section => $row) {
            if (! isset($sections[$section]) || ($section === 'settings' && preg_match($settings, (string) ($row['key'] ?? '')) !== 1)) {
                $skipped[$section] = ($skipped[$section] ?? 0) + 1;

                continue;
            }

            $record = self::record($sections[$section]['fields'], $row, $from, $to, $limits[$sections[$section]['table']] ?? []);
            match ($section) {
                'settings' => $this->saveSetting($record['key'], $record['value'] ?? null),
                'people' => $this->add($sections[$section]['table'], self::person($record)),
                'files' => $this->add($sections[$section]['table'], self::file($record, $row)),
                'boards' => $this->add($sections[$section]['table'], self::board($record)),
                default => $this->add($sections[$section]['table'], $record),
            };
            $highest = max($highest, self::highestReference($section, $row));
            if ($section === 'projects') {
                $this->keepStatuses($row);
            }
            $imported[$section] = ($imported[$section] ?? 0) + 1;
        }

        array_map($this->writeWaiting(...), array_keys($this->waiting));
        foreach ($tables as $table) {
            $this->repository->continueIds($table, $highest);
        }

        return ['imported' => $imported, 'skipped' => $skipped];
    }

    /**
     * The highest id of something else that a row names. What it names can be deleted already, and nothing new
     * may get that id: it would take over the comments, history, links or settings.
     *
     * @param  array<string, mixed>  $row
     */
    private static function highestReference(string $section, array $row): int
    {
        $ids = array_filter($row, fn (string $name): bool => str_ends_with($name, 'Id'), ARRAY_FILTER_USE_KEY);
        if ($section === 'links') {
            array_push($ids, $row['from'] ?? null, $row['to'] ?? null);
        }
        if ($section === 'todoHistory' && in_array($row['field'] ?? null, ['editors', 'project'], true)) {
            $ids[] = $row['value'] ?? null;
        }
        if ($section === 'settings' && preg_match('/^(?:user|project)settings\.(\d+)\./', (string) $row['key'], $found) === 1) {
            $ids[] = $found[1];
        }
        if ($section === 'settings') {
            $value = $row['value'] ?? null;
            array_push($ids, ...match (true) {
                $row['key'] === 'companysettings.defaultClientId' => [$value],
                // A list of projects, and a level for each project.
                is_array($value) && str_ends_with($row['key'], '.projectMutedNotifications') => array_values($value),
                is_array($value) && str_ends_with($row['key'], '.projectNotificationLevels') => array_keys($value),
                default => [],
            });
        }
        // Higher numbers don't fit in an id column, so they can't be one.
        $ids = array_filter($ids, fn (mixed $id): bool => is_numeric($id) && $id > 0 && $id < 2 ** 31 - 1);

        return $ids === [] ? 0 : (int) max($ids);
    }

    /**
     * A row of the file as a row of the table.
     *
     * @param  array<string, string>  $fields  "name in the file" => "column" or "kind:column".
     * @param  array<string, mixed>  $row
     * @param  array<string, int>  $limits  How many characters fit in a column.
     * @return array<string, mixed>
     */
    private static function record(array $fields, array $row, string $from, string $to, array $limits = []): array
    {
        $record = [];
        foreach ($fields as $name => $field) {
            [$kind, $column] = str_contains($field, ':') ? explode(':', $field, 2) : ['', $field];
            $name .= in_array($kind, ['person', 'project'], true) ? 'Id' : '';
            // An export of an older Leantime doesn't have the newest fields.
            if (! array_key_exists($name, $row)) {
                continue;
            }

            $value = $row[$name];
            $record[$column] = match (true) {
                $value === null => null,
                $kind === 'date' => self::date($value),
                // A text was stored as it is. Everything else is read back from JSON.
                $kind === 'data' => is_string($value) ? $value : json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR),
                ! is_scalar($value) => throw self::refuse('damaged'),
                is_string($value) => self::moveAddresses($value, $from, $to, $limits[$column] ?? PHP_INT_MAX),
                default => $value,
            };
        }

        return $record;
    }

    /**
     * API keys come without their login, because it is part of the key. They stay as inactive accounts, so
     * what they did still has a name.
     *
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    private static function person(array $record): array
    {
        if (($record['username'] ?? null) === null) {
            $record['username'] = 'api-key-'.$record['id'];
            $record['status'] = '0';
        }
        // Empty means switched off as well, but PostgreSQL doesn't take an empty one.
        foreach (['status', 'role'] as $column) {
            if (($record[$column] ?? '0') === '') {
                $record[$column] = '0';
            }
        }

        // No password is right for an empty one.
        return $record + ['password' => ''];
    }

    /**
     * A private notebook belongs to no project. That is stored as -1, and only then it is shown.
     *
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    private static function board(array $record): array
    {
        return ($record['type'] ?? null) === 'notes' && ($record['projectId'] ?? null) === null ? ['projectId' => -1] + $record : $record;
    }

    /**
     * The stored name is used as a path later, so it has to be the name of the file in the ZIP.
     *
     * @param  array<string, mixed>  $record
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function file(array $record, array $row): array
    {
        $stored = ($record['encName'] ?? '').'.'.($record['extension'] ?? '');
        if (preg_match('#[/\\\\\x00-\x1f]#', $stored) === 1 || ! in_array($row['file'] ?? null, [null, 'files/'.$stored], true)) {
            throw self::refuse('damaged');
        }

        return $record;
    }

    /**
     * Stores the to-do statuses of a project that has its own. The others have those of every new project,
     * so nothing is stored for them and they stay in everyone's language.
     *
     * @param  array<string, mixed>  $project  The row of the file.
     */
    private function keepStatuses(array $project): void
    {
        $own = $project['ownStatuses'] ?? false;
        $statuses = $project['statuses'] ?? [];
        if (! is_bool($own) || ! is_array($statuses) || ($own && $statuses === [])) {
            throw self::refuse('damaged');
        }
        if (! $own) {
            return;
        }

        $labels = [];
        foreach ($statuses as $status) {
            $id = is_array($status) ? $status['id'] ?? null : null;
            if (! is_int($id) || isset($labels[$id]) || ! is_string($status['name'] ?? null) || $status !== array_filter($status, fn (mixed $value): bool => $value === null || is_scalar($value))) {
                throw self::refuse('damaged');
            }
            // Older statuses don't have all of these, but everything that shows them needs them.
            $labels[$id] = [
                'name' => $status['name'],
                'class' => (string) ($status['class'] ?? 'label-default'),
                'statusType' => (string) ($status['statusType'] ?? 'NEW'),
                'kanbanCol' => $status['kanbanCol'] ?? false,
                'sortKey' => (int) ($status['sortKey'] ?? count($labels) + 1),
            ];
        }

        // Not with saveStateLabels(): it puts them in the cache before it is certain that they stay.
        $this->saveSetting('projectsettings.'.$project['id'].'.ticketlabels', serialize($labels));
    }

    public function saveSetting(string $key, ?string $value): void
    {
        $this->repository->saveSetting($key, $value);
        $this->settings[] = $key;
    }

    /** @param  array<string, mixed>  $record */
    private function add(string $table, array $record): void
    {
        // Rows are written together by the columns of the first one, so the others need the same.
        if (array_keys($this->waiting[$table][0] ?? $record) !== array_keys($record)) {
            $this->writeWaiting($table);
        }

        $this->waiting[$table][] = $record;
        if (count($this->waiting[$table]) === self::BATCH) {
            $this->writeWaiting($table);
        }
    }

    private function writeWaiting(string $table): void
    {
        if (($this->waiting[$table] ?? []) !== []) {
            $this->repository->insert($table, $this->waiting[$table]);
            $this->waiting[$table] = [];
        }
    }

    /**
     * Also forget these when the settings are forgotten: what the caches have of rows that were deleted.
     *
     * @param  array<int, string>  $keys
     */
    public function changed(array $keys): void
    {
        array_push($this->settings, ...$keys);
    }

    /** Makes every request read the settings from the database again. For after the transaction. */
    public function forgetSettings(): void
    {
        foreach ($this->settings as $key) {
            $this->settingCache->forget($key);
            Cache::forget($key);
        }
    }

    /** Links to the old Leantime lead to this one, but not those to https://old.test.example or another port. */
    private static function moveAddresses(string $text, string $from, string $to, int $limit): string
    {
        if ($from === '' || ! str_contains($text, $from)) {
            return $text;
        }

        $moved = preg_replace_callback('/'.preg_quote($from, '/').'(?![\w@%-]|\.\w|:\d)/', fn (): string => $to, $text) ?? throw self::refuse('damaged');

        // An old address is better than a text that is cut off.
        return mb_strlen($moved) > $limit ? $text : $moved;
    }

    /** 2027-01-04T09:00:00Z as the database has it. */
    private static function date(mixed $value): string
    {
        if (! is_string($value) || preg_match('/^((\d{4})-(\d\d)-(\d\d))T((?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d)Z$/D', $value, $parts) !== 1 || ! checkdate((int) $parts[3], (int) $parts[4], (int) $parts[2])) {
            throw self::refuse('damaged');
        }

        return $parts[1].' '.$parts[5];
    }

    private static function refuse(string $why): ValidationException
    {
        return new ValidationException(['file' => ['notification.full_import_'.$why]]);
    }
}

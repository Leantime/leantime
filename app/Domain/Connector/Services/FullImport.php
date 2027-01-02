<?php

declare(strict_types=1);

namespace Leantime\Domain\Connector\Services;

use Illuminate\Support\Facades\Cache;
use Leantime\Core\Auth\Permissions\PermissionRepository;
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

    /** Rows are written together up to this many bytes. A database refuses a statement that is too long, some from 4 MB on. */
    private const BATCH_BYTES = 1024 * 1024;

    /** The key of the role that can only read. */
    private const READ_ONLY = '5';

    /** The level of a manager. From here on a person's own role counts in every project. */
    private const COUNTS_EVERYWHERE = 30;

    /** The lowest key of a built-in role that can change everything. */
    private const ADMIN = 40;

    /** Columns that say who or what something is. They stay as they are in the file, also when the old address is in them. */
    private const NO_TEXT = [
        'username', 'source', 'role', 'projectRole', 'status', 'roleKey', 'baseRole', 'encName', 'extension', 'key', 'type', 'box', 'module',
        'kind', 'state', 'changeType', 'entityAType', 'entityBType', 'relationship',
    ];

    /** @var array<string, array<int, array<string, mixed>>> Rows that wait to be written, by table. */
    private array $waiting = [];

    /** @var array<string, int> How many bytes wait to be written, by table. */
    private array $waitingBytes = [];

    /** @var array<int, array{name: string, key: string|null, level: mixed}> The custom roles of the file by their key there, with their key here. */
    private array $roles = [];

    /** @var array<string, array<int, int>> Who had a role that isn't here, by its name. */
    private array $missingRoles = [];

    /** @var array<string, string> The names of the custom roles that are here too, and that somebody has. */
    private array $foundRoles = [];

    /** @var array<int, true> People who can only read, in their projects too. */
    private array $readOnlyEverywhere = [];

    /** @var array<int, true> Accounts that are an API key. */
    private array $apiKeys = [];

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
     * @return array{imported: array<string, int>, skipped: array<string, int>, missingRoles: array<string, array<int, int>>, foundRoles: array<int, string>} Numbers of rows by section. Skipped are the ones this Leantime has no place for. Missing roles have the ids of the people who can only read now.
     *
     * @throws ValidationException When there is data already, or a row is not as it should be.
     */
    public function bringIn(iterable $rows, array $sections, string $settings, string $from, string $to): array
    {
        $this->waiting = $this->waitingBytes = [];
        $this->settings = [];
        $this->forgetRoles();

        try {
            return $this->repository->allOrNothing(fn (): array => $this->write($rows, $sections, $settings, rtrim($from, '/'), rtrim($to, '/')));
        } finally {
            $this->forgetSettings();
        }
    }

    /**
     * @param  iterable<string, array<string, mixed>>  $rows
     * @param  array<string, array{table: string, fields: array<string, string>}>  $sections
     * @return array{imported: array<string, int>, skipped: array<string, int>, missingRoles: array<string, array<int, int>>, foundRoles: array<int, string>}
     */
    private function write(iterable $rows, array $sections, string $settings, string $from, string $to): array
    {
        $tables = array_diff(array_column($sections, 'table'), ['zp_settings', 'zp_roles']);
        foreach ($tables as $table) {
            if (! $this->repository->isEmpty($table)) {
                throw self::refuse('not_empty');
            }
        }

        $limits = array_map($this->repository->textLimits(...), array_combine($tables, $tables));
        $imported = [];
        $skipped = [];
        $highest = 0;
        $rolesHere = $this->repository->customRoles();
        foreach ($rows as $section => $row) {
            if (! isset($sections[$section]) || ($section === 'settings' && preg_match($settings, (string) ($row['key'] ?? '')) !== 1)) {
                $skipped[$section] = ($skipped[$section] ?? 0) + 1;

                continue;
            }

            if ($section === 'roles') {
                $this->findRole($row, $rolesHere);

                continue;
            }

            if ($section === 'settings' && ! self::isSafeColor($row)) {
                $skipped[$section] = ($skipped[$section] ?? 0) + 1;

                continue;
            }

            $record = self::record($sections[$section]['fields'], $row, $from, $to, $limits[$sections[$section]['table']] ?? []);
            match ($section) {
                'settings' => $this->saveSetting($record['key'], $record['value'] ?? null),
                'people' => $this->add($sections[$section]['table'], $this->withRole(self::person($record))),
                'projectMembers' => $this->add($sections[$section]['table'], $this->withProjectRole($record)),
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

        return ['imported' => $imported, 'skipped' => $skipped, 'missingRoles' => $this->missingRoles, 'foundRoles' => array_values($this->foundRoles)];
    }

    /**
     * Who could do what after an import, so the owner can be told before it. Nothing is written.
     *
     * @param  \Closure(\Closure(string, array<string, mixed>): void): void  $read  Calls what it gets with the section and the content of every row.
     * @return array{missingRoles: array<string, array<int, int>>, admins: array<int, string>} The ids of the people with a custom role that isn't here, by its name. And everyone who would be an admin or owner, by id.
     */
    public function rolesBefore(\Closure $read): array
    {
        $this->forgetRoles();
        $admins = [];
        $rolesHere = $this->repository->customRoles();
        $adminRoles = array_column(array_filter($rolesHere, fn (array $role): bool => $role['level'] >= self::ADMIN || in_array($role['baseRole'], ['admin', 'owner'], true)), 'key');
        $read(function (string $section, array $row) use ($rolesHere, $adminRoles, &$admins): void {
            if ($section === 'people') {
                $person = $this->withRole(['id' => $row['id'], 'role' => $row['role'] ?? null, 'source' => $row['accountType'] ?? null]);
                $role = is_scalar($person['role']) ? (int) $person['role'] : 0;
                if (! isset($this->apiKeys[$row['id']]) && (self::isCustomRole($role) ? in_array($role, $adminRoles) : $role >= self::ADMIN)) {
                    $admins[$row['id']] = self::nameOf($row);
                }

                return;
            }

            match ($section) {
                'roles' => $this->findRole($row, $rolesHere),
                'projectMembers' => $this->withProjectRole(['userId' => $row['personId'] ?? null, 'projectRole' => $row['role'] ?? null]),
                default => null,
            };
        });

        return ['missingRoles' => $this->missingRoles, 'admins' => $admins];
    }

    /** @param  array<string, mixed>  $person  A person of the file. */
    private static function nameOf(array $person): string
    {
        $texts = array_map(fn (string $field): string => is_string($person[$field] ?? null) ? trim($person[$field]) : '', ['firstName', 'lastName', 'email']);
        // Nobody sees control characters, but they can change how the rest looks.
        $texts = array_map(fn (string $text): string => trim((string) preg_replace('/\p{C}+/u', '', $text)), $texts);
        $name = trim($texts[0].' '.$texts[1]);

        // A long name must not push the address out.
        return $name === '' ? $texts[2] : mb_substr($name, 0, 100).' ('.$texts[2].')';
    }

    private function forgetRoles(): void
    {
        $this->roles = $this->missingRoles = $this->foundRoles = $this->readOnlyEverywhere = $this->apiKeys = [];
    }

    /**
     * Looks for the same custom role here. Its key can be another one, and the same key another role. The same
     * name isn't enough when it is based on another role: then it can allow more.
     *
     * @param  array<string, mixed>  $role  The row of the file.
     * @param  array<int, array{key: int, name: string, baseRole: string}>  $rolesHere
     */
    private function findRole(array $role, array $rolesHere): void
    {
        $key = $role['key'] ?? null;
        $name = ($role['name'] ?? null) ?: ($role['internalName'] ?? null);
        if (! is_int($key) || ! self::isCustomRole($key)) {
            return;
        }
        if (! is_string($name)) {
            throw self::refuse('damaged');
        }

        $same = array_filter($rolesHere, fn (array $here): bool => mb_strtolower($here['name']) === mb_strtolower($name) && $here['baseRole'] === ($role['baseRole'] ?? null));
        $this->roles[$key] = ['name' => $name, 'key' => $same === [] ? null : (string) reset($same)['key'], 'level' => $role['level'] ?? null];
    }

    /**
     * Gives a person the same custom role as before, or the one that can only read when it isn't here.
     * Built-in roles have the same key everywhere.
     *
     * @param  array<string, mixed>  $person
     * @return array<string, mixed>
     */
    private function withRole(array $person): array
    {
        $id = (int) $person['id'];
        if (self::isApiKey($person['source'] ?? null)) {
            $this->apiKeys[$id] = true;
        }
        $stored = $person['role'] ?? null;
        if (! self::isCustomRole($stored)) {
            return $person;
        }

        $person['role'] = $this->roleHere((int) $stored, $id);
        // From manager on, the own role counts in every project, whatever the project says. Without it, a project
        // role that never counted would.
        $level = $this->roles[(int) $stored]['level'] ?? null;
        if ($person['role'] === self::READ_ONLY && (! is_int($level) || $level >= self::COUNTS_EVERYWHERE)) {
            $this->readOnlyEverywhere[$id] = true;
        }

        return $person;
    }

    /**
     * The same for the role in a project.
     *
     * @param  array<string, mixed>  $member
     * @return array<string, mixed>
     */
    private function withProjectRole(array $member): array
    {
        $person = (int) ($member['userId'] ?? 0);
        $stored = $member['projectRole'] ?? null;
        if (self::isCustomRole($stored)) {
            $member['projectRole'] = $this->roleHere((int) $stored, $person);
        }
        // Nobody can be an admin or owner of only a project. As a number Leantime ignores it, but not as a name.
        if (is_string($stored) && in_array(strtolower(trim($stored)), ['admin', 'owner'], true)) {
            $member['projectRole'] = '';
        }

        return isset($this->readOnlyEverywhere[$person]) ? ['projectRole' => self::READ_ONLY] + $member : $member;
    }

    /** The key a custom role of the file has here. Not an empty one without it: then the person's own role would count in a project. */
    private function roleHere(int $key, int $person): string
    {
        $name = $this->roles[$key]['name'] ?? (string) $key;
        $here = $this->roles[$key]['key'] ?? null;
        if (! isset($this->apiKeys[$person])) {
            $here === null ? $this->missingRoles[$name][$person] = $person : $this->foundRoles[$name] = $name;
        }

        return $here ?? self::READ_ONLY;
    }

    /** MySQL compares without upper case, accents and spaces at the end, so nothing may only look like "api". */
    private static function isApiKey(mixed $source): bool
    {
        if (is_string($source) && preg_match('/[^\x20-\x7e]/', $source) === 1) {
            throw self::refuse('damaged');
        }

        return is_string($source) && strtolower(trim($source)) === 'api';
    }

    private static function isCustomRole(mixed $key): bool
    {
        return is_numeric($key) && $key > PermissionRepository::CUSTOM_ROLE_KEY_OFFSET;
    }

    /**
     * The company colors become a part of the CSS of every page.
     *
     * @param  array<string, mixed>  $row
     */
    private static function isSafeColor(array $row): bool
    {
        $value = $row['value'] ?? '';

        return ! in_array(strtolower($row['key']), ['companysettings.primarycolor', 'companysettings.secondarycolor', 'companysettings.maincolor'], true)
            || $value === '' || (is_scalar($value) && preg_match('/^#?[0-9a-f]{3,8}$/iD', (string) $value) === 1);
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
                is_string($value) && ! in_array($column, self::NO_TEXT, true) => self::moveAddresses($value, $from, $to, $limits[$column] ?? PHP_INT_MAX),
                default => $value,
            };
        }

        return $record;
    }

    /**
     * API keys come without their login, because it is part of the key. They stay as inactive accounts, so
     * what they did still has a name. The list of people doesn't show them, so one that says it has a login
     * must not get it: nobody would see that someone can sign in with it.
     *
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    private static function person(array $record): array
    {
        if (($record['username'] ?? null) === null || self::isApiKey($record['source'] ?? null)) {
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
        $bytes = array_sum(array_map(fn (mixed $value): int => is_string($value) ? strlen($value) : 0, $record));
        if (array_keys($this->waiting[$table][0] ?? $record) !== array_keys($record) || ($this->waitingBytes[$table] ?? 0) + $bytes > self::BATCH_BYTES) {
            $this->writeWaiting($table);
        }

        $this->waiting[$table][] = $record;
        $this->waitingBytes[$table] = ($this->waitingBytes[$table] ?? 0) + $bytes;
        if (count($this->waiting[$table]) === self::BATCH) {
            $this->writeWaiting($table);
        }
    }

    private function writeWaiting(string $table): void
    {
        if (($this->waiting[$table] ?? []) !== []) {
            $this->repository->insert($table, $this->waiting[$table]);
            $this->waiting[$table] = [];
            $this->waitingBytes[$table] = 0;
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
        if (preg_match('#^https?://[^/\s]#i', $from) !== 1 || ! str_contains($text, $from)) {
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

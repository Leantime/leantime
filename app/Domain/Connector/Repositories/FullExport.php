<?php

declare(strict_types=1);

namespace Leantime\Domain\Connector\Repositories;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Leantime\Core\Db\Db as DbCore;
use Leantime\Domain\Connector\Support\FullExportTables;

/**
 * Reads whole tables for the full export, one batch at a time. Callers must authorize first.
 */
class FullExport
{
    private const BATCH = 500;

    /** What comments and files can hang on besides board items, as stored now and by older versions. */
    private const SHARED_MODULES = ['ticket', 'tickets', 'project', 'projects', 'client', 'clients'];

    private Connection $connection;

    /** @var array{shown: array<int, int>, hidden: array<int, int>}|null */
    private ?array $filesInText = null;

    public function __construct(DbCore $db)
    {
        $connection = $db->getConnection();
        assert($connection instanceof Connection);
        $this->connection = $connection;
    }

    /**
     * Runs the export on one state of the database, so changes made meanwhile don't end up half in the
     * file. A transaction alone doesn't do that on PostgreSQL, nor on every MySQL.
     *
     * @template T
     *
     * @param  \Closure(): T  $export
     * @return T
     */
    public function atOneMoment(\Closure $export): mixed
    {
        $isolation = 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ';
        $driver = $this->connection->getDriverName();

        // MySQL wants this before the transaction, for the next one; PostgreSQL as its first statement.
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $this->connection->statement($isolation);
        }

        return $this->connection->transaction(function () use ($driver, $isolation, $export): mixed {
            if ($driver === 'pgsql') {
                $this->connection->statement($isolation);
            }

            return $export();
        });
    }

    /**
     * The rows of a table that may be exported, without drafts and what no longer belongs to anything.
     *
     * @param  string  $table  The table.
     * @param  array<int, string>  $columns  The columns to read.
     * @return \Generator<int, array<string, mixed>>
     */
    public function rows(string $table, array $columns): \Generator
    {
        $key = in_array('id', $columns, true) ? 'id' : 'key';
        $last = null;

        do {
            $rows = $this->exportable($table)
                ->when($last !== null, fn (Builder $query) => $query->where($key, '>', $last))
                ->orderBy($key)
                ->limit(self::BATCH)
                ->get($columns);

            foreach ($rows as $row) {
                $last = $row->{$key};
                yield (array) $row;
            }
        } while ($rows->count() === self::BATCH);
    }

    /**
     * How many rows of a table aren't exported.
     *
     * @param  bool  $all  The table isn't exported at all.
     */
    public function leftOutRows(string $table, bool $all): int
    {
        return $this->connection->table($table)->count() - ($all ? 0 : $this->exportable($table)->count());
    }

    /**
     * Every Leantime table of this database with its columns.
     *
     * @return array<string, array<int, string>>
     */
    public function tables(): array
    {
        $schema = $this->connection->getSchemaBuilder();
        $tables = array_filter(
            $schema->getTableListing($schema->getCurrentSchemaName(), schemaQualified: false),
            fn (string $table): bool => str_starts_with($table, 'zp_'),
        );
        sort($tables);

        return array_combine($tables, array_map(fn (string $table): array => $schema->getColumnListing($table), $tables));
    }

    /**
     * Boards of a project, and private notebooks, which are boards without one. A draft belongs to its
     * author until it is published, so it isn't exported, nor is anything that hangs on it.
     */
    private function exportable(string $table): Builder
    {
        $query = $this->connection->table($table);

        return match ($table) {
            'zp_canvas' => $query->where(fn (Builder $board) => $board
                ->whereNull('projectId')->orWhere('projectId', '<=', 0)
                ->orWhereIn('projectId', $this->connection->table('zp_projects')->select('id'))),
            'zp_canvas_items' => $this->boardItems($query),
            'zp_goal_history' => $query->whereIn('itemId', $this->boardItems($this->connection->table('zp_canvas_items'))->select('id')),
            'zp_comment' => $query->where(fn (Builder $on) => $on
                ->whereIn('module', self::SHARED_MODULES)
                ->orWhere(fn (Builder $onItem) => $onItem
                    ->where(fn (Builder $kind) => $kind->whereIn('module', ['article', 'idea'])->orWhere('module', 'like', '%canvasitem'))
                    ->whereIn('moduleId', $this->boardItems($this->connection->table('zp_canvas_items'))->select('id')))),
            'zp_file' => $query
                ->whereIntegerNotInRaw('id', $this->filesInText()['hidden'])
                ->where(fn (Builder $on) => $on
                    ->whereIn('module', self::SHARED_MODULES)
                    ->orWhere(fn (Builder $wiki) => $wiki->where('module', 'wiki')
                        ->whereIn('moduleId', $this->boardItems($this->connection->table('zp_canvas_items'))->select('id')))
                    ->orWhereIntegerInRaw('id', $this->filesInText()['shown'])
                    ->orWhereIntegerInRaw('id', $this->profilePictures())),
            default => $query,
        };
    }

    private function boardItems(Builder $query): Builder
    {
        return $query
            ->whereIn('canvasId', $this->exportable('zp_canvas')->select('id'))
            ->where(fn (Builder $item) => $item
                ->whereNull('box')->orWhere('box', '!=', 'article')
                ->orWhereNull('status')->orWhere('status', '!=', 'draft'));
    }

    /**
     * The uploads that texts show, by whether the text is exported.
     *
     * An image in a doc is stored as a file of the project, and in older versions without saying what it
     * belongs to. So only the texts tell which one comes along (shown) and which is only in a draft or a
     * comment on one (hidden).
     *
     * @return array{shown: array<int, int>, hidden: array<int, int>} Ids of files.
     */
    private function filesInText(): array
    {
        if ($this->filesInText !== null) {
            return $this->filesInText;
        }

        $shown = [];
        $hidden = [];
        foreach (array_column(FullExportTables::TABLES, 'fields', 'table') as $table => $fields) {
            $texts = $this->textColumns($table, $fields);
            if ($texts !== []) {
                $shown += $this->uploadNames($this->exportable($table), $texts);
                $hidden += $this->uploadNames($this->connection->table($table)->whereNotIn('id', $this->exportable($table)->select('id')), $texts);
            }
        }

        $files = ['shown' => [], 'hidden' => []];
        $this->connection->table('zp_file')->select(['id', 'module', 'encName', 'extension'])->orderBy('id')
            ->chunkById(self::BATCH, function (Collection $rows) use (&$files, $shown, $hidden): void {
                foreach ($rows as $file) {
                    $isIn = fn (array $names): bool => isset($names[$file->encName.'/'.$file->extension]) || isset($names[$file->encName]);
                    // A file of a to-do or a client comes with it, also when a draft shows it too.
                    if (in_array($file->module, ['project', 'projects'], true) && $isIn($hidden) && ! $isIn($shown)) {
                        $files['hidden'][] = (int) $file->id;
                    } elseif ((string) $file->module === '' && $isIn($shown)) {
                        $files['shown'][] = (int) $file->id;
                    }
                }
            });

        return $this->filesInText = $files;
    }

    /**
     * The exported columns of a table that hold long texts, such as descriptions and notes.
     *
     * @param  array<string, string>  $fields  As in FullExportTables.
     * @return array<int, string>
     */
    private function textColumns(string $table, array $fields): array
    {
        // Settings and files have no text that people write.
        if (in_array($table, ['zp_settings', 'zp_file'], true)) {
            return [];
        }
        $columns = array_filter($this->connection->getSchemaBuilder()->getColumns($table), fn (array $column): bool => str_contains(strtolower($column['type_name']), 'text'));

        return array_values(array_intersect($fields, array_column($columns, 'name')));
    }

    /**
     * The stored names, with extension, of the uploads that the texts link to.
     *
     * @param  array<int, string>  $columns
     * @return array<string, true>
     */
    private function uploadNames(Builder $rows, array $columns): array
    {
        $names = [];
        $rows->select(['id', ...$columns])
            ->where(fn (Builder $any) => array_map(fn (string $column) => $any->orWhere($column, 'like', '%encName=%'), $columns))
            ->orderBy('id')
            ->chunkById(self::BATCH, function (Collection $rows) use (&$names, $columns): void {
                foreach ($rows as $row) {
                    $text = implode(' ', array_map(fn (string $column): string => (string) $row->{$column}, $columns));
                    $names += self::uploadNamesIn($text);
                }
            });

        return $names;
    }

    /**
     * The stored names of the uploads whose address is in a text. An address has the name and the
     * extension in any order, or only the name. In the quotes of a tag a name can have spaces; in plain text a space ends
     * the address.
     *
     * @return array<string, true>
     */
    private static function uploadNamesIn(string $text): array
    {
        $addresses = [];
        // Possessive (*+), so a huge pasted image is read once and not again and again.
        $plain = preg_replace_callback('/=\s*+(?:"([^"]*+)"|\'([^\']*+)\')/', function (array $value) use (&$addresses): string {
            $addresses[] = $value[2] ?? $value[1];

            return ' ';
        }, $text) ?? throw new \RuntimeException('Could not read a text for the export.');
        array_push($addresses, ...(preg_split('/[\s"\'<>]++/', $plain) ?: []));

        $names = [];
        foreach ($addresses as $address) {
            if (! str_contains($address, 'encName=')) {
                continue;
            }
            $address = html_entity_decode($address, ENT_QUOTES);
            if (preg_match('/[?&]encName=([^&#]+)/', $address, $name) !== 1) {
                continue;
            }
            // A slash is never part of a name, so report.png without one isn't the file report with png.
            // Without a clear extension the name counts for any: Leantime finds the file by its name.
            $extension = preg_match('/[?&]ext=([\w+~%-]*)(?=[&#.,;:!?)\]]|$)/D', $address, $found) === 1 ? '/'.rawurldecode($found[1]) : '';
            $names[rawurldecode($name[1]).$extension] = true;
        }

        return $names;
    }

    /** A project's stored to-do statuses; null when it uses the default ones. */
    public function storedStatuses(int $projectId): ?string
    {
        $stored = $this->connection->table('zp_settings')->where('key', 'projectsettings.'.$projectId.'.ticketlabels')->first(['value']);

        return $stored === null ? null : (string) $stored->value;
    }

    /** @return array<int, int> The files people use as their picture. The column is text, the file's id a number. */
    private function profilePictures(): array
    {
        return $this->connection->table('zp_user')->where('profileId', '!=', '')->pluck('profileId')
            ->filter(fn (mixed $id): bool => ctype_digit((string) $id))->map(fn (mixed $id): int => (int) $id)->all();
    }
}

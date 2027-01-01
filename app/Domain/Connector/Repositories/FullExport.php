<?php

declare(strict_types=1);

namespace Leantime\Domain\Connector\Repositories;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Leantime\Core\Db\Db as DbCore;

/**
 * Reads whole tables for the full export, one batch at a time. Callers must authorize first.
 */
class FullExport
{
    private const BATCH = 500;

    /** What comments and files can hang on besides board items, as stored now and by older versions. */
    private const SHARED_MODULES = [
        'zp_tickets' => ['ticket', 'tickets'],
        'zp_projects' => ['project', 'projects'],
        'zp_clients' => ['client', 'clients'],
    ];

    private Connection $connection;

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
     * The rows of a table that may be exported, without what no longer belongs to anything.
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
     * Deleting a to-do, project or person leaves rows behind that nobody can open anymore, such as the comments
     * and files of a to-do. They stay out. Time entries come along, because Timesheets still shows them.
     *
     * Boards of a project, and private notebooks, which are boards without one, with everything on them.
     * Older versions stored images in docs without saying what they belong to, so files without a module
     * come along. Files of a kind that isn't known here don't.
     */
    private function exportable(string $table): Builder
    {
        $query = $this->connection->table($table);

        return match ($table) {
            'zp_canvas' => $query->where(fn (Builder $board) => $board
                ->where(fn (Builder $own) => $own
                    ->where(fn (Builder $without) => $without->whereNull('projectId')->orWhere('projectId', '<=', 0))
                    ->where(fn (Builder $by) => $by
                        ->whereNull('type')->orWhere('type', '!=', 'notes')
                        ->orWhereNull('author')->orWhereIn('author', $this->connection->table('zp_user')->select('id'))))
                ->orWhereIn('projectId', $this->connection->table('zp_projects')->select('id'))),
            'zp_canvas_items' => $this->boardItems($query),
            'zp_goal_history' => $query->whereIn('itemId', $this->boardItems($this->connection->table('zp_canvas_items'))->select('id')),
            'zp_note' => $query->whereIn('userId', $this->connection->table('zp_user')->select('id')),
            'zp_sprints' => $query->where(fn (Builder $sprint) => $sprint
                ->whereNull('projectId')->orWhere('projectId', '<=', 0)
                ->orWhereIn('projectId', $this->connection->table('zp_projects')->select('id'))),
            'zp_tickethistory' => $query->whereIn('ticketId', $this->connection->table('zp_tickets')->select('id')),
            'zp_comment' => $query->where(fn (Builder $on) => $this->onSomethingShared($on)
                ->orWhere(fn (Builder $onItem) => $onItem
                    ->where(fn (Builder $kind) => $kind->whereIn('module', ['article', 'idea'])->orWhere('module', 'like', '%canvasitem'))
                    ->whereIn('moduleId', $this->boardItems($this->connection->table('zp_canvas_items'))->select('id')))),
            'zp_file' => $query->where(fn (Builder $on) => $this->onSomethingShared($on)
                ->orWhereIn('module', ['wiki', ''])
                ->orWhereNull('module')
                ->orWhereIntegerInRaw('id', $this->profilePictures())),
            default => $query,
        };
    }

    /** What hangs on a to-do, project or client that is still there. */
    private function onSomethingShared(Builder $on): Builder
    {
        foreach (self::SHARED_MODULES as $table => $modules) {
            $on->orWhere(fn (Builder $there) => $there
                ->whereIn('module', $modules)
                ->whereIn('moduleId', $this->connection->table($table)->select('id')));
        }

        return $on;
    }

    private function boardItems(Builder $query): Builder
    {
        return $query->whereIn('canvasId', $this->exportable('zp_canvas')->select('id'));
    }

    /**
     * The stored to-do statuses of all projects that have their own.
     *
     * @return array<string, string> By the key of the setting.
     */
    public function storedStatuses(): array
    {
        return $this->connection->table('zp_settings')->where('key', 'like', 'projectsettings.%.ticketlabels')->pluck('value', 'key')
            ->map(fn (mixed $value): string => (string) $value)->all();
    }

    /** @return array<int, int> The files people use as their picture. The column is text, the file's id a number. */
    private function profilePictures(): array
    {
        return $this->connection->table('zp_user')->where('profileId', '!=', '')->pluck('profileId')
            ->filter(fn (mixed $id): bool => ctype_digit((string) $id))->map(fn (mixed $id): int => (int) $id)->all();
    }
}

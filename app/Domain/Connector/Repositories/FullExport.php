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
    private const SHARED_MODULES = ['ticket', 'tickets', 'project', 'projects', 'client', 'clients'];

    private Connection $connection;

    /** @var array<int, int>|null */
    private ?array $imagesInText = null;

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
            'zp_file' => $query->where(fn (Builder $on) => $on
                ->whereIn('module', self::SHARED_MODULES)
                ->orWhereIn('id', $this->profilePictures())
                ->orWhereIn('id', $this->imagesInText())),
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
     * Images of older docs were stored without saying what they belong to. They are exported when a text
     * that is exported shows them, so an image that is only in a draft stays out with it.
     *
     * @return array<int, int>
     */
    private function imagesInText(): array
    {
        return $this->imagesInText ??= $this->connection->table('zp_file')
            ->where(fn (Builder $file) => $file->whereNull('module')->orWhere('module', ''))
            ->where('encName', '!=', '')
            ->pluck('encName', 'id')
            ->filter(function (string $name): bool {
                $shown = '%'.addcslashes($name, '%_\\').'%';

                return $this->boardItems($this->connection->table('zp_canvas_items'))->where('description', 'like', $shown)->exists()
                    || $this->connection->table('zp_tickets')->where('description', 'like', $shown)->exists();
            })
            ->keys()->all();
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

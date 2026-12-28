<?php

declare(strict_types=1);

namespace Leantime\Domain\Connector\Repositories;

use Illuminate\Database\ConnectionInterface;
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

    private ConnectionInterface $connection;

    public function __construct(DbCore $db)
    {
        $this->connection = $db->getConnection();
    }

    /**
     * Runs the export in one transaction, so changes made meanwhile don't end up half in the file.
     *
     * @template T
     *
     * @param  \Closure(): T  $export
     * @return T
     */
    public function atOneMoment(\Closure $export): mixed
    {
        return $this->connection->transaction($export);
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
                ->orWhereIn('id', $this->profilePictures())),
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

    /** @return array<int, int> The files people use as their picture. The column is text, the file's id a number. */
    private function profilePictures(): array
    {
        return $this->connection->table('zp_user')->where('profileId', '!=', '')->pluck('profileId')
            ->filter(fn (mixed $id): bool => ctype_digit((string) $id))->map(fn (mixed $id): int => (int) $id)->all();
    }
}

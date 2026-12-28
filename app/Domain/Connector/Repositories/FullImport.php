<?php

declare(strict_types=1);

namespace Leantime\Domain\Connector\Repositories;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Leantime\Core\Auth\AccountStatus;
use Leantime\Core\Db\Db;

/**
 * Writes the rows of a full export into the tables of an empty Leantime.
 */
class FullImport
{
    private Connection $connection;

    public function __construct(Db $db)
    {
        $connection = $db->getConnection();
        assert($connection instanceof Connection);
        $this->connection = $connection;
    }

    /**
     * Runs the import as a whole: when anything goes wrong, nothing of it stays.
     *
     * @template T
     *
     * @param  \Closure(): T  $import
     * @return T
     */
    public function allOrNothing(\Closure $import): mixed
    {
        if (! in_array($this->connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return $this->connection->transaction($import);
        }

        // Leantime's connection lets MySQL cut off what doesn't fit. Here that has to be an error.
        $mode = (string) $this->connection->scalar('select @@session.sql_mode');
        $this->connection->statement('set session sql_mode = ?', [trim($mode.',STRICT_ALL_TABLES', ',')]);

        try {
            return $this->connection->transaction($import);
        } finally {
            $this->connection->statement('set session sql_mode = ?', [$mode]);
        }
    }

    /** @return array<string, int> How many characters fit in the short text columns of a table. */
    public function textLimits(string $table): array
    {
        $limits = [];
        foreach ($this->connection->getSchemaBuilder()->getColumns($table) as $column) {
            if (preg_match('/^(?:var)?char(?:acter)?(?: varying)?\((\d+)\)/i', $column['type'], $found) === 1) {
                $limits[$column['name']] = (int) $found[1];
            }
        }

        return $limits;
    }

    /** A name for the database that no other Leantime on the same cache has. */
    public function database(): string
    {
        return md5($this->connection->getConfig('host').'/'.$this->connection->getConfig('port').'/'.$this->connection->getDatabaseName());
    }

    /** Whether this Leantime has its tables. */
    public function isSetUp(): bool
    {
        return $this->connection->getSchemaBuilder()->hasTable('zp_user');
    }

    public function isEmpty(string $table): bool
    {
        return ! $this->connection->table($table)->exists();
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows  Rows with the same columns.
     */
    public function insert(string $table, array $rows): void
    {
        $this->connection->table($table)->insert($rows);
    }

    /** Stores a setting, over the one that a new Leantime may already have. */
    public function saveSetting(string $key, ?string $value): void
    {
        $this->connection->table('zp_settings')->updateOrInsert(['key' => $key], ['value' => $value]);
    }

    /**
     * @param  array<int, string>  $tables
     * @return array<string, int> Numbers of rows by table.
     */
    public function counts(array $tables): array
    {
        return array_combine($tables, array_map(fn (string $table): int => $this->connection->table($table)->count(), $tables));
    }

    /**
     * Waits until others have finished writing to the tables, and lets them only read until the end of the
     * transaction. Has to be the first thing in it: MySQL shows the rows as they were at the first read.
     *
     * @param  array<int, string>  $tables
     */
    public function lock(array $tables): void
    {
        if ($this->connection->getDriverName() === 'pgsql') {
            $this->connection->statement('lock table '.implode(', ', array_map($this->connection->getQueryGrammar()->wrapTable(...), $tables)).' in share row exclusive mode');

            return;
        }
        foreach ($tables as $table) {
            // InnoDB locks every row that is read, and the gaps where new ones would go.
            $this->connection->table($table)->lockForUpdate()->selectRaw('count(*) as rows_locked')->value('rows_locked');
        }
    }

    /**
     * Deletes all rows of the tables, and the settings of people and projects. Another person or project
     * can get their ids afterwards.
     *
     * @param  array<int, string>  $tables
     * @return array{deleted: array<string, int>, cached: array<int, string>} The numbers of deleted rows by table, and the
     *                                                                        keys that caches can still have of them.
     */
    public function clear(array $tables): array
    {
        $cached = [
            ...$this->connection->table('zp_projects')->pluck('id')->map(fn (mixed $id): string => 'reportengine.progress.'.$id)->all(),
            ...$this->connection->table('zp_user')->pluck('id')->map(fn (mixed $id): string => 'calendar.external.'.$id)->all(),
        ];
        $deleted = [];
        foreach ($tables as $table) {
            $deleted[$table] = $this->connection->table($table)->delete();
        }

        $settings = $this->connection->table('zp_settings')->where(fn (Builder $of) => $of
            ->where('key', 'like', 'user.%')->orWhere('key', 'like', 'usersettings.%')->orWhere('key', 'like', 'usersetting.%')->orWhere('key', 'like', 'projectsettings.%')
            ->orWhere('key', 'companysettings.defaultClientId'));
        $keys = $settings->pluck('key')->all();
        $settings->delete();

        return ['deleted' => $deleted, 'cached' => [...$keys, ...$cached]];
    }

    public function hasDescribedBoards(): bool
    {
        return $this->connection->table('zp_canvas')->where('description', '<>', '')->exists();
    }

    /**
     * New people get higher ids than this one. Someone who was deleted can still have comments and to-dos,
     * and a new person with the same id would become their author.
     */
    public function startPeopleAfter(int $id): void
    {
        if ($id <= (int) $this->connection->table('zp_user')->max('id')) {
            return;
        }
        if ($this->connection->getDriverName() === 'pgsql') {
            $this->connection->select("select setval(pg_get_serial_sequence('zp_user', 'id'), ?)", [$id]);

            return;
        }
        // Changing the counter directly would end the transaction on MySQL. A row moves it too.
        $this->connection->table('zp_user')->insert(['id' => $id, 'username' => 'reserved-'.$id, 'role' => '0', 'status' => '0']);
        $this->connection->table('zp_user')->where('id', $id)->delete();
    }

    /** @return array<string, mixed>|null The only person there is; null when there are none or more. */
    public function onlyPerson(): ?array
    {
        $people = $this->connection->table('zp_user')->limit(2)->get();

        return $people->count() === 1 ? (array) $people->first() : null;
    }

    /** The id of the person who signs in with this email address. */
    public function personByEmail(string $email): ?int
    {
        $id = $this->connection->table('zp_user')->whereRaw('LOWER(username) = ?', [mb_strtolower($email)])->value('id');

        return $id === null ? null : (int) $id;
    }

    /** @param  array<string, mixed>  $values */
    public function updatePerson(int $id, array $values): void
    {
        $this->connection->table('zp_user')->where('id', $id)->update($values);
    }

    /** @param  array<string, mixed>  $person */
    public function addPerson(array $person): int
    {
        return (int) $this->connection->table('zp_user')->insertGetId($person);
    }

    /** @return array<int, int> The ids of everyone with an active account. */
    public function activePeople(): array
    {
        return $this->connection->table('zp_user')->whereIn('status', AccountStatus::ACTIVE_VALUES)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
    }

    /**
     * Lets new rows continue after the highest imported id. MySQL does that by itself, PostgreSQL counts
     * on its own and would give out ids that are taken.
     */
    public function continueIds(string $table): void
    {
        if ($this->connection->getDriverName() !== 'pgsql') {
            return;
        }
        $last = $this->connection->table($table)->max('id');
        if ($last !== null) {
            $this->connection->select("select setval(pg_get_serial_sequence(?, 'id'), ?)", [$table, $last]);
        }
    }
}

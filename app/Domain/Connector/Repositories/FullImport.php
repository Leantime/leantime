<?php

declare(strict_types=1);

namespace Leantime\Domain\Connector\Repositories;

use Illuminate\Database\Connection;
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

<?php

namespace Leantime\Domain\Install\Services;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;

/**
 * Finds an install that stopped partway, which otherwise looks like a new or an outdated one.
 *
 * Only reads. Nothing here, or in the pages built on it, empties or drops a table.
 *
 * Not part of the JSON-RPC surface.
 */
class UnfinishedInstall
{
    /** Every table is there and all are empty: the next install can go on from here. */
    public const CAN_CONTINUE = 'can_continue';

    /** Some tables are there, without any data. They have to go before a new install can start. */
    public const STOPPED = 'stopped';

    /** There is data, but the table with the user accounts is missing. Installing isn't safe. */
    public const HAS_DATA = 'has_data';

    /**
     * Leantime adds its built-in work structure (type "system") to these whenever it starts and
     * they exist. That says nothing about whether anyone used it; any other work structure does.
     */
    private const FILLED_AT_START = [
        'zp_work_structures',
        'zp_work_structure_elements',
        'zp_work_structure_relationships',
    ];

    public function __construct(
        private DatabaseManager $db,
        private SchemaBuilder $schemaBuilder,
    ) {}

    /**
     * One of the states above, or null for everything else: no Leantime tables yet, an install
     * that finished, or a database that can't be read.
     *
     * An install that recorded its version finished, even when it has no users anymore.
     */
    public function state(): ?string
    {
        try {
            $connection = $this->db->connection();
            $tables = $this->leantimeTables($connection);

            if ($tables === []) {
                return null;
            }

            if (! in_array('zp_user', $tables, true)) {
                return $this->allEmpty($connection, $tables) ? self::STOPPED : self::HAS_DATA;
            }

            if ($connection->table('zp_user')->exists() || $this->recordedItsVersion($connection, $tables)) {
                return null;
            }

            if (! $this->allEmpty($connection, $tables)) {
                return null;
            }

            return array_diff($this->installerTables($connection), $tables) === [] ? self::CAN_CONTINUE : self::STOPPED;
        } catch (\Throwable) {
            // Can't tell, so nothing changes: a database that can't be reached is reported elsewhere.
            return null;
        }
    }

    /**
     * The tables in Leantime's database that belong to Leantime. Another app may use the same one.
     *
     * @return list<string>
     */
    private function leantimeTables(ConnectionInterface $connection): array
    {
        $schema = $connection->getSchemaBuilder();

        return array_values(array_filter(
            $schema->getTableListing($schema->getCurrentSchemaName(), false),
            fn (string $table): bool => str_starts_with($table, 'zp_')
        ));
    }

    /**
     * Whether nobody's data is in these tables.
     *
     * @param  list<string>  $tables
     */
    private function allEmpty(ConnectionInterface $connection, array $tables): bool
    {
        foreach (array_diff($tables, self::FILLED_AT_START) as $table) {
            if ($connection->table($table)->exists()) {
                return false;
            }
        }

        return ! in_array('zp_work_structures', $tables, true)
            || $connection->table('zp_work_structures')->where('type', '!=', 'system')->doesntExist();
    }

    /**
     * @param  list<string>  $tables
     */
    private function recordedItsVersion(ConnectionInterface $connection, array $tables): bool
    {
        return in_array('zp_settings', $tables, true)
            && $connection->table('zp_settings')->where('key', 'db-version')->exists();
    }

    /**
     * The tables an install creates, read from the statements the installer would run. Pretending
     * runs none of them.
     *
     * @return list<string>
     */
    private function installerTables(ConnectionInterface $connection): array
    {
        $statements = $connection->pretend(fn () => $this->schemaBuilder->createAllTables());

        $tables = [];
        foreach ($statements as $statement) {
            if (preg_match('/^create table [`"]?(\w+)/i', $statement['query'], $match) === 1) {
                $tables[] = $match[1];
            }
        }

        // Without the list there is no telling what is missing.
        if ($tables === []) {
            throw new \RuntimeException('The installer\'s table list is empty.');
        }

        return $tables;
    }
}

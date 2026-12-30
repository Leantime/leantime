<?php

namespace Unit\app\Domain\Install;

use Leantime\Domain\Install\Repositories\Install;
use Unit\TestCase;

/**
 * update_sql_30538 adds an index on zp_tickethistory (userId, changeType, dateModified), for the
 * closed to-dos rule's "to-dos whose status this person changed in the period" lookup. The other
 * history indexes start with ticketId.
 */
final class UpdateSql30538Test extends TestCase
{
    private const INDEX = 'idx_tickethistory_userId_changeType_dateModified';

    private function installer(SqliteStandInForInstalledDatabase $connection): Install
    {
        $install = (new \ReflectionClass(Install::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Install::class, 'connection'))->setValue($install, $connection);

        return $install;
    }

    private function createHistoryTable(SqliteStandInForInstalledDatabase $connection, string $prefix = ''): void
    {
        $connection->statement('CREATE TABLE '.$prefix.'zp_tickethistory (id INTEGER PRIMARY KEY, "userId" INTEGER, "ticketId" INTEGER, "changeType" VARCHAR(255), "changeValue" VARCHAR(150), "dateModified" DATETIME)');
    }

    public function test_the_index_is_added_with_its_columns_in_order(): void
    {
        $connection = new SqliteStandInForInstalledDatabase;
        $this->createHistoryTable($connection);

        $this->assertTrue($this->installer($connection)->update_sql_30538());

        $indexes = array_column($connection->getSchemaBuilder()->getIndexes('zp_tickethistory'), 'columns', 'name');
        $this->assertSame(['userId', 'changeType', 'dateModified'], $indexes[strtolower(self::INDEX)] ?? $indexes[self::INDEX] ?? null);
    }

    /**
     * A fresh install builds the table with SchemaBuilder, not the migrations, so it needs the same
     * history indexes the upgrades add.
     */
    public function test_a_fresh_install_has_the_history_indexes(): void
    {
        $connection = new SqliteStandInForInstalledDatabase;
        app()->instance('db.schema', $connection->getSchemaBuilder());
        \Illuminate\Support\Facades\Schema::clearResolvedInstance('db.schema');

        try {
            $builder = (new \ReflectionClass(\Leantime\Domain\Install\Services\SchemaBuilder::class))->newInstanceWithoutConstructor();
            (new \ReflectionMethod($builder, 'createTicketHistoryTable'))->invoke($builder);
        } finally {
            app()->forgetInstance('db.schema');
            \Illuminate\Support\Facades\Schema::clearResolvedInstance('db.schema');
        }

        $indexes = array_change_key_case(array_column($connection->getSchemaBuilder()->getIndexes('zp_tickethistory'), 'columns', 'name'));
        $this->assertSame(['userId', 'changeType', 'dateModified'], $indexes[strtolower(self::INDEX)] ?? null);
        $this->assertSame(['ticketId', 'dateModified'], $indexes['idx_tickethistory_ticketid_datemodified'] ?? null);
    }

    public function test_running_it_again_changes_nothing(): void
    {
        $connection = new SqliteStandInForInstalledDatabase;
        $this->createHistoryTable($connection);

        $this->assertTrue($this->installer($connection)->update_sql_30538());
        $this->assertTrue($this->installer($connection)->update_sql_30538());
    }

    /**
     * changeType is varchar(255) in utf8mb4: 1020 bytes of key, more than an InnoDB COMPACT or
     * REDUNDANT table (767) or MyISAM (1000) allows. Such a table is rebuilt as InnoDB DYNAMIC
     * first, as update_sql_30527 does for zp_queue.
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function tablesTooNarrowForTheIndex(): array
    {
        return [
            'MySQL, InnoDB COMPACT' => ['mysql', 'InnoDB', 'Compact'],
            'MariaDB, InnoDB REDUNDANT' => ['mariadb', 'InnoDB', 'Redundant'],
            'MySQL, MyISAM' => ['mysql', 'MyISAM', 'Dynamic'],
        ];
    }

    /**
     * @dataProvider tablesTooNarrowForTheIndex
     */
    public function test_an_old_format_history_table_moves_to_innodb_dynamic_before_the_index(string $driver, string $engine, string $rowFormat): void
    {
        $connection = new SqliteStandInForInstalledDatabase($driver, 'lt_');
        $this->createHistoryTable($connection, 'lt_');
        $connection->queueTableStatus = ['table_engine' => $engine, 'table_row_format' => $rowFormat];
        $connection->statementsRun = [];

        $this->assertTrue($this->installer($connection)->update_sql_30538());

        $this->assertSame(['leantime', 'lt_zp_tickethistory'], $connection->informationSchemaReads[0]['bindings'] ?? null, 'Schema and prefixed table name are bound');
        $this->assertSame(
            ['alter table "lt_zp_tickethistory" engine = InnoDB, row_format = dynamic', 'create index "'.self::INDEX.'" on "lt_zp_tickethistory" ("userId", "changeType", "dateModified")'],
            $connection->statementsRun,
            'The table moves to DYNAMIC first, then the index is built on it'
        );
    }

    public function test_a_dynamic_innodb_history_table_is_indexed_without_a_rebuild(): void
    {
        $connection = new SqliteStandInForInstalledDatabase('mysql', 'lt_');
        $this->createHistoryTable($connection, 'lt_');
        $connection->queueTableStatus = ['table_engine' => 'InnoDB', 'table_row_format' => 'Dynamic'];
        $connection->statementsRun = [];

        $this->assertTrue($this->installer($connection)->update_sql_30538());

        $this->assertSame(
            ['create index "'.self::INDEX.'" on "lt_zp_tickethistory" ("userId", "changeType", "dateModified")'],
            $connection->statementsRun
        );
    }

    public function test_skipped_without_the_history_table(): void
    {
        $this->assertTrue($this->installer(new SqliteStandInForInstalledDatabase)->update_sql_30538());
    }
}

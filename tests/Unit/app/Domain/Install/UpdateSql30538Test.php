<?php

namespace Unit\app\Domain\Install;

use Leantime\Domain\Install\Repositories\Install;
use Unit\TestCase;

/**
 * update_sql_30538 adds an index on zp_tickethistory (userId, changeType, dateModified), for the
 * closed to-dos rule's "to-dos whose status this person changed in the period" lookup. The other
 * history indexes start with ticketId.
 */
class UpdateSql30538Test extends TestCase
{
    private const INDEX = 'idx_tickethistory_userId_changeType_dateModified';

    private function installer(SqliteStandInForInstalledDatabase $connection): Install
    {
        $install = (new \ReflectionClass(Install::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Install::class, 'connection'))->setValue($install, $connection);

        return $install;
    }

    private function createHistoryTable(SqliteStandInForInstalledDatabase $connection): void
    {
        $connection->statement('CREATE TABLE zp_tickethistory (id INTEGER PRIMARY KEY, "userId" INTEGER, "ticketId" INTEGER, "changeType" VARCHAR(255), "changeValue" VARCHAR(150), "dateModified" DATETIME)');
    }

    public function test_the_index_is_added_with_its_columns_in_order(): void
    {
        $connection = new SqliteStandInForInstalledDatabase;
        $this->createHistoryTable($connection);

        $this->assertTrue($this->installer($connection)->update_sql_30538());

        $indexes = array_column($connection->getSchemaBuilder()->getIndexes('zp_tickethistory'), 'columns', 'name');
        $this->assertSame(['userId', 'changeType', 'dateModified'], $indexes[strtolower(self::INDEX)] ?? $indexes[self::INDEX] ?? null);
    }

    public function test_running_it_again_changes_nothing(): void
    {
        $connection = new SqliteStandInForInstalledDatabase;
        $this->createHistoryTable($connection);

        $this->assertTrue($this->installer($connection)->update_sql_30538());
        $this->assertTrue($this->installer($connection)->update_sql_30538());
    }

    public function test_skipped_without_the_history_table(): void
    {
        $this->assertTrue($this->installer(new SqliteStandInForInstalledDatabase)->update_sql_30538());
    }
}

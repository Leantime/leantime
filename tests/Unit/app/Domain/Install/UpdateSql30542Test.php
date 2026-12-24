<?php

namespace Unit\app\Domain\Install;

use Leantime\Domain\Install\Repositories\Install;
use Unit\TestCase;

/**
 * update_sql_30542 adds zp_plugins.activatedInstallId, empty for the plugins already installed.
 */
final class UpdateSql30542Test extends TestCase
{
    private function installer(SqliteStandInForInstalledDatabase $connection): Install
    {
        $install = (new \ReflectionClass(Install::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Install::class, 'connection'))->setValue($install, $connection);

        return $install;
    }

    public function test_the_column_is_added_and_a_second_run_changes_nothing(): void
    {
        $connection = new SqliteStandInForInstalledDatabase;
        $connection->statement('CREATE TABLE zp_plugins (id INTEGER PRIMARY KEY, license TEXT)');
        $connection->table('zp_plugins')->insert(['id' => 1, 'license' => 'key-123']);
        $installer = $this->installer($connection);

        $this->assertTrue($installer->update_sql_30542());
        $this->assertTrue($installer->update_sql_30542());

        $row = $connection->table('zp_plugins')->first();
        $this->assertSame('key-123', $row->license);
        $this->assertNull($row->activatedInstallId);
    }

    public function test_a_partial_install_is_skipped(): void
    {
        $this->assertTrue($this->installer(new SqliteStandInForInstalledDatabase)->update_sql_30542());
    }
}

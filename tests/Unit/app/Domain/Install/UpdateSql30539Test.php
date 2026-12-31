<?php

namespace Unit\app\Domain\Install;

use Leantime\Domain\Install\Repositories\Install;
use Unit\TestCase;

/**
 * update_sql_30539 seeds the default client for new projects: installs that still have client 1
 * (the one the installer creates) get it as the default, unless a default is already set.
 */
final class UpdateSql30539Test extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private const KEY = 'companysettings.defaultClientId';

    private function installer(SqliteStandInForInstalledDatabase $connection): Install
    {
        $install = (new \ReflectionClass(Install::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Install::class, 'connection'))->setValue($install, $connection);

        return $install;
    }

    private function database(array $clientIds, ?string $default = null): SqliteStandInForInstalledDatabase
    {
        $connection = new SqliteStandInForInstalledDatabase;
        $connection->statement('CREATE TABLE zp_clients (id INTEGER PRIMARY KEY, name TEXT)');
        $connection->statement('CREATE TABLE zp_settings ("key" TEXT PRIMARY KEY, value TEXT)');
        foreach ($clientIds as $id) {
            $connection->table('zp_clients')->insert(['id' => $id, 'name' => 'Client '.$id]);
        }
        if ($default !== null) {
            $connection->table('zp_settings')->insert(['key' => self::KEY, 'value' => $default]);
        }

        return $connection;
    }

    private function stored(SqliteStandInForInstalledDatabase $connection): ?string
    {
        return $connection->table('zp_settings')->where('key', self::KEY)->value('value');
    }

    public function test_client_one_becomes_the_default(): void
    {
        $connection = $this->database([1, 2]);

        $this->assertTrue($this->installer($connection)->update_sql_30539());
        $this->assertSame('1', $this->stored($connection));
    }

    public function test_a_default_already_set_is_kept(): void
    {
        $connection = $this->database([1, 2], '2');

        $this->assertTrue($this->installer($connection)->update_sql_30539());
        $this->assertSame('2', $this->stored($connection));
    }

    public function test_without_client_one_nothing_is_set(): void
    {
        $connection = $this->database([2]);

        $this->assertTrue($this->installer($connection)->update_sql_30539());
        $this->assertNull($this->stored($connection));
    }

    public function test_a_partial_install_is_skipped(): void
    {
        $this->assertTrue($this->installer(new SqliteStandInForInstalledDatabase)->update_sql_30539());
    }
}

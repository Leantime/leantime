<?php

namespace Unit\app\Domain\Install\Repositories;

use Illuminate\Database\Connection;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\PostgresConnection;
use Leantime\Domain\Install\Repositories\Install;
use Unit\TestCase;

/**
 * Before it creates or updates tables, the installer selects the database. On PostgreSQL the
 * connection already uses the schema from LEAN_DB_SCHEMA, and selecting must not change that.
 */
final class SelectDatabaseTest extends TestCase
{
    /**
     * @return array<int, string> The statements sent to the database.
     */
    private function statementsOnSelect(Connection $connection): array
    {
        $install = (new \ReflectionClass(Install::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Install::class, 'connection'))->setValue($install, $connection);
        $select = new \ReflectionMethod(Install::class, 'selectDatabase');

        return array_column($connection->pretend(fn () => $select->invoke($install, 'leantime')), 'query');
    }

    public function test_the_schema_of_a_postgresql_connection_stays_as_configured(): void
    {
        $pdo = $this->createMock(\PDO::class);
        $pdo->expects($this->never())->method('exec');

        $this->assertSame([], $this->statementsOnSelect(new PostgresConnection($pdo, 'leantime', '', ['driver' => 'pgsql', 'search_path' => 'projects'])));
    }

    public function test_mysql_switches_to_the_database(): void
    {
        $this->assertSame(['USE `leantime`'], $this->statementsOnSelect(new MySqlConnection($this->createMock(\PDO::class), '', '', ['driver' => 'mysql'])));
    }
}

<?php

namespace Unit\app\Domain\Tickets\Repositories;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Query\Processors\Processor;
use Leantime\Core\Db\DatabaseHelper;
use Leantime\Domain\Tickets\Repositories\Tickets;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Unit\TestCase;

/**
 * Searching to-dos finds the same ones on every database: capital letters make no difference.
 * MySQL's LIKE already works that way, PostgreSQL needs ILIKE.
 */
final class SearchTermTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    /** @dataProvider searches */
    public function test_postgres_ignores_capital_letters(string $search): void
    {
        $query = $this->queryOf($search, new PostgresConnection(fn (): null => null, config: ['driver' => 'pgsql']));

        $this->assertStringContainsString(
            "(LOWER(?) = ANY(STRING_TO_ARRAY(LOWER(zp_tickets.tags), ','))"
            .' or "zp_tickets"."headline"::text ILIKE ?'
            .' or "zp_tickets"."description"::text ILIKE ?'
            .' or "zp_tickets"."id"::text ILIKE ?)',
            $query['sql']
        );
        $this->assertTermIsBound($query['bindings']);
    }

    /** @dataProvider searches */
    public function test_mysql_searches_the_same_fields(string $search): void
    {
        $query = $this->queryOf($search, new MySqlConnection(fn (): null => null, config: ['driver' => 'mysql']));

        $this->assertStringContainsString(
            '(FIND_IN_SET(LOWER(?), LOWER(zp_tickets.tags))'
            .' or `zp_tickets`.`headline` LIKE ?'
            .' or `zp_tickets`.`description` LIKE ?'
            .' or `zp_tickets`.`id` LIKE ?)',
            $query['sql']
        );
        $this->assertTermIsBound($query['bindings']);
    }

    public static function searches(): array
    {
        return ['to-dos' => ['getAllBySearchCriteria'], 'milestones' => ['getAllMilestones']];
    }

    private function assertTermIsBound(array $bindings): void
    {
        $at = array_search('Menu', $bindings, true);

        $this->assertNotFalse($at);
        $this->assertSame(['Menu', '%Menu%', '%Menu%', '%Menu%'], array_slice($bindings, $at, 4));
    }

    /** Run a search for "Menu" against a faked connection with the driver's own SQL, without a database. */
    private function queryOf(string $search, Connection $driver): array
    {
        session(['userdata' => ['id' => 2, 'clientId' => 0]]);
        $selects = [];

        $grammar = $driver->getQueryGrammar();
        $connection = Mockery::mock(ConnectionInterface::class);
        $connection->shouldReceive('table')->andReturnUsing(fn ($table) => (new Builder($connection, $grammar, new Processor))->from($table));
        $connection->shouldReceive('raw')->andReturnUsing(fn ($value): Expression => new Expression($value));
        $connection->shouldReceive('getDriverName')->andReturn($driver->getDriverName());
        $connection->shouldReceive('getQueryGrammar')->andReturn($grammar);
        $connection->shouldReceive('getDatabaseName')->andReturn('leantime');
        $connection->shouldReceive('getTablePrefix')->andReturn('');
        $connection->shouldReceive('select')->andReturnUsing(function ($sql, $bindings) use (&$selects): array {
            $selects[] = ['sql' => $sql, 'bindings' => $bindings];

            return [];
        });

        $dbHelper = (new \ReflectionClass(DatabaseHelper::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(DatabaseHelper::class, 'db'))->setValue($dbHelper, $connection);

        $repo = Mockery::mock(Tickets::class)->makePartial();
        $repo->shouldReceive('getStateLabels')->andReturn([]);
        (new \ReflectionProperty(Tickets::class, 'connection'))->setValue($repo, $connection);
        (new \ReflectionProperty(Tickets::class, 'dbHelper'))->setValue($repo, $dbHelper);

        $repo->{$search}(['term' => 'Menu', 'currentProject' => 5]);

        return end($selects);
    }
}

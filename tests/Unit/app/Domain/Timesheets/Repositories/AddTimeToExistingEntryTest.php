<?php

namespace Unit\app\Domain\Timesheets\Repositories;

use Illuminate\Database\PostgresConnection;
use Leantime\Core\Db\DatabaseHelper;
use Leantime\Domain\Timesheets\Repositories\Timesheets;
use Unit\TestCase;

/**
 * Logging time again on the same to-do and day adds to the entry that's there, in one raw UPDATE.
 * Checks the statement built for PostgreSQL, in pretend mode: nothing runs.
 */
final class AddTimeToExistingEntryTest extends TestCase
{
    public function test_the_update_quotes_names_and_types_the_description_prefix_for_postgresql(): void
    {
        $connection = new PostgresConnection(new \PDO('sqlite::memory:'), '', '', ['driver' => 'pgsql']);
        $timesheets = (new \ReflectionClass(Timesheets::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Timesheets::class, 'db'))->setValue($timesheets, $connection);
        (new \ReflectionProperty(Timesheets::class, 'dbHelper'))->setValue($timesheets, new DatabaseHelper($connection));
        $add = new \ReflectionMethod(Timesheets::class, 'accumulateAddTimeRow');

        $queries = $connection->pretend(fn () => $add->invoke($timesheets, [
            'userId' => 1, 'ticket' => 2, 'date' => '2026-12-01 00:00:00', 'hours' => 1.5, 'kind' => 'GENERAL_BILLABLE', 'description' => 'More',
        ], '2026-12-01 10:00:00'));

        $this->assertCount(1, $queries);
        // Pretend mode fills in the values; take them out again to look at the statement itself.
        $statement = preg_replace("/'[^']*'/", '?', $queries[0]['query']);
        $this->assertStringContainsString('CONCAT(CAST(? AS TEXT), COALESCE(description, ?))', $statement);
        foreach (['userId', 'ticketId', 'workDate'] as $column) {
            $this->assertStringContainsString('"'.$column.'" = ', $statement);
        }
        $this->assertDoesNotMatchRegularExpression('/\b[a-z]+[A-Z]\w*/', preg_replace('/"[^"]*"/', ' ', $statement), 'unquoted camelCase name');
    }
}

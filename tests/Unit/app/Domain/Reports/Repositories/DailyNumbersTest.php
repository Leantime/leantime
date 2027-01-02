<?php

namespace Unit\app\Domain\Reports\Repositories;

use Illuminate\Database\PostgresConnection;
use Leantime\Core\Db\DatabaseHelper;
use Leantime\Domain\Reports\Models\Reports as ReportsModel;
use Leantime\Domain\Reports\Repositories\Reports;
use Unit\TestCase;

/**
 * The daily numbers of a project with several to-dos. Its list of ids ("3,4") isn't a number, and
 * PostgreSQL refuses it for the number column zp_stats.tickets, so it is neither stored nor summed.
 * Checks the SQL built for PostgreSQL, in pretend mode: nothing runs.
 */
final class DailyNumbersTest extends TestCase
{
    public function test_the_list_of_to_dos_is_neither_stored_nor_summed(): void
    {
        $connection = new PostgresConnection(new \PDO('sqlite::memory:'), '', '', ['driver' => 'pgsql']);
        $reports = (new \ReflectionClass(Reports::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Reports::class, 'db'))->setValue($reports, $connection);
        (new \ReflectionProperty(Reports::class, 'dbHelper'))->setValue($reports, new DatabaseHelper($connection));
        $day = new ReportsModel;
        $day->projectId = 5;
        $day->sum_todos = 2;
        $day->tickets = '3,4';

        $queries = $connection->pretend(function () use ($reports, $day): void {
            $reports->addReport($day);
            $reports->getFullReport(5);
        });

        $this->assertCount(2, $queries);
        $this->assertStringContainsString('"sum_todos"', $queries[0]['query']);
        $this->assertStringContainsString('SUM(sum_todos)', $queries[1]['query']);
        foreach ($queries as $query) {
            $this->assertStringNotContainsString('tickets', $query['query']);
            $this->assertStringNotContainsString('3,4', $query['query']);
        }
    }
}

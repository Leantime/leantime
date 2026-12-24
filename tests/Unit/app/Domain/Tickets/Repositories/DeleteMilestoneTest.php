<?php

namespace Unit\app\Domain\Tickets\Repositories;

use Codeception\Test\Feature\Stub;
use Illuminate\Database\PostgresConnection;
use Leantime\Domain\Tickets\Repositories\Tickets;
use Unit\TestCase;

/**
 * Deleting a milestone first takes it off its to-dos and board items. The column is milestoneid on
 * one table and milestoneId on the other, which PostgreSQL tells apart. Checks the statements in
 * pretend mode: nothing runs.
 */
final class DeleteMilestoneTest extends TestCase
{
    use Stub;

    public function test_each_table_gets_its_own_column_name(): void
    {
        $connection = new PostgresConnection(new \PDO('sqlite::memory:'), '', '', ['driver' => 'pgsql']);
        $tickets = $this->make(Tickets::class, ['connection' => $connection]);

        $queries = array_column($connection->pretend(fn () => $tickets->delMilestone(7)), 'query');

        $this->assertCount(3, $queries);
        $this->assertStringContainsString('update "zp_tickets" set "milestoneid"', $queries[0]);
        $this->assertStringContainsString('update "zp_canvas_items" set "milestoneId"', $queries[1]);
        $this->assertStringContainsString('where "milestoneId" = \'7\'', $queries[1]);
        $this->assertStringContainsString('delete from "zp_tickets"', $queries[2]);
    }
}

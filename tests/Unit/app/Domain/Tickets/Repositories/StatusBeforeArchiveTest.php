<?php

namespace Unit\app\Domain\Tickets\Repositories;

use Illuminate\Database\SQLiteConnection;
use Leantime\Domain\Tickets\Repositories\Tickets as TicketRepository;
use Unit\TestCase;

/**
 * The status a to-do had before it was last archived comes from its status history.
 */
class StatusBeforeArchiveTest extends TestCase
{
    public function test_the_newest_status_that_isnt_archived(): void
    {
        $connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $connection->statement('CREATE TABLE zp_tickethistory (id INTEGER PRIMARY KEY, userId INTEGER, ticketId INTEGER, changeType TEXT, changeValue TEXT, dateModified TEXT)');
        foreach ([[7, 'status', '4'], [7, 'headline', 'Renamed'], [7, 'status', '2'], [7, 'status', '-1'], [8, 'status', '-1']] as [$ticket, $type, $value]) {
            $connection->table('zp_tickethistory')->insert(['userId' => 1, 'ticketId' => $ticket, 'changeType' => $type, 'changeValue' => $value, 'dateModified' => '2026-12-15 10:00:00']);
        }

        $repository = (new \ReflectionClass(TicketRepository::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($repository, 'connection'))->setValue($repository, $connection);

        $this->assertSame(2, $repository->getStatusBeforeArchive(7));
        $this->assertNull($repository->getStatusBeforeArchive(8), 'archived without an earlier recorded status');
        $this->assertNull($repository->getStatusBeforeArchive(9));
    }
}

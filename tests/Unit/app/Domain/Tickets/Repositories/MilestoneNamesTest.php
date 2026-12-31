<?php

namespace Unit\app\Domain\Tickets\Repositories;

use Codeception\Test\Feature\Stub;
use Illuminate\Database\SQLiteConnection;
use Leantime\Domain\Tickets\Repositories\Tickets;
use Unit\TestCase;

/**
 * The milestones of some projects, for linking an import's milestone names.
 */
final class MilestoneNamesTest extends TestCase
{
    use Stub;

    public function test_only_milestones_of_the_given_projects_are_read(): void
    {
        $connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $connection->statement('CREATE TABLE zp_tickets (id INTEGER, headline TEXT, projectId INTEGER, type TEXT, status INTEGER)');
        $connection->table('zp_tickets')->insert([
            ['id' => 1, 'headline' => 'Go live', 'projectId' => 9, 'type' => 'milestone', 'status' => 3],
            ['id' => 2, 'headline' => 'Old plan', 'projectId' => 9, 'type' => 'milestone', 'status' => -1],
            ['id' => 3, 'headline' => 'Go live', 'projectId' => 9, 'type' => 'task', 'status' => 3],
            ['id' => 4, 'headline' => 'Go live', 'projectId' => 12, 'type' => 'milestone', 'status' => 3],
            ['id' => 5, 'headline' => 'Private', 'projectId' => 13, 'type' => 'milestone', 'status' => 3],
        ]);
        $tickets = $this->make(Tickets::class, ['connection' => $connection]);

        $this->assertSame([9 => [1 => 'Go live', 2 => 'Old plan'], 12 => [4 => 'Go live']], $tickets->getMilestoneNames([9, 12]));
        $this->assertSame([], $tickets->getMilestoneNames([]));
    }
}

<?php

namespace Unit\app\Domain\Tickets\Repositories;

use Illuminate\Database\SQLiteConnection;
use Leantime\Core\Db\DatabaseHelper;
use Leantime\Domain\Tickets\Repositories\Tickets;
use Leantime\Domain\Users\Services\Users;
use Unit\TestCase;

/**
 * The to-dos offered in lists to pick from ("Related to", My Timesheet, a time entry) are the ones the
 * full reads return, with only what a list shows. Runs on SQLite.
 */
final class TicketChoicesTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private SQLiteConnection $connection;

    private Tickets $repository;

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $pdo = $this->connection->getPdo();
        $pdo->exec('CREATE TABLE zp_projects (id INTEGER PRIMARY KEY, psettings TEXT, "clientId" INTEGER, state INTEGER)');
        $pdo->exec('CREATE TABLE zp_relationuserproject ("userId" INTEGER, "projectId" INTEGER)');
        $pdo->exec('CREATE TABLE zp_user (id INTEGER PRIMARY KEY, role TEXT)');
        $pdo->exec('CREATE TABLE zp_tickets (id INTEGER PRIMARY KEY, headline TEXT, "projectId" INTEGER, type TEXT, status INTEGER, date TEXT, "dependingTicketId" INTEGER)');

        $this->connection->table('zp_user')->insert([['id' => 7, 'role' => '20'], ['id' => 1, 'role' => '50']]);
        $this->connection->table('zp_projects')->insert([
            ['id' => 1, 'psettings' => 'restricted', 'clientId' => 3, 'state' => 0],   // assigned
            ['id' => 2, 'psettings' => 'all', 'clientId' => 9, 'state' => null],       // open to everyone
            ['id' => 3, 'psettings' => 'clients', 'clientId' => 3, 'state' => 0],      // open to the client
            ['id' => 4, 'psettings' => 'restricted', 'clientId' => 3, 'state' => 0],   // someone else's
            ['id' => 5, 'psettings' => 'restricted', 'clientId' => 3, 'state' => -1],  // assigned, closed
        ]);
        // Some people are assigned to a project twice.
        $this->connection->table('zp_relationuserproject')->insert([
            ['userId' => 7, 'projectId' => 1], ['userId' => 7, 'projectId' => 1], ['userId' => 7, 'projectId' => 5], ['userId' => 8, 'projectId' => 4],
        ]);
        foreach ([
            [11, 'Write report', 1, 'task', 3, null],
            [12, 'Report', 1, 'story', 0, 11],
            [13, 'Launch', 1, 'milestone', 3, null],
            [14, 'Old report', 1, 'task', -1, null],
            [21, 'Shared', 2, 'task', 3, 0],
            [31, 'Client REPORT', 3, 'task', 3, 0],
            [41, 'Hidden report', 4, 'task', 3, 0],
            [51, 'Closed report', 5, 'task', 3, 0],
        ] as [$id, $headline, $project, $type, $status, $parent]) {
            $this->connection->table('zp_tickets')->insert([
                'id' => $id, 'headline' => $headline, 'projectId' => $project, 'type' => $type, 'status' => $status,
                'date' => '2026-12-'.($id % 28 + 1), 'dependingTicketId' => $parent,
            ]);
        }

        app()->instance(Users::class, $this->make(Users::class, ['getUser' => fn ($id): array => ['id' => $id, 'clientId' => 3]]));

        $this->repository = (new \ReflectionClass(Tickets::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Tickets::class, 'connection'))->setValue($this->repository, $this->connection);
        (new \ReflectionProperty(Tickets::class, 'dbHelper'))->setValue($this->repository, new DatabaseHelper($this->connection));
    }

    /**
     * @param  object[]  $choices
     * @return int[]
     */
    private function ids(array $choices): array
    {
        return array_map(fn (object $choice): int => (int) $choice->id, $choices);
    }

    public function test_the_week_offers_the_to_dos_of_a_persons_projects_newest_first(): void
    {
        $this->assertSame([51, 31, 21, 14, 12, 11], $this->ids($this->repository->getUsersTicketChoices(7, 0, '', 50)));
        $this->assertSame([14, 11], $this->ids($this->repository->getUsersTicketChoices(7, 1, '', 50, [12])), 'one project, without a to-do that has a row');
        $this->assertSame([51, 31], $this->ids($this->repository->getUsersTicketChoices(7, 0, '', 2)));
    }

    public function test_a_time_entry_offers_open_to_dos_once_and_its_own_always(): void
    {
        session(['userdata' => ['id' => 7, 'clientId' => 3]]);
        $offered = $this->ids($this->repository->getVisibleTicketChoices(0, '', 50));
        sort($offered);
        $this->assertSame([11, 12, 13, 21, 31], $offered, 'not archived (14), not closed (51), nothing hidden (41)');

        $this->assertSame([51], $this->ids($this->repository->getVisibleTicketChoices(0, '', 1, 51)));
        $this->assertSame([], $this->repository->getVisibleTicketChoices(0, '', 1, 41), "someone else's to-do stays hidden");

        $this->assertSame([31, 13, 12, 11], $this->ids($this->repository->getVisibleTicketChoices(0, '', 50, clientId: 3)), 'one client, still without the hidden one (41)');
        $this->assertSame([21], $this->ids($this->repository->getVisibleTicketChoices(0, '', 50, clientId: 9)));

        session(['userdata' => ['id' => 1, 'clientId' => 0]]);
        $this->assertSame([41], $this->ids($this->repository->getVisibleTicketChoices(4, '', 50)), 'an owner sees every project');
    }

    public function test_a_to_do_can_belong_to_any_other_one_of_its_project_except_its_children(): void
    {
        $this->assertSame([14, 12, 11], $this->ids($this->repository->getParentChoices(0, 1, '', 50)));
        $this->assertSame([14], $this->ids($this->repository->getParentChoices(11, 1, '', 50)), 'not itself, not its child');
        $this->assertSame([], $this->repository->getParentChoices(11, 1, '', 1, 12));
        $this->assertSame([12], $this->ids($this->repository->getParentChoices(14, 1, '', 1, 12)));
    }

    public function test_a_search_finds_titles_and_ids_with_exact_matches_first(): void
    {
        $this->assertSame([12, 14, 11], $this->ids($this->repository->getParentChoices(0, 1, ' report ', 50)));
        $this->assertSame([12], $this->ids($this->repository->getParentChoices(0, 1, 'REPORT', 1)));
        $this->assertSame([31], $this->ids($this->repository->getUsersTicketChoices(7, 0, '31', 50)));
        $this->assertSame([], $this->repository->getUsersTicketChoices(7, 0, '99999999999999999999', 50));

        $this->connection->table('zp_tickets')->insert(['id' => 2147483647, 'headline' => 'Last', 'projectId' => 1, 'type' => 'task', 'status' => 3, 'date' => '2026-12-01']);
        $this->assertSame([2147483647], $this->ids($this->repository->getUsersTicketChoices(7, 0, '2147483647', 50)));
    }
}

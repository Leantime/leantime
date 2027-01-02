<?php

namespace Unit\app\Domain\Tickets\Repositories;

use Illuminate\Database\SQLiteConnection;
use Leantime\Core\Db\DatabaseHelper;
use Leantime\Core\Support\EntityRelationshipEnum;
use Leantime\Domain\Tickets\Repositories\Tickets;
use Unit\TestCase;

/**
 * countTicketGroups() counts exactly the to-dos simpleTicketQuery() returns, in one row per project,
 * status, type and milestone. Runs both on SQLite.
 */
final class CountTicketGroupsTest extends TestCase
{
    private Tickets $repository;

    protected function setUp(): void
    {
        parent::setUp();

        session(['userdata' => ['id' => 7, 'role' => 'editor', 'clientId' => 3]]);
        $connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $columns = ['headline', 'description', 'date', 'sprint', 'storypoints', 'sortindex', 'dateToFinish', 'priority', 'tags', 'userId', 'dependingTicketId', 'planHours', 'editFrom', 'editTo', 'hourRemaining'];
        $connection->statement('CREATE TABLE zp_tickets (id INTEGER PRIMARY KEY, projectId INTEGER, status INTEGER, type TEXT, milestoneid INTEGER, editorId TEXT, '.implode(' TEXT, ', $columns).' TEXT)');
        $connection->statement('CREATE TABLE zp_projects (id INTEGER PRIMARY KEY, name TEXT, details TEXT, psettings TEXT, clientId INTEGER, state INTEGER)');
        $connection->statement('CREATE TABLE zp_user (id INTEGER PRIMARY KEY, role TEXT, clientId INTEGER)');
        $connection->statement('CREATE TABLE zp_relationuserproject (userId INTEGER, projectId INTEGER)');
        $connection->statement('CREATE TABLE zp_entity_relationship (entityA INTEGER, entityAType TEXT, entityB INTEGER, entityBType TEXT, relationship TEXT)');

        $connection->table('zp_user')->insert([['id' => 7, 'role' => '20', 'clientId' => 3], ['id' => 8, 'role' => '20', 'clientId' => 3]]);
        $connection->table('zp_projects')->insert([
            ['id' => 4, 'psettings' => 'restricted', 'clientId' => 1, 'state' => null], // assigned
            ['id' => 5, 'psettings' => 'restricted', 'clientId' => 1, 'state' => null], // not theirs
            ['id' => 6, 'psettings' => 'clients', 'clientId' => 3, 'state' => 0],       // open to their client
            ['id' => 9, 'psettings' => 'all', 'clientId' => 1, 'state' => -1],          // closed
        ]);
        $connection->table('zp_relationuserproject')->insert(['userId' => 7, 'projectId' => 4]);

        $id = 0;
        $add = function (int $times, int $projectId, int $status, ?string $type, ?int $milestoneId, string $editorId = '7') use ($connection, &$id): void {
            for ($i = 0; $i < $times; $i++) {
                $connection->table('zp_tickets')->insert(['id' => ++$id, 'projectId' => $projectId, 'status' => $status, 'type' => $type, 'milestoneid' => $milestoneId, 'editorId' => $editorId]);
            }
        };
        $add(3, 4, 3, 'task', 11);
        $add(2, 4, 0, 'task', 11);
        $add(1, 4, 3, 'task', null);
        $add(1, 4, 3, '', 0);          // no type is a task, no milestone is 0
        $add(2, 4, 3, 'bug', 11);
        $add(4, 5, 3, 'task', 11);     // a project they can't see
        $add(2, 6, 3, 'task', 11);
        $add(3, 9, 3, 'task', 11);
        $add(2, 4, 3, 'task', 11, '8'); // another person's, they collaborate on the last one
        $connection->table('zp_entity_relationship')->insert([
            'entityA' => $id, 'entityAType' => 'Ticket', 'entityB' => 7, 'entityBType' => 'User', 'relationship' => EntityRelationshipEnum::Collaborator->value,
        ]);

        $this->repository = (new \ReflectionClass(Tickets::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Tickets::class, 'connection'))->setValue($this->repository, $connection);
        (new \ReflectionProperty(Tickets::class, 'dbHelper'))->setValue($this->repository, new DatabaseHelper($connection));
    }

    /** @return array<string, int> Count by "project status type milestone". */
    private function counted(mixed ...$arguments): array
    {
        $counts = [];
        foreach ($this->repository->countTicketGroups(...$arguments) as $group) {
            $counts["{$group['projectId']} {$group['status']} {$group['type']} {$group['milestoneid']}"] = $group['count'];
        }
        ksort($counts);

        return $counts;
    }

    public function test_the_persons_todos_in_projects_they_can_see(): void
    {
        $this->assertSame([
            '4 0 task 11' => 2,
            '4 3 bug 11' => 2,
            '4 3 task 0' => 2,
            '4 3 task 11' => 4, // three of theirs and the one they collaborate on
            '6 3 task 11' => 2,
            '9 3 task 11' => 3,
        ], $this->counted(7, null));

        $this->assertArrayNotHasKey('9 3 task 11', $this->counted(7, null, excludeClosedProjects: true));
        $this->assertSame(['6 3 task 11' => 2], $this->counted(7, 6));
        $this->assertSame(['4 3 bug 11' => 2], $this->counted(7, null, ['bug']));
        $this->assertSame([], $this->counted(7, 5));
    }

    public function test_it_counts_what_the_list_returns(): void
    {
        foreach ([[7, null], [null, null], [8, null], [7, 4], [7, null, ['task']], [7, null, [], true], [null, 4, ['bug'], true]] as $arguments) {
            $listed = [];
            foreach ($this->repository->simpleTicketQuery(...$arguments) as $ticket) {
                $key = "{$ticket['projectId']} {$ticket['status']} {$ticket['type']} ".(int) $ticket['milestoneid'];
                $listed[$key] = ($listed[$key] ?? 0) + 1;
            }
            ksort($listed);

            $this->assertNotSame([], $listed);
            $this->assertSame($listed, $this->counted(...$arguments));
        }
    }

    public function test_the_list_can_be_narrowed_to_each_projects_open_statuses(): void
    {
        $rows = fn (?array $statusesByProject): array => array_count_values(array_map(
            fn (array $ticket): string => "{$ticket['projectId']} {$ticket['status']}",
            $this->repository->simpleTicketQuery(7, null, statusesByProject: $statusesByProject)
        ));

        $all = $rows(null);
        ksort($all);
        $this->assertSame(['4 0' => 2, '4 3' => 8, '6 3' => 2, '9 3' => 3], $all);
        // Status 0 is open in project 4 only, project 9 isn't asked for, 5 isn't theirs to see.
        $narrowed = $rows([4 => [0], 5 => [3], 6 => [3, 0]]);
        ksort($narrowed);
        $this->assertSame(['4 0' => 2, '6 3' => 2], $narrowed);
        $this->assertSame([], $rows([]));
        $this->assertSame([], $rows([4 => []]), 'a project without open statuses, not status 0');
    }

    /** Old to-dos can be without a project. People who see every project see those too. */
    public function test_narrowing_by_status_keeps_todos_without_a_project(): void
    {
        $connection = (new \ReflectionProperty(Tickets::class, 'connection'))->getValue($this->repository);
        $connection->table('zp_user')->insert(['id' => 1, 'role' => '50', 'clientId' => 0]);
        $connection->table('zp_tickets')->insert([
            ['id' => 90, 'projectId' => null, 'status' => 3, 'editorId' => '1'],
            ['id' => 91, 'projectId' => null, 'status' => 0, 'editorId' => '1'],
        ]);
        session(['userdata' => ['id' => 1, 'role' => 'owner', 'clientId' => 0]]);

        $this->assertSame([90], array_column($this->repository->simpleTicketQuery(1, null, statusesByProject: ['' => [3], 4 => [3]]), 'id'));
        $this->assertEqualsCanonicalizing([90, 91], array_column($this->repository->simpleTicketQuery(1, null, statusesByProject: ['' => [3, 0]]), 'id'));
    }
}

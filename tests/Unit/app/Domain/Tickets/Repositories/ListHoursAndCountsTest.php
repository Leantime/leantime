<?php

namespace Unit\app\Domain\Tickets\Repositories;

use Illuminate\Database\SQLiteConnection;
use Leantime\Core\Db\DatabaseHelper;
use Leantime\Domain\Tickets\Repositories\Tickets;
use Unit\TestCase;

/**
 * A list of to-dos shows logged hours and the numbers of comments, files and subtasks. They used to
 * be added up for every to-do in the workspace each time a list opened. Now they are read for the
 * to-dos in the list. Runs against an in-memory SQLite database.
 */
final class ListHoursAndCountsTest extends TestCase
{
    private SQLiteConnection $connection;

    private Tickets $tickets;

    protected function setUp(): void
    {
        parent::setUp();
        session(['userdata' => ['id' => 5, 'clientId' => 0]]);

        $this->connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        foreach ([
            'zp_tickets' => 'headline, type, description, projectId, status, date, dateToFinish, sprint, storypoints, priority, hourRemaining, planHours, tags, editorId, editFrom, editTo, dependingTicketId, milestoneid, sortindex, kanbanSortIndex, modified, userId',
            'zp_projects' => 'name, clientId, psettings, state',
            'zp_clients' => 'name',
            'zp_user' => 'firstname, lastname, profileId, role',
            'zp_sprints' => 'name',
            'zp_relationuserproject' => 'userId, projectId',
            'zp_timesheets' => 'ticketId, hours',
            'zp_comment' => 'module, moduleId',
            'zp_file' => 'module, moduleId',
        ] as $table => $columns) {
            $this->connection->statement("CREATE TABLE $table (id INTEGER PRIMARY KEY, $columns)");
        }

        $this->connection->table('zp_projects')->insert([['id' => 1, 'name' => 'Mine'], ['id' => 2, 'name' => 'Another one of mine']]);
        $this->connection->table('zp_relationuserproject')->insert([['userId' => 5, 'projectId' => 1], ['userId' => 5, 'projectId' => 2]]);
        $this->connection->table('zp_tickets')->insert([
            ['id' => 10, 'projectId' => 1, 'type' => 'task', 'status' => 3, 'dependingTicketId' => null],
            ['id' => 11, 'projectId' => 1, 'type' => 'task', 'status' => 3, 'dependingTicketId' => null],
            ['id' => 20, 'projectId' => 2, 'type' => 'subtask', 'status' => 3, 'dependingTicketId' => 10],
            ['id' => 21, 'projectId' => 2, 'type' => 'task', 'status' => 3, 'dependingTicketId' => null],
        ]);
        $this->connection->table('zp_timesheets')->insert([['ticketId' => 10, 'hours' => 1.25], ['ticketId' => 10, 'hours' => 2], ['ticketId' => 21, 'hours' => 8]]);
        $this->connection->table('zp_comment')->insert([
            ['module' => 'ticket', 'moduleId' => 10], ['module' => 'ticket', 'moduleId' => 10],
            ['module' => 'project', 'moduleId' => 11], ['module' => 'ticket', 'moduleId' => 21],
        ]);
        $this->connection->table('zp_file')->insert([['module' => 'ticket', 'moduleId' => 10], ['module' => 'project', 'moduleId' => 11]]);

        $this->tickets = (new \ReflectionClass(Tickets::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Tickets::class, 'connection'))->setValue($this->tickets, $this->connection);
        (new \ReflectionProperty(Tickets::class, 'dbHelper'))->setValue($this->tickets, new DatabaseHelper($this->connection));

        $this->connection->enableQueryLog();
    }

    protected function tearDown(): void
    {
        session()->forget('userdata');
        parent::tearDown();
    }

    public function test_each_todo_has_its_own_hours_and_counts(): void
    {
        $rows = array_column($this->tickets->getAllBySearchCriteria(['currentProject' => 1]), null, 'id');

        $numbers = fn (int $id): array => array_map(floatval(...), array_intersect_key($rows[$id], array_flip(['bookedHours', 'commentCount', 'fileCount', 'subtaskCount'])));
        $this->assertEquals(['bookedHours' => 3.25, 'commentCount' => 2, 'fileCount' => 1, 'subtaskCount' => 1], $numbers(10));
        $this->assertEquals(['bookedHours' => 0, 'commentCount' => 0, 'fileCount' => 0, 'subtaskCount' => 0], $numbers(11));
    }

    public function test_hours_are_added_up_for_the_todos_in_the_list_only(): void
    {
        $this->tickets->getAllBySearchCriteria(['currentProject' => 1]);

        $reads = array_filter(array_column($this->connection->getQueryLog(), 'query'), fn (string $sql): bool => (bool) preg_match('/zp_(timesheets|comment|file)/', $sql));
        $this->assertCount(3, $reads);
        foreach ($reads as $sql) {
            $this->assertMatchesRegularExpression('/ in \((10, 11|11, 10)\)/', $sql);
        }
    }

    public function test_without_counts_only_the_hours_are_read(): void
    {
        $rows = array_column($this->tickets->getAllBySearchCriteria(['currentProject' => 1], 'standard', null, false), null, 'id');

        $this->assertEquals(3.25, $rows[10]['bookedHours']);
        $this->assertSame(0, $rows[10]['commentCount']);
        $this->assertDoesNotMatchRegularExpression('/zp_(comment|file)/', implode(' ', array_column($this->connection->getQueryLog(), 'query')));
    }

    public function test_an_empty_list_reads_nothing_more(): void
    {
        $this->assertSame([], $this->tickets->getAllBySearchCriteria(['currentProject' => 99]));
        $this->assertCount(1, $this->connection->getQueryLog());
    }
}

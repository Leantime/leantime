<?php

namespace Unit\app\Domain\Tickets\Repositories;

use Illuminate\Database\SQLiteConnection;
use Leantime\Core\Db\DatabaseHelper;
use Leantime\Domain\Goalcanvas\Repositories\Goalcanvas;
use Leantime\Domain\Projects\Repositories\Projects as ProjectRepository;
use Leantime\Domain\Reports\Repositories\Reports;
use Leantime\Domain\Tickets\Repositories\Tickets;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Unit\TestCase;

/**
 * To-dos in a "Not counted" status (status type NONE) used to stay in the totals, so a project
 * with canceled to-dos could never reach 100%. They leave the total and the done count everywhere
 * progress is worked out. Archived to-dos count as done unless archived is set to "Not counted".
 *
 * Runs the real queries against an in-memory SQLite database.
 */
final class NotCountedStatusTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    private const PROJECT = 1;

    private const MILESTONE = 10;

    /** The default statuses plus one set to "Not counted". */
    private const LABELS = [
        3 => ['name' => 'New', 'statusType' => 'NEW'],
        4 => ['name' => 'In Progress', 'statusType' => 'INPROGRESS'],
        0 => ['name' => 'Done', 'statusType' => 'DONE'],
        7 => ['name' => 'Canceled', 'statusType' => 'NONE'],
        -1 => ['name' => 'Archived', 'statusType' => 'DONE'],
    ];

    private const ARCHIVED_NOT_COUNTED = [-1 => ['name' => 'Archived', 'statusType' => 'NONE']] + self::LABELS;

    private SQLiteConnection $connection;

    private DatabaseHelper $dbHelper;

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $this->connection->statement('CREATE TABLE zp_tickets (
            id INTEGER PRIMARY KEY, type TEXT, projectId INTEGER, status INTEGER, storypoints REAL,
            milestoneid INTEGER, sprint INTEGER, planHours REAL, hourRemaining REAL
        )');
        $this->connection->statement('CREATE TABLE zp_timesheets (id INTEGER PRIMARY KEY, ticketId INTEGER, hours REAL)');

        // SQLite has no NOW() or GROUP_CONCAT separator keyword; the rest is the real helper.
        $this->dbHelper = new class($this->connection) extends DatabaseHelper
        {
            public function yesterdayDate(): string
            {
                return "DATE('now', '-1 day')";
            }

            public function stringAggregate(string $column, string $separator = ','): string
            {
                return "GROUP_CONCAT({$column})";
            }
        };
    }

    /** @param array<int, array{0: ?int, 1?: int}> $todos status and effort (3 when left out) of each to-do in the milestone */
    private function insertTodos(array $todos): void
    {
        $this->connection->table('zp_tickets')->insert([
            'id' => self::MILESTONE, 'type' => 'milestone', 'projectId' => self::PROJECT, 'status' => 3,
        ]);
        foreach ($todos as $i => $todo) {
            $this->connection->table('zp_tickets')->insert([
                'id' => 100 + $i, 'type' => 'task', 'projectId' => self::PROJECT, 'status' => $todo[0],
                'storypoints' => $todo[1] ?? 3, 'milestoneid' => self::MILESTONE, 'planHours' => 2, 'hourRemaining' => 1,
            ]);
        }
    }

    private function tickets(array $labels = self::LABELS): Tickets
    {
        $repository = Mockery::mock(Tickets::class)->makePartial();
        $repository->shouldReceive('getStateLabels')->andReturn($labels);
        (new \ReflectionProperty(Tickets::class, 'connection'))->setValue($repository, $this->connection);
        (new \ReflectionProperty(Tickets::class, 'dbHelper'))->setValue($repository, $this->dbHelper);

        return $repository;
    }

    private function goalMilestoneProgress(array $labels = self::LABELS): int
    {
        $goals = (new \ReflectionClass(Goalcanvas::class))->newInstanceWithoutConstructor();
        foreach (['dbConnection' => $this->connection, 'dbHelper' => $this->dbHelper, 'ticketRepository' => $this->tickets($labels)] as $name => $value) {
            (new \ReflectionProperty(Goalcanvas::class, $name))->setValue($goals, $value);
        }

        return $goals->getMilestoneProgressForIds([self::MILESTONE])[self::MILESTONE];
    }

    private function report(array $labels = self::LABELS): array|false
    {
        app()->instance(Tickets::class, $this->tickets($labels));
        app()->instance(ProjectRepository::class, Mockery::mock(ProjectRepository::class, ['getUsersAssignedToProject' => []]));

        $reports = (new \ReflectionClass(Reports::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Reports::class, 'db'))->setValue($reports, $this->connection);
        (new \ReflectionProperty(Reports::class, 'dbHelper'))->setValue($reports, $this->dbHelper);

        return $reports->runTicketReport(self::PROJECT, '');
    }

    public function test_the_ids_come_from_the_status_type(): void
    {
        $this->assertSame([7], Tickets::notCountedStatusIds(self::LABELS));
        $this->assertEqualsCanonicalizing([-1, 7], Tickets::notCountedStatusIds(self::ARCHIVED_NOT_COUNTED));
        $this->assertSame([], Tickets::notCountedStatusIds([]));
    }

    public function test_a_custom_not_counted_status_leaves_the_total_and_the_done_count(): void
    {
        $this->insertTodos([[0, 2], [3, 2], [7, 13]]);

        $this->assertSame(
            ['allCount' => 2, 'closedCount' => 1, 'allEffort' => 4.0, 'closedEffort' => 2.0],
            $this->tickets()->getProjectProgressAggregates(self::PROJECT, 3)
        );
        $this->assertSame(2, $this->tickets()->getNumberOfAllTickets(self::PROJECT));
        $this->assertEquals(4, $this->tickets()->getEffortOfAllTickets(self::PROJECT, 3));
        $this->assertEquals(2, $this->tickets()->getAverageTodoSize(self::PROJECT));
        $this->assertSame(50, $this->goalMilestoneProgress());

        $report = $this->report();
        $this->assertEquals([2, 1, 0, 1], [$report['sum_todos'], $report['sum_open_todos'], $report['sum_progres_todos'], $report['sum_closed_todos']]);
        $this->assertEquals([4, 2, 0], [$report['sum_points'], $report['sum_todos_s'], $report['sum_todos_xxl']]);
        $this->assertEquals([6, 3], [$report['sum_planned_hours'], $report['sum_estremaining_hours']], 'hours stay as they are');
    }

    public function test_archived_counts_as_done_by_default(): void
    {
        $this->insertTodos([[-1], [3]]);

        $this->assertSame(
            ['allCount' => 2, 'closedCount' => 1, 'allEffort' => 6.0, 'closedEffort' => 3.0],
            $this->tickets()->getProjectProgressAggregates(self::PROJECT, 3)
        );
        $this->assertSame(50, $this->goalMilestoneProgress());
        $this->assertEquals([2, 1], [$this->report()['sum_todos'], $this->report()['sum_closed_todos']]);
    }

    /** @dataProvider openTypes */
    public function test_archived_counts_as_done_also_when_its_type_is_an_open_one(string $type): void
    {
        $labels = [-1 => ['name' => 'Archived', 'statusType' => $type]] + self::LABELS;
        $this->insertTodos([[-1], [3]]);

        $aggregates = $this->tickets($labels)->getProjectProgressAggregates(self::PROJECT, 3);
        $this->assertSame([2, 1], [$aggregates['allCount'], $aggregates['closedCount']]);
        $this->assertSame(50, $this->goalMilestoneProgress($labels));

        $report = $this->report($labels);
        $this->assertEquals([1, 0, 1], [$report['sum_open_todos'], $report['sum_progres_todos'], $report['sum_closed_todos']]);
    }

    /** @return array<string, array{string}> */
    public static function openTypes(): array
    {
        return ['New' => ['NEW'], 'In progress' => ['INPROGRESS']];
    }

    public function test_archived_set_to_not_counted_leaves_the_numbers(): void
    {
        $this->insertTodos([[-1], [0], [3], [3]]);

        $aggregates = $this->tickets(self::ARCHIVED_NOT_COUNTED)->getProjectProgressAggregates(self::PROJECT, 3);
        $this->assertSame([3, 1], [$aggregates['allCount'], $aggregates['closedCount']]);
        $this->assertSame(33, $this->goalMilestoneProgress(self::ARCHIVED_NOT_COUNTED));

        $report = $this->report(self::ARCHIVED_NOT_COUNTED);
        $this->assertEquals([3, 1], [$report['sum_todos'], $report['sum_closed_todos']]);
    }

    public function test_an_empty_project_has_no_progress(): void
    {
        $this->assertSame(
            ['allCount' => 0, 'closedCount' => 0, 'allEffort' => 0.0, 'closedEffort' => 0.0],
            $this->tickets()->getProjectProgressAggregates(self::PROJECT, null)
        );
        $this->assertFalse($this->report());

        $this->insertTodos([]);
        $this->assertSame(0, $this->goalMilestoneProgress());
    }

    public function test_only_not_counted_to_dos_make_no_progress_and_no_error(): void
    {
        $this->insertTodos([[7], [-1]]);

        $this->assertSame(
            ['allCount' => 0, 'closedCount' => 0, 'allEffort' => 0.0, 'closedEffort' => 0.0],
            $this->tickets(self::ARCHIVED_NOT_COUNTED)->getProjectProgressAggregates(self::PROJECT, null)
        );
        $this->assertSame(0, $this->goalMilestoneProgress(self::ARCHIVED_NOT_COUNTED));

        $report = $this->report(self::ARCHIVED_NOT_COUNTED);
        $this->assertEquals([0, 0, 0], [$report['sum_todos'], $report['sum_closed_todos'], $report['sum_points']]);
    }

    public function test_the_default_done_id_is_not_done_when_no_status_is_done(): void
    {
        // Status 0 is New here. An empty "done" list used to be read as status 0.
        $labels = [0 => ['name' => 'New', 'statusType' => 'NEW'], -1 => ['name' => 'Archived', 'statusType' => 'NONE']];
        $this->insertTodos([[0]]);

        $this->assertSame(0, $this->goalMilestoneProgress($labels));
        $report = $this->report($labels);
        $this->assertEquals([1, 1, 0], [$report['sum_todos'], $report['sum_open_todos'], $report['sum_closed_todos']]);
    }

    public function test_the_status_summary_counts_archived_to_dos_and_does_not_list_them(): void
    {
        session(['userdata' => ['id' => 4, 'clientId' => 2]]);
        foreach (['modified', 'date', 'headline', 'editorId', 'dependingTicketId', 'dateToFinish'] as $column) {
            $this->connection->statement("ALTER TABLE zp_tickets ADD COLUMN {$column} TEXT");
        }
        $this->connection->statement('CREATE TABLE zp_projects (id INTEGER PRIMARY KEY, name TEXT, state INTEGER, psettings TEXT, clientId INTEGER)');
        $this->connection->statement('CREATE TABLE zp_user (id INTEGER PRIMARY KEY, role INTEGER)');
        $this->connection->statement('CREATE TABLE zp_relationuserproject (id INTEGER PRIMARY KEY, userId INTEGER, projectId INTEGER)');
        $this->connection->statement('CREATE TABLE zp_comment (id INTEGER PRIMARY KEY, module TEXT, moduleId INTEGER)');
        $this->connection->table('zp_projects')->insert(['id' => self::PROJECT, 'name' => 'Project', 'state' => 0, 'psettings' => 'all']);
        $this->insertTodos([[0], [-1], [-1], [3], [null]]);

        $counts = $this->tickets()->countTicketsByProjectAndStatus(self::PROJECT, '', true);
        $this->assertEqualsCanonicalizing([[null, 1], [-1, 2], [0, 1], [3, 1]], array_map(fn (array $row): array => [$row['status'], $row['count']], $counts));

        foreach (['DONE' => [100], 'NOT_DONE' => [103], 'INPROGRESS' => []] as $type => $ids) {
            $active = $this->tickets()->getActiveTicketSummaries(self::PROJECT, '', true, $type, 50);
            $this->assertEquals($ids, array_column($active['rows'], 'id'), $type);
        }
    }

    public function test_a_to_do_without_a_status_stays_in_the_total(): void
    {
        $this->insertTodos([[null], [0], [7]]);

        $aggregates = $this->tickets()->getProjectProgressAggregates(self::PROJECT, 3);
        $this->assertSame([2, 1], [$aggregates['allCount'], $aggregates['closedCount']]);
        $this->assertSame(50, $this->goalMilestoneProgress());
        $this->assertEquals(2, $this->report()['sum_todos']);
    }
}

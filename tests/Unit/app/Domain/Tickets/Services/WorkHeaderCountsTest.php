<?php

namespace Unit\app\Domain\Tickets\Services;

use Illuminate\Database\SQLiteConnection;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Language;
use Leantime\Core\Support\DateTimeHelper;
use Leantime\Core\Support\EntityRelationshipEnum;
use Leantime\Domain\Clients\Services\Clients;
use Leantime\Domain\Comments\Services\Comments;
use Leantime\Domain\Goalcanvas\Repositories\Goalcanvas as GoalcanvasRepository;
use Leantime\Domain\Goalcanvas\Services\Goalcanvas;
use Leantime\Domain\Projects\Services\Projects;
use Leantime\Domain\Setting\Repositories\Setting;
use Leantime\Domain\Sprints\Services\Sprints;
use Leantime\Domain\Tickets\Repositories\TicketHistory;
use Leantime\Domain\Tickets\Repositories\Tickets as TicketRepository;
use Leantime\Domain\Tickets\Services\Tickets;
use Leantime\Domain\Timesheets\Repositories\Timesheets as TimesheetRepository;
use Leantime\Domain\Timesheets\Services\Timesheets;
use Unit\TestCase;

/**
 * Two numbers in the header of My Work: goals the person's open to-dos help with, and to-dos done
 * in the last week. They are read for all to-dos at once and must match what looking up each
 * to-do on its own gave.
 */
final class WorkHeaderCountsTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private SQLiteConnection $connection;

    /** @var array<int, int> Projects where goal permissions were checked. */
    private array $checkedProjects = [];

    /** @var array<int, string> The ids each search for to-dos was narrowed to. */
    private array $askedIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        session(['userdata' => ['id' => 7, 'role' => 'editor', 'clientId' => 0]]);
        $this->checkedProjects = [];
        $this->askedIds = [];
        $this->connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $this->connection->statement('CREATE TABLE zp_tickethistory (
            id INTEGER PRIMARY KEY, userId INTEGER, ticketId INTEGER, changeType TEXT, changeValue TEXT, dateModified TEXT
        )');
        $this->connection->statement('CREATE TABLE zp_tickets (id INTEGER PRIMARY KEY, editorId TEXT)');
        $this->connection->statement('CREATE TABLE zp_entity_relationship (
            entityA INTEGER, entityAType TEXT, entityB INTEGER, entityBType TEXT, relationship TEXT
        )');
    }

    // ── Goals the open to-dos help with ──

    public function test_goals_are_counted_once_however_many_todos_and_milestones_lead_to_them(): void
    {
        $asked = [];
        $service = $this->service(
            [$this->todo(1, 4, 11), $this->todo(2, 4, 11), $this->todo(3, 4, 12), $this->todo(4, 5, 21), $this->todo(5, 4, 0), $this->todo(6, 4, null), $this->todo(7, 4, '')],
            goals: $this->goalsRepository([11 => [100, 101], 12 => [101], 21 => [200]], $asked),
        );

        $goals = $service->goalsRelatedToWork(7);

        $this->assertSame([100, 101, 200], array_keys($goals));
        $this->assertSame($goals[200]['id'], 200);
        $this->assertCount(1, $asked, 'one read for all to-dos');
        $this->assertSame([4, 5], $this->checkedProjects, 'one permission check per project');
    }

    public function test_only_open_todos_lead_to_goals(): void
    {
        $asked = [];
        $goals = $this->goalsRepository([11 => [100], 12 => [101], 13 => [102], 14 => [103], 15 => [104]], $asked);
        $todos = [
            $this->todo(1, 4, 11),
            ['status' => 0] + $this->todo(2, 4, 12),               // done
            ['status' => 99] + $this->todo(3, 4, 13),              // a status that is gone
            ['status' => -1] + $this->todo(4, 4, 14),              // archived
            ['type' => 'milestone'] + $this->todo(5, 4, 15),       // a milestone, not a to-do
            ['type' => 'Milestone'] + $this->todo(6, 4, 15),       // the same, in another spelling
        ];

        $this->assertSame([100], array_keys($this->service($todos, goals: $goals)->goalsRelatedToWork(7)));
    }

    public function test_done_counts_however_the_project_wrote_it(): void
    {
        $asked = [];
        $goals = $this->goalsRepository([61 => [300]], $asked);

        $this->assertSame([], $this->service([['status' => 5] + $this->todo(1, 6, 61)], goals: $goals)->goalsRelatedToWork(7));
    }

    /** Each row of the count stands for all to-dos of one project, status, type and milestone. */
    public function test_the_counter_adds_up_the_todos_of_each_group(): void
    {
        $repository = $this->make(TicketRepository::class, [
            'countTicketGroups' => [
                ['projectId' => 4, 'status' => 3, 'type' => 'task', 'milestoneid' => 0, 'count' => 5],
                ['projectId' => 4, 'status' => 0, 'type' => 'task', 'milestoneid' => 0, 'count' => 20],
                ['projectId' => 5, 'status' => 0, 'type' => 'bug', 'milestoneid' => 2, 'count' => 3],  // new there
                ['projectId' => 5, 'status' => 99, 'type' => 'task', 'milestoneid' => 0, 'count' => 2], // a status that is gone
            ],
            'getStateLabels' => fn ($projectId) => $this->labels()[$projectId],
        ]);
        $service = (new \ReflectionClass(Tickets::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Tickets::class, 'ticketRepository'))->setValue($service, $repository);

        $this->assertSame(30, $service->simpleTicketCounter(7));
        $this->assertSame(10, $service->simpleTicketCounter(7, status: 'not_done'));
        $this->assertSame(20, $service->simpleTicketCounter(7, status: 'DONE'));
        $this->assertSame(8, $service->simpleTicketCounter(7, status: 'NEW'));
    }

    public function test_goals_in_projects_the_person_may_not_view_are_left_out(): void
    {
        $asked = [];
        $goals = $this->goalsRepository([11 => [100], 21 => [200]], $asked);
        $todos = [$this->todo(1, 4, 11), $this->todo(2, 5, 21)];

        $this->assertSame([100], array_keys($this->service($todos, goals: $goals, viewable: [4])->goalsRelatedToWork(7)));
        $this->assertSame([], $this->service($todos, goals: $goals, viewable: [])->goalsRelatedToWork(7));
    }

    public function test_no_todos_no_milestones_or_no_goals_count_as_zero(): void
    {
        $asked = [];
        $none = $this->goalsRepository([], $asked);

        $this->assertSame([], $this->service([], goals: $none)->goalsRelatedToWork(7));
        $this->assertSame([], $this->service([$this->todo(1, 4, null)], goals: $none)->goalsRelatedToWork(7));
        $this->assertSame([], $this->service([$this->todo(1, 4, 11)], goals: $none)->goalsRelatedToWork(7));
    }

    // ── To-dos done in the last week ──

    public function test_done_todos_match_the_lookup_for_each_todo(): void
    {
        $this->change(1, 'status', '0', '-1 day');
        $this->change(2, 'status', '0', '-20 days');            // done too long ago
        $this->change(3, 'priority', '0', '-1 day');            // not a status
        $this->change(4, 'status', '0', '-3 days');             // done, reopened, done again
        $this->change(4, 'status', '3', '-2 days');
        $this->change(4, 'status', '0', '-1 day');
        $this->change(5, 'status', '7', '-1 day');              // project 5's own "done"
        $this->change(6, 'status', '0', '-1 day');              // "0" is not done in project 5
        $this->change(7, 'status', '99', '-1 day');             // a status that is gone
        $this->change(8, 'status', '0', '-1 day');              // done and opened again
        $this->change(900, 'status', '0', '-1 day');            // another person's to-do
        $this->connection->table('zp_tickets')->insert(['id' => 900, 'editorId' => '8']);

        $todos = [
            $this->done(4, 4), $this->done(1, 4), $this->done(2, 4), $this->done(3, 4), $this->done(5, 5),
            $this->done(6, 5), $this->done(7, 4), $this->todo(8, 4), $this->done(9, 4),
        ];

        $done = array_column($this->service($todos)->getRecentlyCompletedTicketsByUser(7), 'id');

        $this->assertSame($this->doneOneTodoAtATime($todos), $done);
        $this->assertSame([4, 1, 5], $done, 'the to-do that was done twice counts once');
    }

    public function test_a_todo_the_person_collaborates_on_counts(): void
    {
        $todo = $this->done(1, 4);
        $service = $this->service([$todo]);
        $this->connection->table('zp_tickets')->update(['editorId' => '8']);
        $this->change(1, 'status', '0', '-1 day');
        $this->assertSame([], $service->getRecentlyCompletedTicketsByUser(7));

        $this->connection->table('zp_entity_relationship')->insert([
            'entityA' => 1, 'entityAType' => 'Ticket', 'entityB' => 7, 'entityBType' => 'User', 'relationship' => EntityRelationshipEnum::Collaborator->value,
        ]);
        $this->assertSame([1], array_column($service->getRecentlyCompletedTicketsByUser(7), 'id'));
    }

    public function test_the_history_of_many_todos_is_read_in_parts(): void
    {
        $todos = [];
        for ($id = 1; $id <= 1500; $id++) {
            $todos[] = $this->done($id, 4);
            $this->change($id, 'status', '0', '-1 day');
        }
        $service = $this->service($todos);

        $this->connection->enableQueryLog();

        $this->assertCount(1500, $service->getRecentlyCompletedTicketsByUser(7));
        $this->assertCount(3, $this->connection->getQueryLog(), 'which changed, then their history in two parts');
    }

    /** Thousands of to-dos done long ago are not read for the few done this week. */
    public function test_only_todos_that_changed_this_week_are_read(): void
    {
        $this->change(2, 'status', '0', '-1 day');
        $this->change(3, 'status', '0', '-20 days');
        $service = $this->service([$this->done(1, 4), $this->done(2, 4), $this->done(3, 4)]);

        $this->assertSame([2], array_column($service->getRecentlyCompletedTicketsByUser(7), 'id'));
        $this->assertSame(['2'], $this->askedIds);
    }

    public function test_without_changes_no_todos_are_read(): void
    {
        $this->assertSame([], $this->service([$this->done(1, 4)])->getRecentlyCompletedTicketsByUser(7));
        $this->assertSame([], $this->askedIds);
    }

    /**
     * The same count with one history lookup per to-do.
     *
     * @param  array<int, array<string, mixed>>  $todos
     * @return array<int, int>
     */
    private function doneOneTodoAtATime(array $todos): array
    {
        $labels = $this->labels();
        $done = [];
        foreach (array_filter($todos, $this->isDone(...)) as $todo) {
            $history = $this->connection->table('zp_tickethistory')
                ->where('dateModified', '>=', (new \DateTime)->modify('-1 week')->format('Y-m-d'))
                ->where('ticketId', $todo['id'])
                ->orderBy('dateModified', 'desc')
                ->get();
            foreach ($history as $activity) {
                if (
                    $activity->changeType == 'status'
                    && isset($labels[$todo['projectId']][$activity->changeValue])
                    && $labels[$todo['projectId']][$activity->changeValue]['statusType'] == 'DONE'
                ) {
                    $done[] = $todo['id'];
                    break;
                }
            }
        }

        return $done;
    }

    /** @return array<int, array<int, array{name: string, statusType: string}>> */
    private function labels(): array
    {
        return [
            4 => [3 => ['name' => 'New', 'statusType' => 'NEW'], 0 => ['name' => 'Done', 'statusType' => 'DONE']],
            5 => [0 => ['name' => 'New', 'statusType' => 'NEW'], 7 => ['name' => 'Done', 'statusType' => 'DONE']],
            6 => [5 => ['name' => 'Ready', 'statusType' => 'done']],
        ];
    }

    private function todo(int $id, int $projectId, mixed $milestoneId = null): array
    {
        // "New" in both projects.
        return ['id' => $id, 'projectId' => $projectId, 'milestoneid' => $milestoneId, 'status' => $projectId === 5 ? 0 : 3, 'type' => 'task'];
    }

    /** The same to-do with its project's done status. */
    private function done(int $id, int $projectId): array
    {
        return ['status' => $projectId === 5 ? 7 : 0] + $this->todo($id, $projectId);
    }

    private function isDone(array $todo): bool
    {
        return strtoupper($this->labels()[$todo['projectId']][$todo['status']]['statusType'] ?? '') === 'DONE';
    }

    private function change(int $ticketId, string $type, string $value, string $when): void
    {
        $this->connection->table('zp_tickethistory')->insert([
            'userId' => 7, 'ticketId' => $ticketId, 'changeType' => $type, 'changeValue' => $value,
            'dateModified' => (new \DateTime)->modify($when)->format('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Goals by milestone, each in project (goal id / 100) + 3.
     *
     * @param  array<int, array<int, int>>  $goalsByMilestone
     * @param  array<int, array<int, int>>  $asked  Filled with the milestones of each read.
     */
    private function goalsRepository(array $goalsByMilestone, array &$asked): GoalcanvasRepository
    {
        return $this->make(GoalcanvasRepository::class, [
            'getGoalsByMilestones' => function (array $milestoneIds) use ($goalsByMilestone, &$asked): array {
                $asked[] = $milestoneIds;
                $goalIds = array_unique(array_merge(...array_values(array_intersect_key($goalsByMilestone, array_flip($milestoneIds)))));

                return array_map(static fn (int $id): array => ['id' => $id, 'projectId' => intdiv($id, 100) + 3], array_values($goalIds));
            },
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $todos  The person's to-dos, as the search returns them.
     * @param  array<int, int>  $viewable  Projects where the person may view goals.
     */
    private function service(array $todos, ?GoalcanvasRepository $goals = null, array $viewable = [4, 5]): Tickets
    {
        foreach (array_chunk($todos, 200) as $part) {
            $this->connection->table('zp_tickets')->insertOrIgnore(array_map(fn (array $todo): array => ['id' => $todo['id'], 'editorId' => '7'], $part));
        }
        $history = (new \ReflectionClass(TicketHistory::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(TicketHistory::class, 'db'))->setValue($history, $this->connection);

        $goalService = new Goalcanvas($goals ?? $this->make(GoalcanvasRepository::class), $this->make(Projects::class), $this->allModulesOn());
        $goalService->setPermissionService($this->make(PermissionService::class, [
            'currentUserCan' => function (string $permission, ?int $projectId) use ($viewable): bool {
                $this->checkedProjects[] = $projectId;

                return $permission === 'goals.view' && in_array($projectId, $viewable, true);
            },
        ]));

        return new Tickets(
            language: $this->make(Language::class, ['__' => fn ($key) => $key]),
            ticketRepository: $this->make(TicketRepository::class, [
                'getAllBySearchCriteria' => function (array $searchCriteria) use ($todos): array {
                    $this->askedIds[] = $searchCriteria['ids'];
                    $this->assertSame('done', $searchCriteria['status']);

                    return array_values(array_filter($todos, fn (array $todo): bool => $this->isDone($todo) && in_array($todo['id'], explode(',', $searchCriteria['ids']))));
                },
                'countTicketGroups' => fn (): array => array_map(fn (array $todo): array => ['milestoneid' => (int) $todo['milestoneid'], 'count' => 1] + $todo, $todos),
                'getStateLabels' => fn ($projectId) => $this->labels()[$projectId] ?? [],
            ]),
            timesheetsRepo: $this->make(TimesheetRepository::class),
            settingsRepo: $this->make(Setting::class),
            projectService: $this->make(Projects::class, ['getProjectsAssignedToUser' => [['id' => 4], ['id' => 5]]]),
            timesheetService: $this->make(Timesheets::class),
            sprintService: $this->make(Sprints::class),
            ticketHistoryRepo: $history,
            goalcanvasService: $goalService,
            dateTimeHelper: $this->make(DateTimeHelper::class),
            commentService: $this->make(Comments::class),
            clientService: $this->make(Clients::class),
            projectModules: $this->allModulesOn(),
        );
    }
}

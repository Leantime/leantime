<?php

namespace Unit\app\Domain\Tickets\Services;

use Illuminate\Database\SQLiteConnection;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Language;
use Leantime\Core\Support\DateTimeHelper;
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
class WorkHeaderCountsTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private SQLiteConnection $connection;

    /** @var array<int, int> Projects where goal permissions were checked. */
    private array $checkedProjects = [];

    protected function setUp(): void
    {
        parent::setUp();

        session(['userdata' => ['id' => 7, 'role' => 'editor', 'clientId' => 0]]);
        $this->checkedProjects = [];
        $this->connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $this->connection->statement('CREATE TABLE zp_tickethistory (
            id INTEGER PRIMARY KEY, userId INTEGER, ticketId INTEGER, changeType TEXT, changeValue TEXT, dateModified TEXT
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
        $this->change(8, 'status', '0', '-1 day');              // a project without labels here
        $this->change(900, 'status', '0', '-1 day');            // another person's to-do

        $todos = [
            $this->todo(4, 4), $this->todo(1, 4), $this->todo(2, 4), $this->todo(3, 4), $this->todo(5, 5),
            $this->todo(6, 5), $this->todo(7, 4), $this->todo(8, 6), $this->todo(9, 4),
        ];

        $done = array_column($this->service($todos)->getRecentlyCompletedTicketsByUser(7), 'id');

        $this->assertSame($this->doneOneTodoAtATime($todos), $done);
        $this->assertSame([4, 4, 1, 5], $done);
    }

    public function test_the_history_of_many_todos_is_read_in_parts(): void
    {
        $todos = [];
        for ($id = 1; $id <= 1500; $id++) {
            $todos[] = $this->todo($id, 4);
        }
        $this->change(1, 'status', '0', '-1 day');
        $this->change(1500, 'status', '0', '-1 day');
        $service = $this->service($todos);

        $this->connection->enableQueryLog();
        $done = array_column($service->getRecentlyCompletedTicketsByUser(7), 'id');

        $this->assertSame([1, 1500], $done);
        $this->assertCount(2, $this->connection->getQueryLog());
    }

    public function test_no_done_todos_need_no_history(): void
    {
        $service = $this->service([]);

        $this->connection->enableQueryLog();
        $this->assertSame([], $service->getRecentlyCompletedTicketsByUser(7));
        $this->assertCount(0, $this->connection->getQueryLog());
    }

    /**
     * The count as it was made before: one history lookup per to-do.
     *
     * @param  array<int, array<string, mixed>>  $todos
     * @return array<int, int>
     */
    private function doneOneTodoAtATime(array $todos): array
    {
        $labels = $this->labels();
        $done = [];
        foreach ($todos as $todo) {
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
        ];
    }

    private function todo(int $id, int $projectId, mixed $milestoneId = null): array
    {
        return ['id' => $id, 'projectId' => $projectId, 'milestoneid' => $milestoneId, 'status' => 3];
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
                'getAllBySearchCriteria' => fn (): array => $todos,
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

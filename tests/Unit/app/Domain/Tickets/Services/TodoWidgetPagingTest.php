<?php

namespace Unit\app\Domain\Tickets\Services;

use Illuminate\Database\SQLiteConnection;
use Leantime\Core\Db\DatabaseHelper;
use Leantime\Core\Language as LanguageCore;
use Leantime\Core\Support\DateTimeHelper;
use Leantime\Core\UI\UiState;
use Leantime\Domain\Clients\Services\Clients as ClientService;
use Leantime\Domain\Comments\Services\Comments as CommentService;
use Leantime\Domain\Goalcanvas\Services\Goalcanvas;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Setting\Repositories\Setting as SettingRepository;
use Leantime\Domain\Sprints\Services\Sprints as SprintService;
use Leantime\Domain\Tickets\Repositories\TicketHistory;
use Leantime\Domain\Tickets\Repositories\Tickets as TicketRepository;
use Leantime\Domain\Tickets\Services\Tickets as TicketsService;
use Leantime\Domain\Timesheets\Repositories\Timesheets as TimesheetRepository;
use Leantime\Domain\Timesheets\Services\Timesheets as TimesheetService;
use Unit\TestCase;

/**
 * My To-Dos paging and its milestones, on a real in-memory SQLite ticket query.
 *
 * User 1 has five open to-dos in one project. Three are in milestone 10, which is 25% done
 * (to-do 16, assigned to user 2, is done). Subtask 17 of to-do 14 is due last of all.
 * Grouped by project, the saved order is 15, 14, then the milestone.
 */
final class TodoWidgetPagingTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private const PROJECT_ID = 1;

    private const MILESTONE_ID = 10;

    private TicketsService $ticketsService;

    private SQLiteConnection $connection;

    /** The user's saved My To-Dos order, as the Setting repository returns it. */
    private string|false $savedSorting = false;

    protected function setUp(): void
    {
        parent::setUp();

        session([
            'userdata' => ['id' => 1, 'clientId' => 0, 'role' => 'editor'],
            'currentProject' => self::PROJECT_ID,
        ]);
        session()->forget('userHomeProjectFilter');
        session()->forget('userHomeGroupBy');

        $connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $this->createSchema($connection);
        $this->seedTodos($connection);
        $this->connection = $connection;

        $language = $this->make(LanguageCore::class, ['__' => fn ($key) => $key]);
        $ticketRepository = (new \ReflectionClass(TicketRepository::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(TicketRepository::class, 'connection'))->setValue($ticketRepository, $connection);
        (new \ReflectionProperty(TicketRepository::class, 'dbHelper'))->setValue($ticketRepository, new DatabaseHelper($connection));
        (new \ReflectionProperty(TicketRepository::class, 'language'))->setValue($ticketRepository, $language);

        $project = ['id' => self::PROJECT_ID, 'name' => 'Project', 'type' => 'project'];

        $this->ticketsService = new TicketsService(
            language: $language,
            ticketRepository: $ticketRepository,
            timesheetsRepo: $this->make(TimesheetRepository::class),
            settingsRepo: $this->make(SettingRepository::class, ['getSetting' => fn (): string|false => $this->savedSorting]),
            projectService: $this->make(ProjectService::class, [
                'isUserAssignedToProject' => fn (): true => true,
                'getProjectsAssignedToUser' => fn (): array => [$project],
                'whereAllowed' => fn (array $projects): array => $projects,
            ]),
            timesheetService: $this->make(TimesheetService::class, ['isClocked' => false]),
            sprintService: $this->make(SprintService::class),
            ticketHistoryRepo: $this->make(TicketHistory::class),
            goalcanvasService: $this->make(Goalcanvas::class),
            dateTimeHelper: $this->make(DateTimeHelper::class),
            commentService: $this->make(CommentService::class),
            clientService: $this->make(ClientService::class),
            projectModules: $this->allModulesOn(),
        );
    }

    protected function tearDown(): void
    {
        session()->forget('currentProject');
        session()->forget('userdata');
        session()->forget('userHomeProjectFilter');
        session()->forget('userHomeGroupBy');

        parent::tearDown();
    }

    public function test_a_page_follows_the_saved_order_and_keeps_items_whole(): void
    {
        $this->savedSorting = json_encode([
            ['id' => 15, 'order' => 1], ['id' => 14, 'order' => 2], ['id' => self::MILESTONE_ID, 'order' => 3],
        ]);

        $first = $this->ticketsService->getToDoWidgetHierarchicalAssignments(['groupBy' => 'project', 'limit' => 1]);
        $this->assertSame([15], $this->rootIds($first['tickets']));
        $this->assertTrue($first['hasMoreTickets']);
        $this->assertSame(3, $first['tickets'][(string) self::PROJECT_ID]['total']);

        // To-do 14 comes with its subtask; the milestone (row 4) starts after the limit of 3.
        $second = $this->ticketsService->getToDoWidgetHierarchicalAssignments(['groupBy' => 'project', 'limit' => 3]);
        $this->assertSame([15, 14], $this->rootIds($second['tickets']));
        $this->assertSame([17], array_map(fn (array $c): int => (int) $c['id'], $second['tickets'][(string) self::PROJECT_ID]['tickets'][1]['children']));
        $this->assertTrue($second['hasMoreTickets']);

        // The milestone is shown whole, with all three of its to-dos, even past the limit.
        $third = $this->ticketsService->getToDoWidgetHierarchicalAssignments(['groupBy' => 'project', 'limit' => 4]);
        $this->assertSame([11, 12, 13, 14, 15], $this->taskIds($third['tickets']));
        $this->assertFalse($third['hasMoreTickets']);
        // Seven rows show for a limit of 4; load more continues from there, not from 4.
        $this->assertSame(7, $third['shownRows']);
    }

    public function test_a_closed_group_keeps_its_count_but_none_of_its_todos(): void
    {
        $states = $this->uiStates(['accordion_content-ticketBox1-'.self::PROJECT_ID.'-0' => 'closed']);

        $closed = $this->widgetPage(50);
        $group = $closed['tickets'][self::PROJECT_ID];
        $this->assertSame([], $group['tickets']);
        $this->assertTrue($group['more']);
        $this->assertSame(3, $group['total']);
        $this->assertSame(0, $group['shown']);

        // Opening the group brings its to-dos and remembers it as open.
        $opened = $this->widgetPage(50, ['group' => (string) self::PROJECT_ID, 'from' => 0]);
        $this->assertSame([11, 12, 13, 14, 15], $this->taskIds($opened['tickets']));
        $this->assertFalse($opened['tickets'][self::PROJECT_ID]['more']);
        $this->assertSame('open', $states->get('accordion_content-ticketBox1-'.self::PROJECT_ID.'-0'));
    }

    public function test_the_open_groups_share_the_first_page_and_all_keep_their_heading(): void
    {
        $this->addSecondProjectWithTwoTodos();
        $this->uiStates([]);

        // The first group's seven rows fill the page: the second shows its heading and loads later.
        $first = $this->widgetPage(7)['tickets'];
        $this->assertFalse($first[1]['more']);
        $this->assertSame([[], 2, 1, true], [$first[2]['tickets'], $first[2]['total'], $first[2]['position'], $first[2]['more']]);

        $first = $this->widgetPage(8)['tickets'];
        $this->assertSame([1, 1, true], [count($first[2]['tickets']), $first[2]['shown'], $first[2]['more']]);
    }

    public function test_the_next_page_of_a_group_holds_only_its_next_todos(): void
    {
        $this->addSecondProjectWithTwoTodos();
        $this->uiStates([]);
        $this->savedSorting = json_encode([
            ['id' => 15, 'order' => 1], ['id' => 14, 'order' => 2], ['id' => self::MILESTONE_ID, 'order' => 3],
        ]);

        // To-do 14 is never split from its subtask, so a page of one holds two rows.
        $next = $this->widgetPage(1, ['group' => '1', 'from' => 1])['tickets'];
        $this->assertSame([1], array_keys($next), 'Other groups are not sent again');
        $this->assertSame([14], $this->rootIds($next));
        $this->assertSame([3, true], [$next[1]['shown'], $next[1]['more']]);

        $last = $this->widgetPage(1, ['group' => '1', 'from' => 3])['tickets'];
        $this->assertSame([self::MILESTONE_ID], $this->rootIds($last));
        $this->assertSame([7, false], [$last[1]['shown'], $last[1]['more']]);

        // A page on its way when the group is closed doesn't open it again.
        $states = $this->uiStates(['accordion_content-ticketBox1-1-0' => 'closed']);
        $this->assertSame([14], $this->rootIds($this->widgetPage(1, ['group' => '1', 'from' => 1])['tickets']));
        $this->assertSame('closed', $states->get('accordion_content-ticketBox1-1-0'));

        // The second group keeps its own place in the list, also when it is the only one sent.
        $this->assertSame(1, $this->widgetPage(1, ['group' => '2', 'from' => 0])['tickets'][2]['position']);
    }

    public function test_a_refresh_keeps_the_rows_of_every_group(): void
    {
        $this->addSecondProjectWithTwoTodos();
        $this->uiStates([]);

        $groups = $this->widgetPage(1, ['rows' => ['1' => '7', '2' => '1']])['tickets'];
        $this->assertSame([7, false], [$groups[1]['shown'], $groups[1]['more']]);
        $this->assertSame([1, true], [$groups[2]['shown'], $groups[2]['more']]);

        // Rows that aren't a number, or no list at all, count as not sent.
        $firstPage = $this->widgetPage(1)['tickets'][1]['shown'];
        $this->assertSame($firstPage, $this->widgetPage(1, ['rows' => ['1' => 'x']])['tickets'][1]['shown']);
        $this->assertSame($firstPage, $this->widgetPage(1, ['rows' => 'x'])['tickets'][1]['shown']);
    }

    /**
     * What the widget asks for, grouped by project.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function widgetPage(int $limit, array $params = []): array
    {
        return $this->ticketsService->getToDoWidgetHierarchicalAssignments(['groupBy' => 'project', 'limit' => $limit, 'pagePerGroup' => true] + $params);
    }

    /** Project 2, with two open to-dos of user 1. */
    private function addSecondProjectWithTwoTodos(): void
    {
        $this->connection->table('zp_projects')->insert([
            'id' => 2, 'name' => 'Second project', 'details' => '', 'clientId' => 0, 'psettings' => 'restricted', 'state' => 0,
        ]);
        $this->connection->table('zp_relationuserproject')->insert(['userId' => 1, 'projectId' => 2]);
        $base = (array) $this->connection->table('zp_tickets')->where('id', 15)->first();
        foreach ([40, 41] as $id) {
            $this->connection->table('zp_tickets')->insert(['id' => $id, 'headline' => 'To-do '.$id, 'projectId' => 2, 'milestoneid' => 0, 'dependingTicketId' => 0] + $base);
        }
    }

    public function test_closed_groups_only_count_for_the_widget(): void
    {
        $this->uiStates(['accordion_content-ticketBox1-'.self::PROJECT_ID.'-0' => 'closed']);

        $result = $this->ticketsService->getToDoWidgetHierarchicalAssignments(['groupBy' => 'project', 'limit' => 50]);
        $this->assertSame([11, 12, 13, 14, 15], $this->taskIds($result['tickets']));
    }

    /** @param  array<string, string>  $saved */
    private function uiStates(array $saved): UiState
    {
        $connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $connection->getSchemaBuilder()->create('zp_settings', function ($table): void {
            $table->string('key', 175)->primary();
            $table->text('value')->nullable();
        });
        $states = new UiState($connection);
        foreach ($saved as $name => $value) {
            $states->set($name, $value);
        }
        app()->instance(UiState::class, $states);

        return $states;
    }

    public function test_a_milestone_in_another_project_still_holds_its_todo(): void
    {
        $this->connection->table('zp_projects')->insert([
            'id' => 2, 'name' => 'Other project', 'details' => '', 'clientId' => 0, 'psettings' => 'restricted', 'state' => 0,
        ]);
        $this->connection->table('zp_relationuserproject')->insert(['userId' => 1, 'projectId' => 2]);
        $base = (array) $this->connection->table('zp_tickets')->where('id', 15)->first();
        $this->connection->table('zp_tickets')->insert([
            ['id' => 30, 'headline' => 'Milestone in project 2', 'type' => 'milestone', 'projectId' => 2, 'editorId' => '2', 'milestoneid' => 0] + $base,
            // Done, in the milestone's own project: the progress counts it.
            ['id' => 31, 'headline' => 'Done in project 2', 'type' => 'task', 'projectId' => 2, 'status' => 0, 'editorId' => '2', 'milestoneid' => 30] + $base,
            // The user's open to-do in project 1, linked to the project 2 milestone.
            ['id' => 32, 'headline' => 'Linked from project 1', 'type' => 'task', 'projectId' => 1, 'editorId' => '1', 'milestoneid' => 30] + $base,
        ]);

        $result = $this->ticketsService->getToDoWidgetHierarchicalAssignments(['groupBy' => 'project']);

        $milestone = array_values(array_filter($this->rowsOfType($result['tickets'], 'milestone'), fn (array $m): bool => (int) $m['id'] === 30));
        $this->assertCount(1, $milestone);
        $this->assertSame([32], array_map(fn (array $c): int => (int) $c['id'], $milestone[0]['children']));
        // Only project 2's to-do counts, as in getMilestoneProgress(): 31 is done.
        $this->assertSame(100.0, (float) $milestone[0]['percentDone']);
    }

    public function test_the_row_order_lists_open_todos_then_their_milestones(): void
    {
        // Due date order, no date last; then milestone 10. The project filter doesn't narrow it.
        session(['userHomeProjectFilter' => '99']);

        $rows = $this->ticketsService->getToDoWidgetRowOrder('time');

        $this->assertSame([11, 12, 13, 14, 17, 15, self::MILESTONE_ID], array_column($rows, 'id'));
        $this->assertSame(0, (int) $rows[0]['sortindex']);
    }

    public function test_without_a_limit_every_open_todo_is_returned(): void
    {
        $result = $this->ticketsService->getToDoWidgetHierarchicalAssignments([]);

        $this->assertSame([11, 12, 13, 14, 15], $this->taskIds($result['tickets']));
        $this->assertFalse($result['hasMoreTickets']);
    }

    public function test_an_invalid_limit_returns_every_open_todo(): void
    {
        $result = $this->ticketsService->getToDoWidgetHierarchicalAssignments(['limit' => 'abc']);

        $this->assertCount(5, $this->taskIds($result['tickets']));
    }

    public function test_milestones_load_with_their_progress_in_two_queries(): void
    {
        $this->connection->enableQueryLog();

        $result = $this->ticketsService->getToDoWidgetHierarchicalAssignments([]);

        $milestones = $this->rowsOfType($result['tickets'], 'milestone');
        $this->assertCount(1, $milestones);
        $this->assertSame(self::MILESTONE_ID, (int) $milestones[0]['id']);
        $this->assertSame(25.0, (float) $milestones[0]['percentDone']);
        $this->assertArrayHasKey('isOverdue', $milestones[0]);
        $this->assertArrayNotHasKey('milestones', $result);

        // One query loads the milestones by id and one their to-dos, however many milestones show.
        $queries = array_column($this->connection->getQueryLog(), 'query');
        $this->assertCount(1, array_filter($queries, fn ($sql): bool => str_contains($sql, '"zp_tickets"."id" in (')));
        $this->assertCount(1, array_filter($queries, fn ($sql): bool => str_contains($sql, '"zp_tickets"."milestoneid" in (')));
    }

    public function test_a_closed_project_filtered_to_keeps_its_milestone(): void
    {
        $this->connection->table('zp_projects')->where('id', self::PROJECT_ID)->update(['state' => -1]);

        $result = $this->ticketsService->getToDoWidgetHierarchicalAssignments(['projectFilter' => (string) self::PROJECT_ID]);

        $this->assertCount(5, $this->taskIds($result['tickets']));
        $milestones = $this->rowsOfType($result['tickets'], 'milestone');
        $this->assertCount(1, $milestones);
        $this->assertSame(25.0, (float) $milestones[0]['percentDone']);
    }

    /**
     * Ids of the top-level items of every group, in display order.
     *
     * @return list<int>
     */
    private function rootIds(array $groups): array
    {
        $ids = [];
        foreach ($groups as $group) {
            foreach ($group['tickets'] ?? [] as $item) {
                $ids[] = (int) $item['id'];
            }
        }

        return $ids;
    }

    /**
     * Task ids in the grouped, nested widget result, in order.
     *
     * @return list<int>
     */
    private function taskIds(array $groups): array
    {
        return array_map(fn (array $row): int => (int) $row['id'], $this->rowsOfType($groups, 'task'));
    }

    /**
     * Rows of one type in the grouped, nested widget result.
     *
     * @return list<array<string, mixed>>
     */
    private function rowsOfType(array $groups, string $type): array
    {
        $rows = [];
        $walk = function (array $items) use (&$walk, &$rows, $type): void {
            foreach ($items as $item) {
                if (($item['type'] ?? '') === $type) {
                    $rows[] = $item;
                }
                $walk($item['children'] ?? []);
            }
        };
        foreach ($groups as $group) {
            $walk($group['tickets'] ?? []);
        }
        usort($rows, fn (array $a, array $b): int => (int) $a['id'] <=> (int) $b['id']);

        return $rows;
    }

    /**
     * Create the tables read by the ticket repository search.
     */
    private function createSchema(SQLiteConnection $connection): void
    {
        $connection->statement('CREATE TABLE zp_tickets (
            id INTEGER PRIMARY KEY, headline TEXT, type TEXT, description TEXT, projectId INTEGER,
            status INTEGER, date TEXT, dateToFinish TEXT, sprint INTEGER, storypoints INTEGER,
            priority TEXT, hourRemaining INTEGER, planHours INTEGER, tags TEXT, editorId TEXT,
            editFrom TEXT, editTo TEXT, dependingTicketId INTEGER, milestoneid INTEGER,
            sortindex INTEGER, modified TEXT, userId INTEGER, acceptanceCriteria TEXT,
            outcomeImpact TEXT, url TEXT
        )');
        $connection->statement('CREATE TABLE zp_projects (
            id INTEGER PRIMARY KEY, name TEXT, details TEXT, clientId INTEGER, psettings TEXT, state INTEGER
        )');
        $connection->statement('CREATE TABLE zp_clients (id INTEGER PRIMARY KEY, name TEXT)');
        $connection->statement('CREATE TABLE zp_user (
            id INTEGER PRIMARY KEY, firstname TEXT, lastname TEXT, profileId TEXT, role INTEGER, clientId INTEGER
        )');
        $connection->statement('CREATE TABLE zp_sprints (id INTEGER PRIMARY KEY, name TEXT)');
        $connection->statement('CREATE TABLE zp_timesheets (id INTEGER PRIMARY KEY, ticketId INTEGER, hours REAL)');
        $connection->statement('CREATE TABLE zp_relationuserproject (id INTEGER PRIMARY KEY, userId INTEGER, projectId INTEGER)');
        $connection->statement('CREATE TABLE zp_entity_relationship (
            id INTEGER PRIMARY KEY, entityA INTEGER, entityAType TEXT, entityB INTEGER,
            entityBType TEXT, relationship TEXT
        )');
        $connection->statement('CREATE TABLE zp_settings (key TEXT PRIMARY KEY, value TEXT)');
        $connection->statement('CREATE TABLE zp_comment (id INTEGER PRIMARY KEY, moduleId INTEGER, module TEXT)');
        $connection->statement('CREATE TABLE zp_file (id INTEGER PRIMARY KEY, moduleId INTEGER, module TEXT)');
    }

    /**
     * Seed the project, the milestone and the to-dos described on the class.
     */
    private function seedTodos(SQLiteConnection $connection): void
    {
        $connection->table('zp_user')->insert([
            ['id' => 1, 'firstname' => 'Test', 'lastname' => 'User', 'profileId' => '', 'role' => 20, 'clientId' => 0],
            ['id' => 2, 'firstname' => 'Other', 'lastname' => 'User', 'profileId' => '', 'role' => 20, 'clientId' => 0],
        ]);
        $connection->table('zp_projects')->insert([
            'id' => self::PROJECT_ID, 'name' => 'Project', 'details' => '', 'clientId' => 0, 'psettings' => 'restricted', 'state' => 0,
        ]);
        $connection->table('zp_relationuserproject')->insert(['userId' => 1, 'projectId' => self::PROJECT_ID]);

        $ticket = [
            'description' => '', 'projectId' => self::PROJECT_ID, 'date' => '2026-12-01 00:00:00',
            'storypoints' => 3, 'priority' => '3', 'hourRemaining' => 0, 'planHours' => 0, 'tags' => '',
            'editFrom' => null, 'editTo' => null, 'dependingTicketId' => 0, 'sortindex' => 0, 'sprint' => 0,
            'modified' => '2026-12-01 00:00:00', 'userId' => 1, 'acceptanceCriteria' => '',
            'outcomeImpact' => '', 'url' => '',
        ];

        $connection->table('zp_tickets')->insert([
            ['id' => self::MILESTONE_ID, 'headline' => 'Milestone', 'type' => 'milestone', 'status' => 3, 'editorId' => '2', 'milestoneid' => 0, 'dateToFinish' => null] + $ticket,
            ['id' => 11, 'headline' => 'A', 'type' => 'task', 'status' => 3, 'editorId' => '1', 'milestoneid' => self::MILESTONE_ID, 'dateToFinish' => '2026-12-01 00:00:00'] + $ticket,
            ['id' => 12, 'headline' => 'B', 'type' => 'task', 'status' => 3, 'editorId' => '1', 'milestoneid' => self::MILESTONE_ID, 'dateToFinish' => '2026-12-02 00:00:00'] + $ticket,
            ['id' => 13, 'headline' => 'C', 'type' => 'task', 'status' => 3, 'editorId' => '1', 'milestoneid' => self::MILESTONE_ID, 'dateToFinish' => '2026-12-03 00:00:00'] + $ticket,
            ['id' => 14, 'headline' => 'D', 'type' => 'task', 'status' => 3, 'editorId' => '1', 'milestoneid' => 0, 'dateToFinish' => '2026-12-04 00:00:00'] + $ticket,
            ['id' => 15, 'headline' => 'E', 'type' => 'task', 'status' => 3, 'editorId' => '1', 'milestoneid' => 0, 'dateToFinish' => null] + $ticket,
            ['id' => 16, 'headline' => 'Done elsewhere', 'type' => 'task', 'status' => 0, 'editorId' => '2', 'milestoneid' => self::MILESTONE_ID, 'dateToFinish' => null] + $ticket,
            ['id' => 17, 'headline' => 'Subtask of D', 'type' => 'subtask', 'status' => 3, 'editorId' => '1', 'milestoneid' => 0, 'dateToFinish' => '2027-06-01 00:00:00', 'dependingTicketId' => 14] + $ticket,
        ]);
    }
}

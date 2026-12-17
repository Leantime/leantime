<?php

namespace Unit\app\Domain\Tickets\Services;

use Illuminate\Database\SQLiteConnection;
use Leantime\Core\Db\DatabaseHelper;
use Leantime\Core\Language as LanguageCore;
use Leantime\Core\Support\DateTimeHelper;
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
 * User 1 has five open to-dos in one project. Three are in milestone 10, one of them done
 * elsewhere (to-do 16, assigned to user 2) so the milestone is 25% done.
 */
class TodoWidgetPagingTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private const PROJECT_ID = 1;

    private const MILESTONE_ID = 10;

    private TicketsService $ticketsService;

    private SQLiteConnection $connection;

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
            settingsRepo: $this->make(SettingRepository::class, ['getSetting' => false]),
            projectService: $this->make(ProjectService::class, [
                'isUserAssignedToProject' => fn () => true,
                'getProjectsAssignedToUser' => fn () => [$project],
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

    public function test_a_limit_returns_one_page_and_says_more_remain(): void
    {
        $result = $this->ticketsService->getToDoWidgetHierarchicalAssignments(['limit' => 2]);

        $this->assertCount(2, $this->taskIds($result['tickets']));
        $this->assertTrue($result['hasMoreTickets']);
    }

    public function test_the_last_page_says_nothing_remains(): void
    {
        $result = $this->ticketsService->getToDoWidgetHierarchicalAssignments(['limit' => 5]);

        $this->assertCount(5, $this->taskIds($result['tickets']));
        $this->assertFalse($result['hasMoreTickets']);
    }

    public function test_without_a_limit_every_open_todo_is_returned(): void
    {
        $result = $this->ticketsService->getToDoWidgetHierarchicalAssignments([]);

        $this->assertSame([11, 12, 13, 14, 15], $this->taskIds($result['tickets']));
        $this->assertFalse($result['hasMoreTickets']);
    }

    public function test_an_invalid_limit_returns_every_open_todo(): void
    {
        $result = $this->ticketsService->getToDoWidgetHierarchicalAssignments(['limit' => 'abc', 'offset' => '-3']);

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
        $this->assertCount(1, array_filter($queries, fn ($sql) => str_contains($sql, '"zp_tickets"."id" in (')));
        $this->assertCount(1, array_filter($queries, fn ($sql) => str_contains($sql, '"zp_tickets"."milestoneid" in (')));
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
     * Task ids in the grouped, nested widget result, in order.
     *
     * @return list<int>
     */
    private function taskIds(array $groups): array
    {
        return array_map(fn ($row) => (int) $row['id'], $this->rowsOfType($groups, 'task'));
    }

    /**
     * Rows of one type in the grouped, nested widget result.
     *
     * @return list<array<string, mixed>>
     */
    private function rowsOfType(array $groups, string $type): array
    {
        $rows = [];
        $walk = function (array $items) use (&$walk, &$rows, $type) {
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
        usort($rows, fn ($a, $b) => (int) $a['id'] <=> (int) $b['id']);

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
        ]);
    }
}

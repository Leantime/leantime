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
 * Regression coverage for #4168 using a real in-memory SQLite ticket query.
 */
final class MilestoneProgressTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private const PROJECT_ID = 1;

    private const MILESTONE_ID = 10;

    private const SPRINT_A = 21;

    private const SPRINT_B = 22;

    private TicketsService $ticketsService;

    private SQLiteConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();

        session([
            'userdata' => ['id' => 1, 'clientId' => 0, 'role' => 'editor'],
            'currentProject' => self::PROJECT_ID,
        ]);

        $connection = $this->connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $this->createSchema($connection);
        $this->seedMilestoneWithOneEquallyWeightedTaskPerSprint($connection);

        $language = $this->make(LanguageCore::class, ['__' => fn ($key) => $key]);
        $ticketRepository = (new \ReflectionClass(TicketRepository::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(TicketRepository::class, 'connection'))->setValue($ticketRepository, $connection);
        (new \ReflectionProperty(TicketRepository::class, 'dbHelper'))->setValue($ticketRepository, new DatabaseHelper($connection));
        (new \ReflectionProperty(TicketRepository::class, 'language'))->setValue($ticketRepository, $language);

        $this->ticketsService = new TicketsService(
            language: $language,
            ticketRepository: $ticketRepository,
            timesheetsRepo: $this->make(TimesheetRepository::class),
            settingsRepo: $this->make(SettingRepository::class),
            projectService: $this->make(ProjectService::class, ['isUserAssignedToProject' => fn (): bool => true]),
            timesheetService: $this->make(TimesheetService::class),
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
        session()->forget('currentSprint');
        session()->forget('currentProject');
        session()->forget('userdata');

        parent::tearDown();
    }

    /**
     * Milestone progress is independent of the sprint selected on the to-do board.
     *
     * @dataProvider selectedSprints
     */
    public function test_milestone_progress_counts_all_sprints_and_keeps_the_board_sprint_in_session(int $selectedSprint): void
    {
        session(['currentSprint' => $selectedSprint]);

        $this->assertSame(50.0, $this->ticketsService->getMilestoneProgress(self::MILESTONE_ID));
        $this->assertSame($selectedSprint, session('currentSprint'));
    }

    /** Archived to-dos count as done: archiving finished work must not lower a milestone's progress. */
    public function test_an_archived_to_do_counts_as_done(): void
    {
        $this->connection->table('zp_tickets')->where('id', 11)->update(['status' => -1]);

        $this->assertSame(50.0, $this->ticketsService->getMilestoneProgress(self::MILESTONE_ID));
    }

    public function test_to_dos_in_a_not_counted_status_are_left_out(): void
    {
        $todo = fn (int $status): array => ['storypoints' => 3, 'priority' => 3, 'status' => $status];
        $labels = [3 => ['statusType' => 'NEW'], 0 => ['statusType' => 'DONE'], 7 => ['statusType' => 'NONE'], -1 => ['statusType' => 'DONE']];
        $archivedNotCounted = [-1 => ['statusType' => 'NONE']] + $labels;

        $this->assertSame(50.0, TicketsService::progressOf([$todo(0), $todo(3), $todo(7)], $labels));
        $this->assertSame(50.0, TicketsService::progressOf([$todo(-1), $todo(3)], $labels));
        $this->assertSame(0.0, TicketsService::progressOf([$todo(-1), $todo(3)], $archivedNotCounted));
        $this->assertSame(0.0, TicketsService::progressOf([$todo(-1), $todo(7)], $archivedNotCounted), 'nothing counted');
        $this->assertSame(0.0, TicketsService::progressOf([], $labels), 'no to-dos');

        foreach (['NEW', 'INPROGRESS'] as $openType) {
            $this->assertSame(100.0, TicketsService::progressOf([$todo(-1)], [-1 => ['statusType' => $openType]] + $labels), 'archived is done');
        }
    }

    /**
     * The done to-do is in sprint A and the open to-do is in sprint B.
     *
     * @return array<string, array{int}>
     */
    public static function selectedSprints(): array
    {
        return [
            'sprint A selected' => [self::SPRINT_A],
            'sprint B selected' => [self::SPRINT_B],
        ];
    }

    /**
     * The timeline and the report show many milestones. Each gets the progress it has on its own
     * (archived to-dos and milestones without to-dos too), and their to-dos are read together.
     */
    public function test_a_list_of_milestones_gets_the_same_progress_with_one_search(): void
    {
        $row = (array) $this->connection->table('zp_tickets')->where('id', self::MILESTONE_ID)->first();
        foreach ([[20, 'milestone', 3, 0], [30, 'milestone', 3, 0], [21, 'task', 0, 20], [22, 'task', 0, 20], [23, 'task', 3, 20], [24, 'task', -1, 20]] as [$id, $type, $status, $milestone]) {
            $this->connection->table('zp_tickets')->insert(['id' => $id, 'type' => $type, 'status' => $status, 'milestoneid' => $milestone] + $row);
        }
        $alone = array_map(fn (int $id): float => $this->ticketsService->getMilestoneProgress($id), [10, 20, 30]);

        $this->connection->enableQueryLog();
        $listed = $this->ticketsService->getBulkMilestoneProgress(array_map(
            fn (int $id): \stdClass => (object) ['id' => $id, 'type' => 'milestone', 'projectId' => self::PROJECT_ID],
            [10, 20, 30],
        ));
        $searches = array_filter($this->connection->getQueryLog(), fn (array $query): bool => str_contains($query['query'], 'milestoneColor'));

        $this->assertSame($alone, array_map(fn (object $milestone) => $milestone->percentDone, $listed));
        $this->assertSame([50.0, 0.0], [$alone[0], $alone[2]]);
        $this->assertCount(1, $searches);
    }

    /**
     * Create the tables read by the ticket repository search and ticket lookup.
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
     * Seed one milestone with two equally weighted to-dos: done in sprint A and open in sprint B.
     */
    private function seedMilestoneWithOneEquallyWeightedTaskPerSprint(SQLiteConnection $connection): void
    {
        $connection->table('zp_user')->insert([
            'id' => 1, 'firstname' => 'Test', 'lastname' => 'User', 'profileId' => '', 'role' => 20, 'clientId' => 0,
        ]);
        $connection->table('zp_projects')->insert([
            'id' => self::PROJECT_ID, 'name' => 'Milestone project', 'details' => '', 'clientId' => 0, 'psettings' => 'restricted', 'state' => 0,
        ]);
        $connection->table('zp_relationuserproject')->insert(['userId' => 1, 'projectId' => self::PROJECT_ID]);
        $connection->table('zp_sprints')->insert([
            ['id' => self::SPRINT_A, 'name' => 'Sprint A'],
            ['id' => self::SPRINT_B, 'name' => 'Sprint B'],
        ]);

        $ticket = [
            'description' => '', 'projectId' => self::PROJECT_ID, 'date' => '2026-12-01 00:00:00',
            'dateToFinish' => null, 'storypoints' => 3, 'priority' => '3', 'hourRemaining' => 0,
            'planHours' => 0, 'tags' => '', 'editorId' => '1', 'editFrom' => null, 'editTo' => null,
            'dependingTicketId' => 0, 'sortindex' => 0, 'modified' => '2026-12-01 00:00:00',
            'userId' => 1, 'acceptanceCriteria' => '', 'outcomeImpact' => '', 'url' => '',
        ];

        $connection->table('zp_tickets')->insert([
            ['id' => self::MILESTONE_ID, 'headline' => 'Milestone', 'type' => 'milestone', 'status' => 3, 'sprint' => 0, 'milestoneid' => 0] + $ticket,
            ['id' => 11, 'headline' => 'Done in sprint A', 'type' => 'task', 'status' => 0, 'sprint' => self::SPRINT_A, 'milestoneid' => self::MILESTONE_ID] + $ticket,
            ['id' => 12, 'headline' => 'Open in sprint B', 'type' => 'task', 'status' => 3, 'sprint' => self::SPRINT_B, 'milestoneid' => self::MILESTONE_ID] + $ticket,
        ]);
    }
}

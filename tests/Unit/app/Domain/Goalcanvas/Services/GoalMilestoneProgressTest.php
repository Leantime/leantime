<?php

namespace Unit\app\Domain\Goalcanvas\Services;

use Illuminate\Database\SQLiteConnection;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Db\DatabaseHelper;
use Leantime\Core\Db\Db as DbCore;
use Leantime\Core\Language as LanguageCore;
use Leantime\Core\Support\EntityRelationshipEnum;
use Leantime\Domain\Goalcanvas\Repositories\Goalcanvas as GoalcanvasRepository;
use Leantime\Domain\Goalcanvas\Services\Goalcanvas as GoalcanvasService;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Setting\Repositories\Setting as SettingRepository;
use Leantime\Domain\Tickets\Repositories\Tickets as TicketRepository;
use Unit\TestCase;

/**
 * Regression coverage for #3678 using real in-memory SQLite goal, milestone,
 * and ticket rows. Completing or reopening a To-Do must be reflected the next
 * time the linked percent goal is read.
 */
class GoalMilestoneProgressTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private const PROJECT_ID = 1;

    private const BOARD_ID = 1;

    private const GOAL_ID = 7;

    private const MILESTONE_ID = 10;

    private SQLiteConnection $connection;

    private GoalcanvasService $goalService;

    protected function setUp(): void
    {
        parent::setUp();

        session([
            'userdata' => ['id' => 1, 'clientId' => 0, 'role' => 'editor'],
            'currentProject' => self::PROJECT_ID,
        ]);

        $this->connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $this->createSchema();
        $this->seedGoalLinkedToMilestoneWithTwoOpenTasks();

        $language = $this->make(LanguageCore::class, ['__' => fn ($key) => $key]);
        $db = (new \ReflectionClass(DbCore::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(DbCore::class, 'connection'))->setValue($db, $this->connection);
        $dbHelper = new DatabaseHelper($this->connection);
        $ticketRepository = new TicketRepository($db, $language, $dbHelper, $this->make(SettingRepository::class));
        $goalRepository = new GoalcanvasRepository($db, $language, $ticketRepository, $dbHelper);

        $projectService = $this->make(ProjectService::class, [
            'getProjectsUserHasAccessTo' => fn () => [['id' => self::PROJECT_ID]],
        ]);
        $permissions = $this->make(PermissionService::class, [
            'authorize' => fn () => null,
            'currentUserCan' => fn () => true,
        ]);

        $this->goalService = new GoalcanvasService($goalRepository, $projectService, $this->allModulesOn());
        $this->goalService->setPermissionService($permissions);
    }

    protected function tearDown(): void
    {
        session()->forget('currentProject');
        session()->forget('userdata');

        parent::tearDown();
    }

    public function test_completing_and_reopening_tasks_updates_the_linked_percent_goal(): void
    {
        $this->assertLinkedGoalValues(0.0, 0.0);

        $this->connection->table('zp_tickets')->where('id', 11)->update(['status' => 0]);
        $this->assertLinkedGoalValues(50.0, 50.0);

        $this->connection->table('zp_tickets')->where('id', 12)->update(['status' => 0]);
        $this->assertLinkedGoalValues(100.0, 100.0);

        $this->connection->table('zp_tickets')->where('id', 12)->update(['status' => 3]);
        $this->assertLinkedGoalValues(50.0, 50.0);
    }

    public function test_milestone_progress_matches_priority_weighting_and_ignores_deleted_tasks(): void
    {
        // Equal effort, but the completed To-Do is priority 1 (weight 2) and the open
        // To-Do priority 5 (weight 1): the milestone is 2/3 done, not 1/2.
        $this->connection->table('zp_tickets')->where('id', 11)->update(['status' => 0, 'priority' => '1']);
        $this->connection->table('zp_tickets')->where('id', 12)->update(['status' => 3, 'priority' => '5']);
        $this->assertLinkedGoalValues(66.67, 67.0);

        // A soft-deleted To-Do leaves the denominator too, matching Tickets::getMilestoneProgress().
        $this->connection->table('zp_tickets')->where('id', 12)->update(['status' => -1]);
        $this->assertLinkedGoalValues(100.0, 100.0);
    }

    public function test_legacy_column_link_is_hydrated_only_when_it_is_in_the_goals_project(): void
    {
        $this->insertGoal(21, ['milestoneId' => (string) self::MILESTONE_ID]);
        $this->insertGoal(22, ['milestoneId' => '30', 'currentValue' => 5.0]);
        $this->connection->table('zp_tickets')->insert([
            'id' => 30, 'headline' => 'Other project milestone', 'type' => 'milestone', 'status' => 3,
            'projectId' => 2, 'priority' => null, 'storypoints' => 0, 'milestoneid' => 0, 'tags' => '#123456',
            'editFrom' => null, 'editTo' => null,
        ]);
        $this->connection->table('zp_tickets')->where('id', 11)->update(['status' => 0]);

        $valid = $this->goalService->getGoalMilestones(21);
        $this->assertCount(1, $valid['milestones']);
        $this->assertSame(self::MILESTONE_ID, $valid['milestones'][0]['id']);
        $this->assertEqualsWithDelta(50.0, $valid['milestones'][0]['percentDone'], 0.01);
        $this->assertSame(1, $this->goalService->getGoalRollup(21)['total']);
        $goal = $this->goalService->getGoalItem(21);
        $this->assertEqualsWithDelta(50.0, (float) $goal['currentValue'], 0.01);

        $crossProject = $this->goalService->getGoalMilestones(22);
        $this->assertSame([], $crossProject['milestones']);
        $this->assertSame(0, $this->goalService->getGoalRollup(22)['total']);
        $goal = $this->goalService->getGoalItem(22);
        $this->assertSame(5.0, (float) $goal['currentValue']);
        $this->assertArrayNotHasKey('currentValueSource', $goal);
    }

    public function test_link_and_report_parents_use_derived_child_and_grandchild_values(): void
    {
        $this->insertGoal(20, ['setting' => 'linkAndReport']);
        $this->insertGoal(21, ['setting' => 'linkAndReport', 'kpi' => 20]);
        // Direct child 22 deliberately uses the transitional legacy column rather than
        // a tracked_by edge; hierarchy reads must derive those links too.
        $this->insertGoal(22, ['kpi' => 20, 'milestoneId' => (string) self::MILESTONE_ID]);
        $this->connection->table('zp_canvas_items')->where('id', self::GOAL_ID)->update(['kpi' => 21]);

        $this->connection->table('zp_tickets')->whereIn('id', [11, 12])->update(['status' => 0]);

        // Goal 7 is the milestone-driven grandchild through goal 21; goal 22 is a
        // milestone-driven direct child. Each contributes 100 to the parent rollup.
        $this->assertEqualsWithDelta(200.0, (float) $this->goalService->getChildGoalsForReporting(20), 0.01);
        $children = $this->goalService->getChildrenbyKPI(20);
        $this->assertEqualsWithDelta(100.0, (float) $children[self::GOAL_ID]['currentValue'], 0.01);
        $this->assertEqualsWithDelta(100.0, (float) $children[22]['currentValue'], 0.01);

        $boardGoals = array_column($this->goalService->getCanvasItemsById(self::BOARD_ID), null, 'id');
        $this->assertEqualsWithDelta(200.0, (float) $boardGoals[20]['currentValue'], 0.01, 'the board parent rollup');
        $this->assertSame(100, $boardGoals[20]['goalProgress']);
    }

    private function assertLinkedGoalValues(float $currentValue, float $progress): void
    {
        $goals = $this->goalService->getCanvasItemsById(self::BOARD_ID);

        $this->assertCount(1, $goals);
        $this->assertEqualsWithDelta($currentValue, (float) $goals[0]['currentValue'], 0.01);
        $this->assertEqualsWithDelta($progress, (float) $goals[0]['goalProgress'], 0.01);
        $this->assertSame('milestones', $goals[0]['currentValueSource']);

        $goal = $this->goalService->getGoalItem(self::GOAL_ID);
        $this->assertIsArray($goal);
        $this->assertEqualsWithDelta($currentValue, (float) $goal['currentValue'], 0.01, 'the goal dialog readout');
        $this->assertSame('milestones', $goal['currentValueSource']);
    }

    private function insertGoal(int $id, array $overrides = []): void
    {
        $this->connection->table('zp_canvas_items')->insert(array_merge([
            'id' => $id,
            'description' => 'Goal '.$id,
            'assumptions' => '',
            'data' => '',
            'conclusion' => '',
            'box' => 'goal',
            'author' => 1,
            'created' => '2026-12-01 00:00:00',
            'modified' => '2026-12-01 00:00:00',
            'canvasId' => self::BOARD_ID,
            'sortindex' => 0,
            'status' => 'status_ontrack',
            'relates' => '',
            'milestoneId' => '',
            'parent' => 0,
            'title' => 'Goal '.$id,
            'tags' => '',
            'kpi' => 0,
            'setting' => 'linkonly',
            'metricType' => 'percent',
            'startValue' => 0.0,
            'currentValue' => 0.0,
            'endValue' => 100.0,
        ], $overrides));
    }

    private function createSchema(): void
    {
        $this->connection->statement('CREATE TABLE zp_user (
            id INTEGER PRIMARY KEY, firstname TEXT, lastname TEXT, profileId TEXT
        )');
        $this->connection->statement('CREATE TABLE zp_projects (
            id INTEGER PRIMARY KEY, name TEXT, parent INTEGER
        )');
        $this->connection->statement('CREATE TABLE zp_canvas (
            id INTEGER PRIMARY KEY, title TEXT, author INTEGER, created TEXT, description TEXT,
            projectId INTEGER, type TEXT
        )');
        $this->connection->statement('CREATE TABLE zp_canvas_items (
            id INTEGER PRIMARY KEY, description TEXT, assumptions TEXT, data TEXT, conclusion TEXT,
            box TEXT, author INTEGER, created TEXT, modified TEXT, canvasId INTEGER, sortindex INTEGER,
            status TEXT, relates TEXT, milestoneId TEXT, parent INTEGER, title TEXT, tags TEXT,
            kpi INTEGER, data1 TEXT, data2 TEXT, data3 TEXT, data4 TEXT, data5 TEXT,
            startDate TEXT, endDate TEXT, setting TEXT, metricType TEXT, startValue REAL,
            currentValue REAL, endValue REAL, impact TEXT, effort TEXT, probability TEXT,
            action TEXT, assignedTo INTEGER, why_this_matters TEXT, starting_picture TEXT
        )');
        $this->connection->statement('CREATE TABLE zp_comment (
            id INTEGER PRIMARY KEY, moduleId INTEGER, module TEXT
        )');
        $this->connection->statement('CREATE TABLE zp_tickets (
            id INTEGER PRIMARY KEY, headline TEXT, type TEXT, status INTEGER, projectId INTEGER,
            priority TEXT, storypoints REAL, milestoneid INTEGER, tags TEXT, editFrom TEXT, editTo TEXT
        )');
        $this->connection->statement('CREATE TABLE zp_entity_relationship (
            id INTEGER PRIMARY KEY, entityA INTEGER, entityAType TEXT, entityB INTEGER,
            entityBType TEXT, relationship TEXT
        )');
        $this->connection->statement('CREATE TABLE zp_settings (key TEXT PRIMARY KEY, value TEXT)');
    }

    private function seedGoalLinkedToMilestoneWithTwoOpenTasks(): void
    {
        $this->connection->table('zp_user')->insert([
            'id' => 1, 'firstname' => 'Test', 'lastname' => 'User', 'profileId' => '',
        ]);
        $this->connection->table('zp_projects')->insert([
            'id' => self::PROJECT_ID, 'name' => 'Project', 'parent' => 0,
        ]);
        $this->connection->table('zp_canvas')->insert([
            'id' => self::BOARD_ID, 'title' => 'Goals', 'author' => 1, 'created' => '2026-12-01 00:00:00',
            'description' => '', 'projectId' => self::PROJECT_ID, 'type' => 'goalcanvas',
        ]);
        $this->connection->table('zp_canvas_items')->insert([
            'id' => self::GOAL_ID, 'description' => 'Linked goal', 'assumptions' => '', 'data' => '',
            'conclusion' => '', 'box' => 'goal', 'author' => 1, 'created' => '2026-12-01 00:00:00',
            'modified' => '2026-12-01 00:00:00', 'canvasId' => self::BOARD_ID, 'sortindex' => 0,
            'status' => 'status_ontrack', 'relates' => '', 'milestoneId' => '', 'parent' => 0,
            'title' => 'Goal', 'tags' => '', 'kpi' => 0, 'setting' => 'linkonly', 'metricType' => 'percent',
            'startValue' => 0.0, 'currentValue' => 0.0, 'endValue' => 100.0,
        ]);
        $this->connection->table('zp_tickets')->insert([
            [
                'id' => self::MILESTONE_ID, 'headline' => 'Milestone', 'type' => 'milestone', 'status' => 3,
                'projectId' => self::PROJECT_ID, 'storypoints' => 0, 'milestoneid' => 0, 'tags' => '#123456',
                'editFrom' => null, 'editTo' => null,
            ],
            [
                'id' => 11, 'headline' => 'Task one', 'type' => 'task', 'status' => 3,
                'projectId' => self::PROJECT_ID, 'storypoints' => 3, 'milestoneid' => self::MILESTONE_ID,
                'tags' => '', 'editFrom' => null, 'editTo' => null,
            ],
            [
                'id' => 12, 'headline' => 'Task two', 'type' => 'task', 'status' => 3,
                'projectId' => self::PROJECT_ID, 'storypoints' => 3, 'milestoneid' => self::MILESTONE_ID,
                'tags' => '', 'editFrom' => null, 'editTo' => null,
            ],
        ]);
        $this->connection->table('zp_entity_relationship')->insert([
            'entityA' => self::GOAL_ID,
            'entityAType' => 'GoalItem',
            'entityB' => self::MILESTONE_ID,
            'entityBType' => 'Ticket',
            'relationship' => EntityRelationshipEnum::TrackedBy->value,
        ]);
    }
}

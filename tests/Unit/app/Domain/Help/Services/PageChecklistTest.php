<?php

namespace Unit\app\Domain\Help\Services;

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\SQLiteConnection;
use Leantime\Core\UI\UiState;
use Leantime\Domain\Help\Services\OnboardingProgress;
use Leantime\Domain\Help\Services\PageChecklist;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Tickets\Repositories\Tickets as TicketRepository;
use PDO;
use Unit\TestCase;

/**
 * Page checklist ticks: project checks read the current project, checks about the person stay
 * ticked once done, and only keys not computed from data tick on a click.
 */
final class PageChecklistTest extends TestCase
{
    private const USER = 7;

    private const PROJECT = 4;

    private Connection $db;

    protected function setUp(): void
    {
        parent::setUp();

        $this->db = new SQLiteConnection(new PDO('sqlite::memory:'));
        $schema = $this->db->getSchemaBuilder();
        $schema->create('zp_settings', function (Blueprint $t): void {
            $t->string('key', 175)->primary();
            $t->text('value')->nullable();
        });
        $schema->create('zp_tickets', function (Blueprint $t): void {
            $t->increments('id');
            $t->integer('projectId');
            $t->string('type')->nullable();
            $t->integer('status')->nullable();
            $t->integer('milestoneid')->nullable();
            $t->dateTime('date')->nullable();
            $t->dateTime('modified')->nullable();
        });
        $schema->create('zp_canvas', function (Blueprint $t): void {
            $t->increments('id');
            $t->string('type');
            $t->integer('projectId');
        });
        $schema->create('zp_canvas_items', function (Blueprint $t): void {
            $t->increments('id');
            $t->integer('canvasId');
            $t->string('box');
            $t->decimal('currentValue', 10, 2)->nullable();
            $t->string('milestoneId')->nullable();
        });
        $schema->create('zp_reactions', function (Blueprint $t): void {
            $t->increments('id');
            $t->integer('userId');
            $t->string('module');
            $t->string('reaction');
        });
        $schema->create('zp_user', function (Blueprint $t): void {
            $t->increments('id');
            $t->string('status')->nullable();
            $t->string('source')->nullable();
        });
        $schema->create('zp_relationuserproject', function (Blueprint $t): void {
            $t->increments('id');
            $t->integer('userId');
            $t->integer('projectId');
        });

        session(['userdata.id' => self::USER]);
    }

    private function checklist(): PageChecklist
    {
        $progress = $this->createMock(OnboardingProgress::class);
        $progress->method('stepDone')->willReturn(false);

        return new PageChecklist($this->db, new UiState($this->db), $progress);
    }

    private function done(string $check, ?int $project = self::PROJECT, string $route = 'tickets.showkanban'): bool
    {
        return $this->checklist()->isDone($check, self::USER, $project, $route);
    }

    public function test_to_do_checks_read_the_current_project(): void
    {
        $this->assertFalse($this->done('todos.exists'));

        $this->db->table('zp_tickets')->insert(['projectId' => self::PROJECT, 'type' => 'milestone', 'status' => 3]);
        $this->assertFalse($this->done('todos.exists'), 'a milestone is not a to-do');

        $this->db->table('zp_tickets')->insert(['projectId' => self::PROJECT, 'type' => 'task', 'status' => 3]);
        $this->assertTrue($this->done('todos.exists'));
        $this->assertFalse($this->done('todos.moved'), 'still New');
        $this->assertFalse($this->done('todos.exists', 9), 'another project');
        $this->assertFalse($this->done('todos.exists', null), 'no project open');

        $this->db->table('zp_tickets')->insert(['projectId' => self::PROJECT, 'type' => 'task', 'status' => 0]);
        $this->assertTrue($this->done('todos.moved'));
    }

    public function test_moved_follows_the_projects_own_new_statuses(): void
    {
        // A project whose "not started" status is 5, and whose 3 means in progress.
        $tickets = $this->createMock(\Leantime\Domain\Tickets\Repositories\Tickets::class);
        $tickets->method('getStateLabels')->willReturn([
            5 => ['name' => 'Inbox', 'statusType' => 'NEW'],
            3 => ['name' => 'Doing', 'statusType' => 'INPROGRESS'],
            0 => ['name' => 'Done', 'statusType' => 'DONE'],
        ]);
        app()->instance(\Leantime\Domain\Tickets\Repositories\Tickets::class, $tickets);

        $this->db->table('zp_tickets')->insert(['projectId' => self::PROJECT, 'type' => 'task', 'status' => 5]);
        $this->assertFalse($this->done('todos.moved'), 'still in its project\'s New');

        $this->db->table('zp_tickets')->insert(['projectId' => self::PROJECT, 'type' => 'task', 'status' => 3]);
        $this->assertTrue($this->done('todos.moved'));
    }

    public function test_milestone_checks(): void
    {
        $this->db->table('zp_tickets')->insert(['projectId' => self::PROJECT, 'type' => 'milestone', 'date' => '2026-12-01 10:00:00']);
        $this->assertTrue($this->done('milestones.exists'));
        $this->assertFalse($this->done('milestones.grouped'));

        $this->db->table('zp_tickets')->insert(['projectId' => self::PROJECT, 'type' => 'task', 'milestoneid' => 1]);
        $this->assertTrue($this->done('milestones.grouped'));
    }

    public function test_goal_checks(): void
    {
        $this->db->table('zp_canvas')->insert(['id' => 1, 'type' => 'goalcanvas', 'projectId' => self::PROJECT]);
        $this->assertFalse($this->done('goals.exists'));

        $this->db->table('zp_canvas_items')->insert(['canvasId' => 1, 'box' => 'goal', 'currentValue' => null]);
        $this->assertTrue($this->done('goals.exists'));
        $this->assertFalse($this->done('goals.tracked'));
        $this->assertFalse($this->done('goals.linked'));

        $this->db->table('zp_canvas_items')->insert(['canvasId' => 1, 'box' => 'goal', 'currentValue' => '12', 'milestoneId' => '3']);
        $this->assertTrue($this->done('goals.tracked'));
        $this->assertFalse($this->done('goals.linked'), 'no such milestone');

        $this->db->table('zp_tickets')->insert(['id' => 3, 'projectId' => 99, 'type' => 'milestone', 'status' => 3]);
        $this->assertFalse($this->done('goals.linked'), 'in another project');
        $this->db->table('zp_tickets')->where('id', 3)->update(['projectId' => self::PROJECT, 'status' => -1]);
        $this->assertFalse($this->done('goals.linked'), 'archived');
        $this->db->table('zp_tickets')->where('id', 3)->update(['status' => 3]);
        $this->assertTrue($this->done('goals.linked'));
    }

    private function oldChecklistAt(int $percent): void
    {
        $projects = $this->createMock(ProjectService::class);
        $projects->method('getProjectSetupChecklist')->willReturn([[], $percent]);
        app()->instance(ProjectService::class, $projects);
    }

    public function test_project_overview_steps_follow_the_project(): void
    {
        $this->oldChecklistAt(40);
        $this->assertFalse($this->done('overview.goal'));
        $this->assertFalse($this->done('overview.milestone'));
        $this->assertFalse($this->done('overview.todo'));

        $this->db->table('zp_canvas')->insert(['id' => 1, 'type' => 'goalcanvas', 'projectId' => self::PROJECT]);
        $this->db->table('zp_canvas_items')->insert(['canvasId' => 1, 'box' => 'goal']);
        $this->db->table('zp_tickets')->insert(['projectId' => self::PROJECT, 'type' => 'task', 'status' => 3]);
        $this->assertTrue($this->done('overview.goal'));
        $this->assertFalse($this->done('overview.milestone'));
        $this->assertTrue($this->done('overview.todo'));
    }

    public function test_project_overview_steps_are_done_when_the_old_checklist_was_finished(): void
    {
        $this->oldChecklistAt(100);
        $this->assertTrue($this->done('overview.goal'));
        $this->assertTrue($this->done('overview.milestone'));
        $this->assertTrue($this->done('overview.todo'));
        $this->assertFalse($this->done('goals.exists'), 'the Goals page keeps its own step');
        $this->assertFalse($this->done('overview.goal', null), 'no project open');
        $this->assertFalse(PageChecklist::isClickTicked('overview.goal'), 'computed from data, not ticked by a click');
    }

    public function test_a_new_goal_at_zero_is_not_tracked_yet(): void
    {
        $this->db->table('zp_canvas')->insert(['id' => 1, 'type' => 'goalcanvas', 'projectId' => self::PROJECT]);
        $this->db->table('zp_canvas_items')->insert(['canvasId' => 1, 'box' => 'goal', 'currentValue' => '0']);
        $this->assertFalse($this->done('goals.tracked'), 'a new goal stores 0');
    }

    public function test_the_current_value_is_only_compared_with_a_number(): void
    {
        // PostgreSQL stops at an empty string against a number column ("invalid input syntax").
        $this->db->enableQueryLog();
        $this->done('goals.tracked');

        $queries = array_values(array_filter($this->db->getQueryLog(), fn (array $q): bool => str_contains($q['query'], 'currentValue')));
        $this->assertCount(1, $queries);
        $query = $queries[0];
        $this->assertNotContains('', $query['bindings']);
        $this->assertContains(0, $query['bindings']);
    }

    public function test_a_goal_linked_from_the_goal_dialog_counts(): void
    {
        $this->db->getSchemaBuilder()->create('zp_entity_relationship', function (Blueprint $t): void {
            $t->increments('id');
            $t->integer('entityA');
            $t->string('entityAType');
            $t->integer('entityB');
            $t->string('entityBType');
            $t->string('relationship');
        });
        $this->db->table('zp_canvas')->insert(['id' => 1, 'type' => 'goalcanvas', 'projectId' => self::PROJECT]);
        $goal = $this->db->table('zp_canvas_items')->insertGetId(['canvasId' => 1, 'box' => 'goal']);
        $other = $this->db->table('zp_tickets')->insertGetId(['projectId' => 9, 'type' => 'milestone', 'status' => 3]);
        $milestone = $this->db->table('zp_tickets')->insertGetId(['projectId' => self::PROJECT, 'type' => 'milestone', 'status' => 3]);
        $link = fn (int $to) => $this->db->table('zp_entity_relationship')->insert([
            'entityA' => $goal, 'entityAType' => 'GoalItem', 'entityB' => $to, 'entityBType' => 'Ticket',
            'relationship' => \Leantime\Core\Support\EntityRelationshipEnum::TrackedBy->value,
        ]);

        $link($other);
        $this->assertFalse($this->done('goals.linked'), 'a milestone from another project');

        $link($milestone);
        $this->assertTrue($this->done('goals.linked'));
    }

    public function test_company_settings_checks_read_the_workspace(): void
    {
        $this->assertFalse($this->done('company.name'));
        $this->db->table('zp_settings')->insert(['key' => 'companysettings.sitename', 'value' => 'Leantime']);
        $this->assertFalse($this->done('company.name'), 'the default name');
        $this->db->table('zp_settings')->where('key', 'companysettings.sitename')->update(['value' => 'Corner Cafe']);
        $this->assertTrue($this->done('company.name'));

        $this->assertFalse($this->done('company.logo'));
        $this->db->table('zp_settings')->insert(['key' => 'companysettings.logoPath', 'value' => 'logos/x.png']);
        $this->assertTrue($this->done('company.logo'));

        $this->db->table('zp_user')->insert(['id' => self::USER, 'status' => 'a']);
        $this->db->table('zp_user')->insert(['id' => 98, 'status' => 'a', 'source' => 'api']);
        $this->assertFalse($this->done('company.team'), 'only the person themselves and an API key');
        $this->db->table('zp_user')->insert(['id' => 99, 'status' => 'i']);
        $this->assertTrue($this->done('company.team'));

        $this->assertFalse(PageChecklist::isClickTicked('company.logo'), 'computed from data');
    }

    public function test_project_hub_checks_stay_done(): void
    {
        $this->assertFalse($this->done('projects.opened', null));
        $this->db->table('zp_settings')->insert(['key' => 'usersettings.'.self::USER.'.lastProject', 'value' => '4']);
        $this->assertTrue($this->done('projects.opened', null));

        $this->db->table('zp_reactions')->insert(['userId' => self::USER, 'module' => 'project', 'reaction' => 'favorite']);
        $this->assertTrue($this->done('projects.starred', null));
        $this->db->table('zp_reactions')->delete();
        $this->assertTrue($this->done('projects.starred', null), 'sticky once done');

        $this->db->table('zp_relationuserproject')->insert(['userId' => self::USER, 'projectId' => 1]);
        $this->db->table('zp_relationuserproject')->insert(['userId' => self::USER, 'projectId' => 1]);
        $this->assertFalse($this->done('projects.second', null), 'twice on one project is one project');
        $this->db->table('zp_relationuserproject')->insert(['userId' => self::USER, 'projectId' => 2]);
        $this->assertTrue($this->done('projects.second', null));
    }

    public function test_open_to_dos_are_the_ones_my_to_dos_shows(): void
    {
        $asked = null;
        $rows = [];
        $tickets = $this->createMock(TicketRepository::class);
        $tickets->method('getAllBySearchCriteria')->willReturnCallback(function (array $criteria, string $sort, ?int $limit) use (&$asked, &$rows): bool|array {
            $asked = $criteria + ['limit' => $limit];

            return $rows;
        });
        app()->instance(TicketRepository::class, $tickets);

        $this->assertSame(0, $this->checklist()->openTodoCount(self::USER));
        $this->assertSame([(string) self::USER, 'not_done', 'milestone', '', 2], [$asked['users'], $asked['status'], $asked['excludeType'], $asked['currentProject'], $asked['limit']]);

        $rows = [['id' => 1], ['id' => 2]];
        $this->assertSame(2, $this->checklist()->openTodoCount(self::USER));

        $rows = false;
        $this->assertNull($this->checklist()->openTodoCount(self::USER), 'could not be read');
    }

    public function test_a_project_without_a_new_status_still_ticks_move_one_along(): void
    {
        $tickets = $this->createMock(TicketRepository::class);
        $tickets->method('getStateLabels')->willReturn([3 => ['statusType' => 'INPROGRESS'], 0 => ['statusType' => 'DONE']]);
        app()->instance(TicketRepository::class, $tickets);
        $this->db->table('zp_tickets')->insert(['projectId' => self::PROJECT, 'type' => 'task', 'status' => 3]);

        $this->assertTrue($this->done('todos.moved'));
    }

    public function test_another_to_dos_view_ticks_on_a_visit_or_a_click(): void
    {
        $this->assertFalse($this->done('todos.views'));
        $this->assertTrue($this->done('todos.views', self::PROJECT, 'tickets.showList'));

        $this->assertTrue($this->checklist()->tick('todos.views'));
        $this->assertTrue($this->done('todos.views'));

        $this->assertFalse($this->checklist()->tick('goals.exists'));
    }
}

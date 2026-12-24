<?php

namespace Unit\app\Domain\Help\Services;

use Carbon\CarbonInterface;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\SQLiteConnection;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Events\EventDispatcher;
use Leantime\Core\Modules\ProjectModules;
use Leantime\Core\UI\UiState;
use Leantime\Domain\Help\Services\Helper;
use Leantime\Domain\Help\Services\HelpGuide;
use Leantime\Domain\Help\Services\OnboardingProgress;
use Leantime\Domain\Help\Services\PageChecklist;
use Leantime\Domain\Projects\Services\Projects;
use Leantime\Domain\Setting\Repositories\Setting as SettingRepository;
use Leantime\Domain\Setting\Services\Setting;
use Leantime\Domain\Tickets\Repositories\Tickets as TicketRepository;
use PDO;
use Unit\TestCase;

/**
 * The help guide: page entries and plugin hooks, page checklists, the dot, the arrow on My To-Dos'
 * +, and opening by itself only once.
 */
final class HelpGuideTest extends TestCase
{
    private const USER = 7;

    private Connection $db;

    /** @var array<string, mixed> */
    private array $dispatcherSnapshot = [];

    protected function setUp(): void
    {
        parent::setUp();

        $reflection = new \ReflectionClass(EventDispatcher::class);
        foreach (['filterRegistry', 'available_hooks', 'patternMatchCache', 'compiledPatternCache', 'filterRegistryVersion'] as $prop) {
            $this->dispatcherSnapshot[$prop] = $reflection->getProperty($prop)->getValue();
        }

        $this->db = new SQLiteConnection(new PDO('sqlite::memory:'));
        $this->db->getSchemaBuilder()->create('zp_settings', function (Blueprint $t): void {
            $t->string('key', 175)->primary();
            $t->text('value')->nullable();
        });

        foreach (['zp_reactions' => ['userId', 'module', 'reaction'], 'zp_relationuserproject' => ['userId', 'projectId']] as $table => $columns) {
            $this->db->getSchemaBuilder()->create($table, function (Blueprint $t) use ($columns): void {
                $t->increments('id');
                foreach ($columns as $column) {
                    $t->string($column)->nullable();
                }
            });
        }

        session(['userdata.id' => self::USER, 'currentProject' => null]);
    }

    protected function tearDown(): void
    {
        $reflection = new \ReflectionClass(EventDispatcher::class);
        foreach ($this->dispatcherSnapshot as $prop => $value) {
            $reflection->getProperty($prop)->setValue(null, $value);
        }

        parent::tearDown();
    }

    /**
     * A guide whose Getting started part shows the given stage (or nothing).
     *
     * @param  list<string>  $denied  Permissions the person doesn't have (they have every other one).
     */
    private function guide(?string $stage = 'steps', bool $todoDone = true, ?string $mode = 'full', ?ProjectModules $modules = null, array $denied = []): HelpGuide
    {
        $steps = ['todo' => $todoDone, 'plan' => $stage === 'extras', 'timer' => $stage === 'extras'];
        $progress = $this->createMock(OnboardingProgress::class);
        $progress->method('forUser')->willReturnCallback(fn (int $id, ?CarbonInterface $now, bool $canInvite, array $only): ?array => $stage === null || $only === [] ? null : [
            'stage' => $stage,
            'steps' => array_intersect_key($steps, array_flip($only)),
            'extras' => $stage === 'extras' ? ['app' => false, 'docs' => false] + ($canInvite ? ['team' => false] : []) : [],
        ]);
        $progress->method('stepDone')->willReturnCallback(fn (string $key): bool => $steps[$key] ?? false);

        $ui = new UiState($this->db);
        // Most tests look at the full guide; a person's mode is kept once it is set.
        if ($mode !== null && $ui->get(HelpGuide::STATE_MODE) === null) {
            $ui->set(HelpGuide::STATE_MODE, $mode);
        }

        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('currentUserCan')->willReturnCallback(fn (string $key): bool => ! in_array($key, $denied, true));
        // My Work asks for any of the person's projects.
        $projects = $this->createMock(Projects::class);
        $projects->method('whereAllowed')->willReturnCallback(fn (array $rows, string $key): array => in_array($key, $denied, true) ? [] : [['id' => 1]]);

        return new HelpGuide($ui, $progress, null, new PageChecklist($this->db, $ui, $progress), $modules, $permissions, $projects);
    }

    private const READ_ONLY = ['tickets.create', 'tickets.edit', 'goals.create', 'goals.edit', 'timesheets.create', 'projects.create', 'users.create', 'users.view', 'company.settings.edit'];

    public function test_steps_need_the_permission_they_declare(): void
    {
        $titles = function (string $route, array $denied): array {
            $page = $this->guide(null, denied: $denied)->forPage(self::USER, $route, false, false)['page'];

            return [$page['mode'], array_column($page['items'], 'title')];
        };

        foreach (['dashboard.home', 'dashboard.show', 'tickets.roadmap', 'goalcanvas.dashboard', 'setting.editCompanySettings'] as $route) {
            $this->assertCount(3, $titles($route, [])[1], $route);
            $this->assertSame(['plain', []], $titles($route, self::READ_ONLY), $route);
        }
        $this->assertCount(1, $titles('tickets.showKanban', self::READ_ONLY)[1], 'other views of the to-dos');
        $this->assertCount(2, $titles('projects.showMy', self::READ_ONLY)[1], 'open and star a project');

        // One permission at a time, so a custom role gets exactly the steps it can do.
        $this->assertCount(2, $titles('goalcanvas.dashboard', ['goals.create'])[1]);
        $this->assertCount(2, $titles('setting.editCompanySettings', ['users.create'])[1]);
    }

    public function test_getting_started_counts_only_the_steps_the_person_can_do(): void
    {
        $none = $this->guide('steps', false, denied: self::READ_ONLY)->forPage(self::USER, 'dashboard.home', true, false);
        $this->assertNull($none['gettingStarted']);
        $this->assertSame([false, false, false, false], [$none['coach'], $none['autoOpen'], $none['openAfterTodo'], $none['rowsWait']]);
        $this->assertNotSame('', $none['page']['fits'], 'the page is still explained');

        // May plan to-dos and log time, but not add any: no arrow, and nothing waits for a first to-do.
        $two = $this->guide('steps', false, denied: ['tickets.create'])->forPage(self::USER, 'dashboard.home', true, false);
        $this->assertSame([0, 2], [$two['gettingStarted']['done'], $two['gettingStarted']['total']]);
        $this->assertSame([false, false], [$two['coach'], $two['rowsWait']]);
    }

    public function test_invite_a_teammate_opens_a_page_the_person_may_see(): void
    {
        $link = fn (array $denied) => array_column($this->guide('extras', denied: $denied)->forPage(self::USER, 'dashboard.home', false, false)['page']['extras'], 'href', 'key')['team'] ?? null;

        $this->assertStringEndsWith('/users/showAll', $link([]));
        $this->assertSame('#/users/newUser', $link(['users.view']), 'a manager');
        $this->assertNull($link(['users.view', 'users.create']));
    }

    /** Project modules with Goals switched off (every other module on). */
    private function goalsOff(): ProjectModules
    {
        $modules = $this->createMock(ProjectModules::class);
        $modules->method('isEnabled')->willReturnCallback(fn (string $module): bool => $module !== 'goalcanvas');

        return $modules;
    }

    private function state(string $name): ?string
    {
        return (new UiState($this->db))->get($name);
    }

    public function test_company_settings_or_the_config_switch_the_guide_off(): void
    {
        $stored = false;
        $settings = $this->createMock(SettingRepository::class);
        $settings->method('getSetting')->willReturnCallback(function (string $key) use (&$stored) {
            return $key === Setting::SETTING_HELP_GUIDE ? $stored : false;
        });
        app()->instance(SettingRepository::class, $settings);

        $this->assertTrue(HelpGuide::enabled(), 'on by default');
        $stored = '0';
        $this->assertFalse(HelpGuide::enabled(), 'off in Company Settings');
        $stored = '1';
        $this->assertTrue(HelpGuide::enabled());

        $_ENV['LEAN_HELP_GUIDE_ENABLED'] = 'false';
        try {
            $this->assertFalse(HelpGuide::enabled());
        } finally {
            unset($_ENV['LEAN_HELP_GUIDE_ENABLED']);
        }
    }

    public function test_core_pages_cover_the_starting_pages_minus_the_planner_plugin(): void
    {
        $pages = $this->guide()->pages();

        $this->assertSame(['company-settings', 'goals', 'milestones', 'my-work', 'project-overview', 'projects', 'todos'], array_keys($pages));
        foreach ($pages as $page) {
            $this->assertLessThanOrEqual(3, count($page['items']), $page['key'].' has more than three rows');
            $this->assertNotEmpty($page['fits']);
            // No tours: every step points the way with Show me.
            $this->assertArrayNotHasKey('tour', $page);
        }
    }

    public function test_a_route_finds_its_page(): void
    {
        $pages = $this->guide()->pages();

        $this->assertSame('todos', HelpGuide::pageForRoute($pages, 'tickets.showKanban')['key']);
        $this->assertSame('todos', HelpGuide::pageForRoute($pages, 'tickets.showlist')['key']);
        $this->assertSame('milestones', HelpGuide::pageForRoute($pages, 'tickets.roadmap')['key']);
        $this->assertNull(HelpGuide::pageForRoute($pages, 'wiki.show'));
        $this->assertSame('my-work', HelpGuide::pageForRoute($pages, 'dashboard.home')['key']);
    }

    public function test_a_plugin_adds_a_page_entry_through_the_pages_filter(): void
    {
        EventDispatcher::add_filter_listener(HelpGuide::HOOK_CONTEXT.'.pages', function (array $pages): array {
            $pages['weekly-planner'] = [
                'key' => 'weekly-planner',
                'routes' => ['myWeek.show'],
                'title' => 'Weekly Planner',
                'lead' => 'Your week, one day at a time.',
                'items' => [['title' => 'Plan a day', 'text' => 'Drag a to-do onto it.']],
                'fits' => 'Plain text works too.',
            ];

            return $pages;
        });

        $view = $this->guide()->forPage(self::USER, 'myweek.show', false, true);

        $this->assertSame('weekly-planner', $view['page']['key']);
        $this->assertSame('Weekly Planner', $view['page']['title']);
        $this->assertSame('Plain text works too.', $view['page']['fits']);
        $this->assertArrayNotHasKey('tour', $view);
    }

    public function test_a_plugin_adds_rows_and_tabs_through_the_sections_filter(): void
    {
        EventDispatcher::add_filter_listener(HelpGuide::HOOK_CONTEXT.'.sections', fn (): array => [
            ['type' => 'row', 'key' => 'leo', 'label' => 'Ask a question', 'event' => 'lt:myplugin:open'],
            ['type' => 'tab', 'key' => 'leo', 'label' => 'Leo', 'view' => 'myplugin::partials.chatTab', 'icon' => 'leo', 'wide' => true, 'hint' => 'Answers questions about your work.'],
            ['type' => 'tab', 'key' => 'notes', 'label' => 'Notes', 'view' => 'notes::guideTab', 'icon' => 'fa-x" onclick="y'],
            ['type' => 'row', 'key' => '', 'label' => 'No key, left out'],
            ['type' => 'tab', 'key' => 'noview', 'label' => 'No view, left out'],
            ['type' => 'tab', 'key' => str_repeat('a', 41), 'label' => 'Key too long to remember, left out', 'view' => 'myplugin::partials.chatTab'],
        ]);

        $sections = $this->guide()->sections('dashboard.home', self::USER);

        $this->assertCount(1, $sections['rows']);
        $this->assertSame('lt:myplugin:open', $sections['rows'][0]['event']);
        $this->assertCount(2, $sections['tabs']);
        $this->assertSame('myplugin::partials.chatTab', $sections['tabs'][0]['view']);
        $this->assertSame('leo', $sections['tabs'][0]['icon']);
        $this->assertTrue($sections['tabs'][0]['wide']);
        $this->assertSame('Answers questions about your work.', $sections['tabs'][0]['hint']);
        $this->assertSame('', $sections['tabs'][1]['hint']);
        $this->assertSame('', $sections['tabs'][1]['icon'], 'odd icon classes are dropped');
        $this->assertFalse($sections['tabs'][1]['wide']);
    }

    public function test_it_opens_by_itself_once_on_my_work_for_someone_new(): void
    {
        $this->assertTrue(HelpGuide::shouldAutoOpen('dashboard.home', false, true));
        $this->assertFalse(HelpGuide::shouldAutoOpen('dashboard.home', true, true), 'only once');
        $this->assertFalse(HelpGuide::shouldAutoOpen('dashboard.home', false, false), 'not for existing users');
        $this->assertFalse(HelpGuide::shouldAutoOpen('tickets.showKanban', false, true), 'only on My Work');

        // It opens on the checklist; the hello is one click back ("Start here").
        $first = $this->guide()->forPage(self::USER, 'dashboard.home', false, false);
        $this->assertTrue($first['autoOpen']);
        $this->assertTrue($first['open']);
        $this->assertSame('page', $first['view']);
        $this->assertSame('checklist', $first['page']['mode']);

        // The page saves the state once it opened by itself.
        $this->guide()->saveState(true, 'hello');
        $this->assertSame('1', $this->state(HelpGuide::STATE_AUTO_OPENED));

        $this->guide()->saveState(false, 'hello');
        $again = $this->guide()->forPage(self::USER, 'dashboard.home', false, false);
        $this->assertFalse($again['autoOpen']);
        $this->assertFalse($again['open']);
    }

    public function test_the_dot_shows_until_the_guide_is_opened_on_that_page(): void
    {
        $this->assertTrue(HelpGuide::showDot(true, false, false));
        $this->assertFalse(HelpGuide::showDot(true, false, true), 'not while open');
        $this->assertFalse(HelpGuide::showDot(true, true, false), 'not once seen');
        $this->assertFalse(HelpGuide::showDot(false, false, false), 'not without an entry');

        $guide = $this->guide();
        $this->assertTrue($guide->forPage(self::USER, 'tickets.showKanban', false, false)['dot']);

        $this->assertTrue($guide->markSeen('todos'));
        $view = $this->guide()->forPage(self::USER, 'tickets.showKanban', false, false);
        $this->assertFalse($view['dot']);
        $this->assertFalse($view['pageIsNew']);
        $this->assertTrue($view['dot'] === false && $this->guide()->forPage(self::USER, 'tickets.roadmap', false, false)['dot']);
    }

    public function test_a_plugin_page_with_capitals_in_its_key_is_seen_once(): void
    {
        EventDispatcher::add_filter_listener(HelpGuide::HOOK_CONTEXT.'.pages', function (array $pages): array {
            $pages['WeeklyPlanner'] = ['key' => 'WeeklyPlanner', 'routes' => ['myWeek.show'], 'title' => 'Weekly Planner', 'items' => []];

            return $pages;
        });

        $before = $this->guide()->forPage(self::USER, 'myWeek.show', false, false);
        $this->assertTrue($before['pageIsNew']);

        // What the page sends back is the key it was given.
        $this->assertTrue($this->guide()->markSeen($before['page']['key']));
        $after = $this->guide()->forPage(self::USER, 'myWeek.show', false, false);
        $this->assertFalse($after['pageIsNew']);
        $this->assertFalse($after['dot']);
    }

    public function test_accounts_from_before_the_guide_get_the_quiet_guide(): void
    {
        $this->assertSame('full', HelpGuide::modeFor(null, true), 'a new account or teammate');
        $this->assertSame('quiet', HelpGuide::modeFor(null, false), 'an account that finished its first login');
        $this->assertSame('full', HelpGuide::modeFor('full', false), 'kept once set');
        $this->assertSame('quiet', HelpGuide::modeFor('quiet', true), 'kept once set');

        // No mode yet and the first login long done: quiet, and it is saved.
        $view = $this->guide('steps', false, null)->forPage(self::USER, 'dashboard.home', false, false);
        $this->assertSame('quiet', $view['mode']);
        $this->assertSame('quiet', $this->state(HelpGuide::STATE_MODE));
        $this->assertNull($view['gettingStarted'], 'no Getting started');
        $this->assertFalse($view['autoOpen']);
        $this->assertFalse($view['coach'], 'no first-to-do flag');
        $this->assertFalse($view['dot'], 'no dots');
        $this->assertNotNull($view['page'], 'the page guide is there once opened');
        $this->assertFalse($this->guide('steps', false, null)->forPage(self::USER, 'tickets.showKanban', false, false)['dot']);
    }

    public function test_a_new_account_keeps_the_full_guide_after_its_first_login(): void
    {
        $first = $this->guide('steps', false, null)->forPage(self::USER, 'dashboard.home', true, false);
        $this->assertSame('full', $first['mode']);
        $this->assertTrue($first['coach']);

        // First login done: still the full guide.
        $later = $this->guide('steps', true, null)->forPage(self::USER, 'tickets.showKanban', false, false);
        $this->assertSame('full', $later['mode']);
        $this->assertTrue($later['dot']);
    }

    public function test_the_guide_comes_first_while_steps_are_left_then_the_last_tab(): void
    {
        $this->assertTrue(HelpGuide::isTabView('tab-leo'));
        $this->assertFalse(HelpGuide::isTabView('tab-'));
        $this->assertFalse(HelpGuide::isTabView('tab-leo<b>'));

        $this->assertSame('page', HelpGuide::viewFor('tab-leo', ['tab-leo'], true), 'steps left: the guide');
        $this->assertSame('tab-leo', HelpGuide::viewFor('tab-leo', ['tab-leo'], false), 'no steps left: last used');
        $this->assertSame('page', HelpGuide::viewFor('tab-leo', [], false), 'the tab is gone');
        $this->assertSame('hello', HelpGuide::viewFor('hello', ['tab-leo'], true));

        // The last tab is saved and comes back where there are no steps left.
        EventDispatcher::add_filter_listener(HelpGuide::HOOK_CONTEXT.'.sections', fn (): array => [
            ['type' => 'tab', 'key' => 'leo', 'label' => 'Leo', 'view' => 'myplugin::partials.chatTab'],
        ]);
        $this->assertTrue($this->guide()->saveState(true, 'tab-leo'));
        $this->assertSame('tab-leo', $this->state(HelpGuide::STATE_VIEW));
        $this->assertSame('tab-leo', $this->guide()->forPage(self::USER, 'ideas.showBoards', false, false)['view'], 'a page without steps');
        $this->assertSame('page', $this->guide()->forPage(self::USER, 'projects.showMy', false, false)['view'], 'Project Hub, steps left');
        $this->guide()->saveState(true, 'tab-<x>');
        $this->assertSame('tab-leo', $this->state(HelpGuide::STATE_VIEW), 'odd views are not saved');
    }

    public function test_mark_seen_rejects_odd_keys(): void
    {
        $guide = $this->guide();

        $this->assertFalse($guide->markSeen(''));
        $this->assertFalse($guide->markSeen('a,b'));
        $this->assertFalse($guide->markSeen(str_repeat('a', 65)));
        $this->assertSame(0, $this->db->table('zp_settings')->where('key', 'like', '%seen%')->count());
    }

    public function test_pages_seen_in_two_tabs_at_once_are_both_remembered(): void
    {
        $one = $this->guide();
        $two = $this->guide();
        $this->assertTrue($one->markSeen('todos'));
        $this->assertTrue($two->markSeen('Goals'));

        $this->assertSame('1', $this->state(HelpGuide::STATE_SEEN.'todos'));
        $this->assertSame('1', $this->state(HelpGuide::STATE_SEEN.'goals'), 'saved in small letters');
    }

    public function test_my_work_checklist_is_getting_started_and_names_the_planner_only_when_it_is_on(): void
    {
        $withPlanner = $this->guide()->forPage(self::USER, 'dashboard.home', false, true)['page'];
        $this->assertSame('checklist', $withPlanner['mode']);
        $this->assertSame(1, $withPlanner['next'], 'the plan step leads');
        $this->assertSame(1, $withPlanner['done']);
        $this->assertSame([true, false, false], array_column($withPlanner['items'], 'done'));
        $this->assertSame(__('help.guide.steps.plan_text_planner'), $withPlanner['items'][1]['text']);
        $this->assertStringStartsWith('#calendar .fc-timegrid-col.fc-day-today||', $withPlanner['items'][1]['target'], '"Show me" drops on today in the calendar');
        $this->assertSame('#yourToDoContainer .draggable-todo:not([data-item-type="milestone"])', $withPlanner['items'][1]['source'], 'and drags from a to-do, not a milestone');
        $this->assertSame(__('help.guide.steps.plan_point_planner'), $withPlanner['items'][1]['point']);

        $without = $this->guide()->forPage(self::USER, 'dashboard.home', false, false)['page'];
        $this->assertSame(__('help.guide.steps.plan_text_calendar'), $without['items'][1]['text']);

        $gs = $this->guide()->forPage(self::USER, 'dashboard.home', false, false)['gettingStarted'];
        $this->assertSame(1, $gs['done']);
        $this->assertSame(3, $gs['total']);
    }

    public function test_project_pages_tick_from_the_project_and_lead_with_the_first_open_item(): void
    {
        session(['currentProject' => 4]);
        $this->db->getSchemaBuilder()->create('zp_tickets', function (Blueprint $t): void {
            $t->increments('id');
            $t->integer('projectId');
            $t->string('type')->nullable();
            $t->integer('status')->nullable();
            $t->integer('milestoneid')->nullable();
            $t->dateTime('date')->nullable();
            $t->dateTime('modified')->nullable();
        });
        $this->db->table('zp_tickets')->insert(['projectId' => 4, 'type' => 'task', 'status' => 3]);

        $todos = $this->guide()->forPage(self::USER, 'tickets.showKanban', false, false)['page'];
        $this->assertSame('checklist', $todos['mode']);
        $this->assertSame([true, false, false], array_column($todos['items'], 'done'));
        $this->assertSame(1, $todos['next']);
        $this->assertSame('todos.views', $todos['items'][2]['tick'], 'ticks on a visit or a click');
        $this->assertSame([], $todos['autoTick']);

        // Table view: "See them another way" is done, and the page saves it.
        $table = $this->guide()->forPage(self::USER, 'tickets.showAll', false, false)['page'];
        $this->assertTrue($table['items'][2]['done']);
        $this->assertSame(['todos.views'], $table['autoTick']);

        // Saved: the next visits have nothing to send.
        $this->assertTrue($this->guide()->tickItem('todos.views'));
        foreach (['tickets.showAll', 'tickets.showList'] as $otherView) {
            $again = $this->guide()->forPage(self::USER, $otherView, false, false)['page'];
            $this->assertTrue($again['items'][2]['done']);
            $this->assertSame([], $again['autoTick'], $otherView);
        }

        // Another project starts open again.
        session(['currentProject' => 5]);
        $other = $this->guide()->forPage(self::USER, 'tickets.showKanban', false, false)['page'];
        $this->assertFalse($other['items'][0]['done']);
    }

    public function test_a_step_for_a_switched_off_module_is_left_out_and_not_counted(): void
    {
        session(['currentProject' => 4]);
        $todoDone = false;
        EventDispatcher::add_filter_listener(HelpGuide::HOOK_CONTEXT.'.pages', function (array $pages) use (&$todoDone): array {
            $pages['planner'] = [
                'key' => 'planner',
                'routes' => ['myweek.show'],
                'title' => 'Weekly Planner',
                'items' => [
                    ['title' => 'Set a goal', 'done' => false, 'module' => 'goalcanvas'],
                    ['title' => 'Add a milestone', 'done' => true],
                    ['title' => 'Add a to-do', 'done' => $todoDone],
                ],
            ];

            return $pages;
        });

        // Goals on: the goal step leads.
        $on = $this->guide()->forPage(self::USER, 'myweek.show', false, false)['page'];
        $this->assertSame(['Set a goal', 'Add a milestone', 'Add a to-do'], array_column($on['items'], 'title'));
        $this->assertSame(0, $on['next']);

        // Goals off: the step is gone, the to-do step is next, and it counts 1 of 2.
        $off = $this->guide(modules: $this->goalsOff())->forPage(self::USER, 'myweek.show', false, false)['page'];
        $this->assertSame(['Add a milestone', 'Add a to-do'], array_column($off['items'], 'title'));
        $this->assertSame('checklist', $off['mode']);
        $this->assertSame(1, $off['next']);
        $this->assertSame([1, 2], [$off['done'], $off['total']]);

        // With the other two done the page is done, without the goal.
        $todoDone = true;
        $done = $this->guide(modules: $this->goalsOff())->forPage(self::USER, 'myweek.show', false, false)['page'];
        $this->assertSame('done', $done['mode']);
        $this->assertNull($done['next']);
        $this->assertSame([2, 2], [$done['done'], $done['total']]);
    }

    public function test_core_goal_steps_name_the_goals_module_and_to_dos_point_at_every_view(): void
    {
        $pages = $this->guide()->pages();

        $this->assertSame('goalcanvas', $pages['project-overview']['items'][0]['module'] ?? null);
        $this->assertSame('goalcanvas', $pages['milestones']['items'][2]['module'] ?? null);

        // The To-Dos menu link opens the last view used (Kanban, Table or List), maybe with filters.
        $target = $pages['milestones']['items'][1]['target'];
        foreach (['showKanban', 'showAll', 'showList'] as $view) {
            $this->assertStringContainsString('a[href$="/tickets/'.$view.'"]', $target);
            $this->assertStringContainsString('a[href*="/tickets/'.$view.'?"]', $target);
        }
    }

    public function test_a_page_with_every_item_done_shows_no_step(): void
    {
        EventDispatcher::add_filter_listener(HelpGuide::HOOK_CONTEXT.'.pages', function (array $pages): array {
            $pages['planner'] = [
                'key' => 'planner',
                'routes' => ['myweek.show'],
                'title' => 'Weekly Planner',
                'items' => [
                    ['title' => 'Plan a day', 'done' => true],
                    ['title' => 'Plan a week', 'check' => fn (int $userId, ?int $projectId): bool => $userId === self::USER],
                ],
            ];

            return $pages;
        });

        $page = $this->guide()->forPage(self::USER, 'myweek.show', false, false)['page'];
        $this->assertSame('done', $page['mode'], 'all done: "You\'ve done the basics here." and no step');
        $this->assertSame([true, true], array_column($page['items'], 'done'));
        $this->assertNull($page['next']);
    }

    public function test_click_ticks_save_only_keys_not_computed_from_data(): void
    {
        EventDispatcher::add_filter_listener(HelpGuide::HOOK_CONTEXT.'.pages', function (array $pages): array {
            $pages['weekly-planner'] = ['key' => 'weekly-planner', 'routes' => ['myWeek.show'], 'title' => 'Weekly Planner',
                'items' => [['title' => 'Try it', 'check' => 'planner.tried']]];

            return $pages;
        });
        $guide = $this->guide();

        $this->assertTrue($guide->tickItem('todos.views'));
        $this->assertSame('1', $this->state(PageChecklist::STATE_DONE.'todos.views'));
        $this->assertTrue($guide->tickItem('planner.tried'), 'a plugin item without a core check');
        $this->assertFalse($guide->tickItem('x1'), 'only steps a page declares');
        $this->assertNull($this->state(PageChecklist::STATE_DONE.'x1'));
        $this->assertFalse($guide->tickItem('todos.exists'));
        $this->assertFalse($guide->tickItem('mywork.todo'));
        $this->assertFalse($guide->tickItem('projects.starred'));
        $this->assertFalse($guide->tickItem('a,b'));
    }

    public function test_the_arrow_shows_on_a_new_accounts_first_my_work_until_closed(): void
    {
        $this->assertTrue(HelpGuide::showCoach('dashboard.home', true, false, false));
        $this->assertFalse(HelpGuide::showCoach('tickets.showKanban', true, false, false), 'only on My Work');
        $this->assertFalse(HelpGuide::showCoach('dashboard.home', false, false, false), 'first login finished');
        $this->assertFalse(HelpGuide::showCoach('dashboard.home', true, true, false), 'closed before');
        $this->assertFalse(HelpGuide::showCoach('dashboard.home', true, false, true), 'already has a to-do');

        $this->assertTrue($this->guide('steps', false)->forPage(self::USER, 'dashboard.home', true, false)['coach']);
        $this->assertFalse($this->guide('steps', true)->forPage(self::USER, 'dashboard.home', true, false)['coach']);
        $this->assertFalse($this->guide(null)->forPage(self::USER, 'dashboard.home', true, false)['coach'], 'existing users');
    }

    public function test_extras_open_outside_links_in_a_new_tab(): void
    {
        $page = $this->guide('extras', denied: ['users.create'])->forPage(self::USER, 'dashboard.home', false, false)['page'];
        $this->assertSame('extras', $page['mode'], 'My Work shows More to try once the three are done');
        $extras = $page['extras'];

        $byKey = array_column($extras, null, 'key');
        $this->assertSame(['app', 'docs'], array_keys($byKey), 'the phone app and the docs only');
        $this->assertTrue($byKey['app']['external']);
        $this->assertTrue($byKey['docs']['external']);
    }

    public function test_getting_started_is_only_looked_up_on_my_work(): void
    {
        $progress = $this->createMock(OnboardingProgress::class);
        $progress->expects($this->once())->method('forUser')->willReturn(null);
        $ui = new UiState($this->db);
        $ui->set(HelpGuide::STATE_MODE, 'full');
        $guide = new HelpGuide($ui, $progress, null, new PageChecklist($this->db, $ui, $progress));

        foreach (['tickets.showKanban', 'dashboard.show', 'wiki.show', 'dashboard.home'] as $route) {
            $guide->forPage(self::USER, $route, false, false);
        }
    }

    public function test_the_phone_app_is_a_link_under_the_steps_until_more_to_try_has_it(): void
    {
        EventDispatcher::add_filter_listener(HelpGuide::HOOK_CONTEXT.'.sections', fn (): array => [
            ['type' => 'row', 'key' => 'assistant', 'label' => 'Connect your AI assistant', 'href' => '/x'],
        ]);
        $rows = fn (?string $stage, string $route, bool $firstLogin = false): array => array_column($this->guide($stage)->forPage(self::USER, $route, $firstLogin, false)['sections']['rows'], 'key');

        $this->assertSame(['app', 'assistant'], $rows('steps', 'dashboard.home'), 'a new account, before a plugin\'s link');
        $this->assertSame(['app', 'assistant'], $rows(null, 'dashboard.home'), 'an account from before');
        $this->assertSame(['assistant'], $rows('steps', 'tickets.showKanban'), 'only on My Work');
        $this->assertSame(['assistant'], $rows('extras', 'dashboard.home'), 'not twice');

        $view = $this->guide('steps')->forPage(self::USER, 'dashboard.home', false, false);
        $this->assertSame(3, $view['gettingStarted']['total'], 'it is not a step');
    }

    public function test_getting_started_is_only_its_steps_until_the_first_to_do(): void
    {
        $view = fn (?string $stage, bool $todoDone, string $route = 'dashboard.home'): array => $this->guide($stage, $todoDone)->forPage(self::USER, $route, false, false);

        $this->assertTrue($view('steps', false)['rowsWait'], 'the app and plugin links wait');
        $this->assertFalse($view('steps', true)['rowsWait'], 'after the first to-do they show');
        $this->assertFalse($view(null, false)['rowsWait'], 'an account from before has no steps to wait for');
        $this->assertFalse($view('steps', false, 'tickets.showKanban')['rowsWait'], 'only on My Work');

        $this->assertSame('', $view('steps', true)['page']['fits']);
        $this->assertNotSame('', $view('extras', true)['page']['fits']);
        $this->assertNotSame('', $view(null, false)['page']['fits']);
        $this->assertNotSame('', $view('steps', false, 'tickets.showKanban')['page']['fits']);
    }

    public function test_the_phone_app_link_goes_once_the_person_uses_it(): void
    {
        $progress = $this->createMock(OnboardingProgress::class);
        $progress->method('knowsApp')->willReturn(true);
        $ui = new UiState($this->db);

        $view = (new HelpGuide($ui, $progress, null, new PageChecklist($this->db, $ui, $progress)))->forPage(self::USER, 'dashboard.home', false, false);
        $this->assertSame([], $view['sections']['rows']);
    }

    public function test_hide_for_good_hides_only_getting_started(): void
    {
        $guide = $this->guide();
        $guide->saveState(true, 'hello');
        $guide->hideGettingStarted();

        $this->assertSame('1', $this->state(OnboardingProgress::STATE_HIDDEN));
        $this->assertSame('page', $this->state(HelpGuide::STATE_VIEW));

        // Without Getting started the guide always shows This page.
        $view = $this->guide(null)->forPage(self::USER, 'tickets.showKanban', false, false);
        $this->assertSame('page', $view['view']);
        $this->assertNull($view['gettingStarted']);
        $this->assertSame('todos', $view['page']['key']);
    }

    public function test_only_click_ticked_extras_can_be_ticked_from_the_page(): void
    {
        $guide = $this->guide();

        $this->assertTrue($guide->tickExtra('docs'));
        $this->assertSame('1', $this->state(OnboardingProgress::STATE_DONE.'docs'));
        $this->assertFalse($guide->tickExtra('community'), 'no longer an extra');
        $this->assertFalse($guide->tickExtra('todo'));
    }

    public function test_plugin_row_links_are_pages_anchors_or_web_addresses(): void
    {
        $this->assertSame('/my-week/show', HelpGuide::safeHref('/my-week/show'));
        $this->assertSame('#chat', HelpGuide::safeHref('#chat'));
        $this->assertSame('https://docs.leantime.io/', HelpGuide::safeHref('https://docs.leantime.io/'));
        $this->assertSame('', HelpGuide::safeHref('javascript:alert(1)'));
        $this->assertSame('', HelpGuide::safeHref(' JavaScript:alert(1)'));
        $this->assertSame('', HelpGuide::safeHref('//evil.example'));
        $this->assertSame('', HelpGuide::safeHref('data:text/html,x'));
        $this->assertSame('', HelpGuide::safeHref(['x']));
    }

    public function test_it_opens_by_itself_only_after_the_first_to_do(): void
    {
        $this->assertFalse(HelpGuide::shouldAutoOpen('dashboard.home', false, true, false), 'arrow closed, no to-do yet');
        $this->assertTrue(HelpGuide::shouldAutoOpen('dashboard.home', false, true, true));
        $this->assertFalse(HelpGuide::shouldAutoOpen('dashboard.home', true, true, true), 'only once');
    }

    public function test_closing_the_arrow_finishes_the_first_login(): void
    {
        $saves = true;
        $helper = $this->createMock(Helper::class);
        $helper->expects($this->exactly(2))->method('markFirstLoginComplete')->with(self::USER)->willReturnCallback(function () use (&$saves): bool {
            return $saves;
        });
        app()->instance(Helper::class, $helper);

        $this->assertTrue($this->guide()->finishCoach());
        $this->assertSame('1', $this->state(HelpGuide::STATE_COACH), 'the arrow never shows again');

        $saves = false;
        $this->assertFalse($this->guide()->finishCoach(), 'not saved');
    }

    public function test_language_keys_are_translated_and_plain_text_is_kept(): void
    {
        $this->assertSame(__('help.guide.todos.title'), HelpGuide::text('help.guide.todos.title'));
        $this->assertSame('Ask a question', HelpGuide::text('Ask a question'));
        $this->assertSame('', HelpGuide::text(null));
    }

    public function test_the_guide_waits_closed_while_the_first_to_do_arrow_shows(): void
    {
        // A new account on its first visit to My Work, no to-do of its own yet.
        $first = $this->guide('steps', false)->forPage(self::USER, 'dashboard.home', true, false);
        $this->assertTrue($first['coach'], 'only the arrow on the +');
        $this->assertFalse($first['open'], 'the guide waits closed');
        $this->assertFalse($first['autoOpen']);
        $this->assertTrue($first['openAfterTodo'], 'it opens once the first to-do is saved');

        // Once it opened (or was opened), it never opens by itself again.
        $this->guide('steps', false)->saveState(false, 'page');
        $again = $this->guide('steps', false)->forPage(self::USER, 'dashboard.home', true, false);
        $this->assertFalse($again['openAfterTodo']);
    }

    public function test_how_it_fits_shows_in_full_only_the_first_time_on_a_page(): void
    {
        $guide = $this->guide();
        $this->assertTrue($guide->forPage(self::USER, 'tickets.showKanban', false, false)['fitsOpen']);

        $guide->markSeen('todos');
        $this->assertFalse($guide->forPage(self::USER, 'tickets.showKanban', false, false)['fitsOpen']);
    }

    /**
     * "Show me" points at the step's target: every built-in step needs one.
     */
    public function test_every_built_in_step_has_a_target(): void
    {
        foreach ($this->guide()->pages() as $key => $page) {
            foreach ((array) ($page['items'] ?? []) as $item) {
                $raw = $item['target'] ?? [];
                $raw = is_array($raw) && ! isset($raw['selector']) ? $raw : [$raw];
                $targets = array_filter($raw, fn ($t): bool => is_array($t) ? trim((string) ($t['selector'] ?? '')) !== '' : (is_string($t) && trim($t) !== ''));
                $source = is_string($item['source'] ?? null) ? trim($item['source']) : '';
                $this->assertTrue($targets !== [], $key.': "'.$item['title'].'" has no target');
                if ($targets !== []) {
                    $this->assertNotEmpty($item['point'] ?? '', $key.': "'.$item['title'].'" has a target but no words for the arrow');
                }
            }
        }
    }

    public function test_plan_two_to_dos_asks_for_one_more_when_there_is_only_one(): void
    {
        $open = [['id' => 1]];
        $tickets = $this->createMock(TicketRepository::class);
        $tickets->method('getAllBySearchCriteria')->willReturnCallback(function () use (&$open): bool|array {
            return $open;
        });
        app()->instance(TicketRepository::class, $tickets);

        $one = $this->guide()->forPage(self::USER, 'dashboard.home', false, false)['page']['items'][1];
        $this->assertSame(__('help.guide.steps.plan_text_one'), $one['text']);

        $open[] = ['id' => 2];
        $two = $this->guide()->forPage(self::USER, 'dashboard.home', false, false)['page']['items'][1];
        $this->assertSame(__('help.guide.steps.plan_text_calendar'), $two['text']);
    }

    /**
     * With nothing to drag yet, "Show me" on a drag step points at the add button (the page
     * switches on the client; here: every drag step names where to point instead).
     */
    public function test_drag_steps_point_at_the_add_button_when_there_is_nothing_to_drag(): void
    {
        $found = 0;
        foreach ($this->guide()->pages() as $key => $page) {
            foreach ((array) ($page['items'] ?? []) as $item) {
                if (empty($item['source'])) {
                    continue;
                }
                $found++;
                $this->assertNotEmpty($item['empty']['target'] ?? '', $key.': drag step "'.$item['title'].'" has no add button to point at');
                $this->assertNotEmpty($item['empty']['point'] ?? '', $key.': drag step "'.$item['title'].'" has no words for the empty case');
            }
        }
        $this->assertSame(2, $found, 'Plan two to-dos and Move one along');

        $todos = $this->guide()->forPage(self::USER, 'tickets.showKanban', false, false)['page']['items'][1];
        $this->assertStringContainsString('.ticketBox', $todos['farTarget'], 'a phone shows one column: open the card');
        $this->assertSame(__('help.guide.todos.move_point_far'), $todos['farPoint']);
        [$status, $add] = explode('||', $todos['emptyTarget']);
        $this->assertStringContainsString('.ticketTable .statusDropdown', $status, 'Table: a to-do\'s status');
        $this->assertStringContainsString('.listStyleTable .statusDropdown', $status, 'List: a to-do\'s status');
        $this->assertSame('.lt-tabs-actions .btn-group.pull-left', $add, 'no to-do at all: New');
        $this->assertSame(__('help.guide.todos.move_point_status').'||', $todos['emptyPoints']);
        $this->assertSame(__('help.guide.todos.move_point_empty'), $todos['emptyPoint']);

        // One selector, as a plugin may pass it.
        EventDispatcher::add_filter_listener(HelpGuide::HOOK_CONTEXT.'.pages', function (array $pages): array {
            $pages['planner'] = ['key' => 'planner', 'routes' => ['myWeek.show'], 'title' => 'Planner', 'items' => [
                ['title' => 'Plan', 'check' => 'planner.x', 'source' => '.a', 'target' => '.b', 'point' => 'Drag', 'empty' => ['target' => '.add', 'point' => 'Add one']],
            ]];

            return $pages;
        });
        $plugin = $this->guide()->forPage(self::USER, 'myWeek.show', false, false)['page']['items'][0];
        $this->assertSame(['.add', 'Add one', ''], [$plugin['emptyTarget'], $plugin['emptyPoint'], $plugin['emptyPoints']]);
        $this->assertSame(['', ''], [$plugin['farTarget'], $plugin['farPoint']], 'optional');
    }
}

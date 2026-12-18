<?php

namespace Unit\app\Domain\Help\Services;

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\SQLiteConnection;
use Leantime\Core\Events\EventDispatcher;
use Leantime\Core\UI\UiState;
use Leantime\Domain\Help\Services\Helper;
use Leantime\Domain\Help\Services\HelpGuide;
use Leantime\Domain\Help\Services\OnboardingProgress;
use Leantime\Domain\Help\Services\PageChecklist;
use PDO;
use Unit\TestCase;

/**
 * The help guide: page entries and plugin hooks, page checklists, the dot, the arrow on My ToDos'
 * +, and opening by itself only once.
 */
class HelpGuideTest extends TestCase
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
        $this->db->getSchemaBuilder()->create('zp_settings', function (Blueprint $t) {
            $t->string('key', 175)->primary();
            $t->text('value')->nullable();
        });

        foreach (['zp_reactions' => ['userId', 'module', 'reaction'], 'zp_relationuserproject' => ['userId', 'projectId']] as $table => $columns) {
            $this->db->getSchemaBuilder()->create($table, function (Blueprint $t) use ($columns) {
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
     */
    private function guide(?string $stage = 'steps', bool $pluginModal = false, bool $todoDone = true, ?string $mode = 'full'): HelpGuide
    {
        $steps = ['todo' => $todoDone, 'plan' => $stage === 'extras', 'timer' => $stage === 'extras'];
        $progress = $this->createMock(OnboardingProgress::class);
        $progress->method('forUser')->willReturn($stage === null ? null : [
            'stage' => $stage,
            'steps' => $steps,
            'extras' => $stage === 'extras' ? ['app' => false, 'logicmodel' => true, 'community' => false, 'docs' => false] : [],
        ]);
        $progress->method('stepDone')->willReturnCallback(fn (string $key) => $steps[$key] ?? false);

        $helper = $this->createMock(Helper::class);
        $helper->method('hasHelperModalForRoute')->willReturn($pluginModal);

        $ui = new UiState($this->db);
        // Most tests look at the full guide; a person's mode is kept once it is set.
        if ($mode !== null && $ui->get(HelpGuide::STATE_MODE) === null) {
            $ui->set(HelpGuide::STATE_MODE, $mode);
        }

        return new HelpGuide($ui, $progress, $helper, null, new PageChecklist($this->db, $ui, $progress));
    }

    private function state(string $name): ?string
    {
        return (new UiState($this->db))->get($name);
    }

    public function test_core_pages_cover_the_starting_pages_minus_the_planner_plugin(): void
    {
        $pages = $this->guide()->pages();

        $this->assertSame(['goals', 'milestones', 'my-work', 'project-overview', 'projects', 'todos'], array_keys($pages));
        foreach ($pages as $page) {
            $this->assertLessThanOrEqual(3, count($page['items']), $page['key'].' has more than three rows');
            $this->assertNotEmpty($page['fits']);
            $this->assertNotEmpty($page['tour']['stops']);
        }
    }

    public function test_a_route_finds_its_page_and_tour(): void
    {
        $guide = $this->guide();
        $pages = $guide->pages();

        $this->assertSame('todos', HelpGuide::pageForRoute($pages, 'tickets.showKanban')['key']);
        $this->assertSame('todos', HelpGuide::pageForRoute($pages, 'tickets.showlist')['key']);
        $this->assertSame('milestones', HelpGuide::pageForRoute($pages, 'tickets.roadmap')['key']);
        $this->assertNull(HelpGuide::pageForRoute($pages, 'wiki.show'));

        $page = HelpGuide::pageForRoute($pages, 'dashboard.home');
        $tour = HelpGuide::tourForRoute($guide->tours($pages), $page, 'dashboard.home');
        $this->assertSame('my-work', $tour['key']);
        $this->assertCount(4, $tour['stops']);
        $this->assertNotNull($tour['closing']);
        $this->assertSame('.leftmenu a[href*="/timesheets/showMy"]', $tour['stops'][0]['attach'][0]['when']);
    }

    public function test_a_plugin_adds_a_page_entry_through_the_pages_filter(): void
    {
        EventDispatcher::add_filter_listener(HelpGuide::HOOK_CONTEXT.'.pages', function (array $pages) {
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
        $this->assertNull($view['tour']);
    }

    public function test_a_plugin_adds_a_tour_through_the_tours_filter(): void
    {
        EventDispatcher::add_filter_listener(HelpGuide::HOOK_CONTEXT.'.tours', function (array $tours) {
            $tours['planner'] = [
                'routes' => ['myweek.show'],
                'stops' => [['title' => 'Your week', 'text' => 'Drag to-dos onto days.', 'attach' => [['selector' => '.week', 'on' => 'top']]]],
            ];

            return $tours;
        });

        $view = $this->guide()->forPage(self::USER, 'myweek.show', false, true);

        $this->assertNull($view['page']);
        $this->assertSame('planner', $view['tour']['key']);
        $this->assertSame('.week', $view['tour']['stops'][0]['attach'][0]['selector']);
    }

    public function test_a_plugin_adds_rows_and_tabs_through_the_sections_filter(): void
    {
        EventDispatcher::add_filter_listener(HelpGuide::HOOK_CONTEXT.'.sections', fn () => [
            ['type' => 'row', 'key' => 'leo', 'label' => 'Ask Leo', 'event' => 'lt:copilot:open'],
            ['type' => 'tab', 'key' => 'leo', 'label' => 'Leo', 'view' => 'copilot::partials.guideTab', 'icon' => 'leo', 'wide' => true, 'hint' => 'Leo is Leantime\'s AI assistant.'],
            ['type' => 'tab', 'key' => 'notes', 'label' => 'Notes', 'view' => 'notes::guideTab', 'icon' => 'fa-x" onclick="y'],
            ['type' => 'row', 'key' => '', 'label' => 'No key, left out'],
            ['type' => 'tab', 'key' => 'noview', 'label' => 'No view, left out'],
        ]);

        $sections = $this->guide()->sections('dashboard.home', self::USER);

        $this->assertCount(1, $sections['rows']);
        $this->assertSame('lt:copilot:open', $sections['rows'][0]['event']);
        $this->assertCount(2, $sections['tabs']);
        $this->assertSame('copilot::partials.guideTab', $sections['tabs'][0]['view']);
        $this->assertSame('leo', $sections['tabs'][0]['icon']);
        $this->assertTrue($sections['tabs'][0]['wide']);
        $this->assertSame("Leo is Leantime's AI assistant.", $sections['tabs'][0]['hint']);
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
        $this->assertTrue(HelpGuide::showDot('todos', [], false));
        $this->assertFalse(HelpGuide::showDot('todos', [], true), 'not while open');
        $this->assertFalse(HelpGuide::showDot(null, [], false), 'not without an entry');

        $guide = $this->guide();
        $this->assertTrue($guide->forPage(self::USER, 'tickets.showKanban', false, false)['dot']);

        $this->assertTrue($guide->markSeen('todos'));
        $view = $this->guide()->forPage(self::USER, 'tickets.showKanban', false, false);
        $this->assertFalse($view['dot']);
        $this->assertFalse($view['pageIsNew']);
        $this->assertTrue($view['dot'] === false && $this->guide()->forPage(self::USER, 'tickets.roadmap', false, false)['dot']);
    }

    public function test_accounts_from_before_the_guide_get_the_quiet_guide(): void
    {
        $this->assertSame('full', HelpGuide::modeFor(null, true), 'a new account or teammate');
        $this->assertSame('quiet', HelpGuide::modeFor(null, false), 'an account that finished its first login');
        $this->assertSame('full', HelpGuide::modeFor('full', false), 'kept once set');
        $this->assertSame('quiet', HelpGuide::modeFor('quiet', true), 'kept once set');

        // No mode yet and the first login long done: quiet, and it is saved.
        $view = $this->guide('steps', false, false, null)->forPage(self::USER, 'dashboard.home', false, false);
        $this->assertSame('quiet', $view['mode']);
        $this->assertSame('quiet', $this->state(HelpGuide::STATE_MODE));
        $this->assertNull($view['gettingStarted'], 'no Getting started');
        $this->assertFalse($view['autoOpen']);
        $this->assertFalse($view['coach'], 'no first-to-do flag');
        $this->assertFalse($view['dot'], 'no dots');
        $this->assertNotNull($view['page'], 'the page guide is there once opened');
        $this->assertFalse($this->guide('steps', false, false, null)->forPage(self::USER, 'tickets.showKanban', false, false)['dot']);
    }

    public function test_a_new_account_keeps_the_full_guide_after_its_first_login(): void
    {
        $first = $this->guide('steps', false, false, null)->forPage(self::USER, 'dashboard.home', true, false);
        $this->assertSame('full', $first['mode']);
        $this->assertTrue($first['coach']);

        // First login done: still the full guide.
        $later = $this->guide('steps', false, true, null)->forPage(self::USER, 'tickets.showKanban', false, false);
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
        EventDispatcher::add_filter_listener(HelpGuide::HOOK_CONTEXT.'.sections', fn () => [
            ['type' => 'tab', 'key' => 'leo', 'label' => 'Leo', 'view' => 'copilot::partials.guideTab'],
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
        $this->assertSame([], $guide->seen());

        $guide->markSeen('todos');
        $guide->markSeen('todos');
        $this->assertSame(['todos'], $guide->seen());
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
        $this->assertSame('#yourToDoContainer .draggable-todo', $withPlanner['items'][1]['source'], 'and drags from a to-do');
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
        $this->db->getSchemaBuilder()->create('zp_tickets', function (Blueprint $t) {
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

        // Another project starts open again.
        session(['currentProject' => 5]);
        $other = $this->guide()->forPage(self::USER, 'tickets.showKanban', false, false)['page'];
        $this->assertFalse($other['items'][0]['done']);
    }

    public function test_a_page_with_every_item_done_shows_no_step(): void
    {
        EventDispatcher::add_filter_listener(HelpGuide::HOOK_CONTEXT.'.pages', function (array $pages) {
            $pages['planner'] = [
                'key' => 'planner',
                'routes' => ['myweek.show'],
                'title' => 'Weekly Planner',
                'items' => [
                    ['title' => 'Plan a day', 'done' => true],
                    ['title' => 'Plan a week', 'check' => fn (int $userId, ?int $projectId) => $userId === self::USER],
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
        $guide = $this->guide();

        $this->assertTrue($guide->tickItem('todos.views'));
        $this->assertSame('1', $this->state(PageChecklist::STATE_DONE.'todos.views'));
        $this->assertTrue($guide->tickItem('planner.tried'), 'a plugin item without a core check');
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

        $this->assertTrue($this->guide('steps', false, false)->forPage(self::USER, 'dashboard.home', true, false)['coach']);
        $this->assertFalse($this->guide('steps', false, true)->forPage(self::USER, 'dashboard.home', true, false)['coach']);
        $this->assertFalse($this->guide(null)->forPage(self::USER, 'dashboard.home', true, false)['coach'], 'existing users');
    }

    public function test_extras_open_outside_links_in_a_new_tab(): void
    {
        $page = $this->guide('extras')->forPage(self::USER, 'dashboard.home', false, false)['page'];
        $this->assertSame('extras', $page['mode'], 'My Work shows More to try once the three are done');
        $extras = $page['extras'];

        $byKey = array_column($extras, null, 'key');
        $this->assertTrue($byKey['app']['external']);
        $this->assertTrue($byKey['community']['external']);
        $this->assertTrue($byKey['docs']['external']);
        $this->assertFalse($byKey['logicmodel']['external']);
        $this->assertTrue($byKey['logicmodel']['done']);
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
        $this->assertFalse($guide->tickExtra('logicmodel'));
        $this->assertFalse($guide->tickExtra('todo'));
    }

    public function test_a_plugin_helper_modal_shows_on_this_page(): void
    {
        $this->assertTrue($this->guide('steps', true)->forPage(self::USER, 'wiki.show', false, false)['pageHelpModal']);
        $this->assertFalse($this->guide()->forPage(self::USER, 'wiki.show', false, false)['pageHelpModal']);
    }

    public function test_language_keys_are_translated_and_plain_text_is_kept(): void
    {
        $this->assertSame(__('help.guide.todos.title'), HelpGuide::text('help.guide.todos.title'));
        $this->assertSame('Ask Leo', HelpGuide::text('Ask Leo'));
        $this->assertSame('', HelpGuide::text(null));
    }

    public function test_the_guide_waits_closed_while_the_first_to_do_arrow_shows(): void
    {
        // A new account on its first visit to My Work, no to-do of its own yet.
        $first = $this->guide('steps', false, false)->forPage(self::USER, 'dashboard.home', true, false);
        $this->assertTrue($first['coach'], 'only the arrow on the +');
        $this->assertFalse($first['open'], 'the guide waits closed');
        $this->assertFalse($first['autoOpen']);
        $this->assertTrue($first['openAfterTodo'], 'it opens once the first to-do is saved');

        // Once it opened (or was opened), it never opens by itself again.
        $this->guide('steps', false, false)->saveState(false, 'page');
        $again = $this->guide('steps', false, false)->forPage(self::USER, 'dashboard.home', true, false);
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
     * "Show me" points at the step's target, or starts the page tour when there's nothing to point
     * at: every built-in step needs one of the two.
     */
    public function test_every_built_in_step_has_a_target_or_a_tour(): void
    {
        foreach ($this->guide()->pages() as $key => $page) {
            $hasTour = ! empty($page['tour']['stops']);
            foreach ((array) ($page['items'] ?? []) as $item) {
                $raw = $item['target'] ?? [];
                $raw = is_array($raw) && ! isset($raw['selector']) ? $raw : [$raw];
                $targets = array_filter($raw, fn ($t) => is_array($t) ? trim((string) ($t['selector'] ?? '')) !== '' : (is_string($t) && trim($t) !== ''));
                $source = is_string($item['source'] ?? null) ? trim($item['source']) : '';
                $this->assertTrue($targets !== [] || $hasTour, $key.': "'.$item['title'].'" has no target and the page has no tour');
                // A drag step needs both ends (or the tour to fall back on).
                if ($source !== '') {
                    $this->assertTrue($targets !== [] || $hasTour, $key.': drag step "'.$item['title'].'" has a source but nowhere to drop');
                }
                if ($targets !== []) {
                    $this->assertNotEmpty($item['point'] ?? '', $key.': "'.$item['title'].'" has a target but no words for the arrow');
                }
            }
        }
    }

    public function test_plan_two_to_dos_asks_for_one_more_when_there_is_only_one(): void
    {
        $this->db->getSchemaBuilder()->create('zp_tickets', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('projectId')->nullable();
            $t->integer('editorId')->nullable();
            $t->string('type')->nullable();
            $t->integer('status')->nullable();
            $t->integer('milestoneid')->nullable();
        });
        $this->db->table('zp_tickets')->insert(['projectId' => 1, 'editorId' => self::USER, 'type' => 'task', 'status' => 3]);

        $one = $this->guide()->forPage(self::USER, 'dashboard.home', false, false)['page']['items'][1];
        $this->assertSame(__('help.guide.steps.plan_text_one'), $one['text']);

        $this->db->table('zp_tickets')->insert(['projectId' => 1, 'editorId' => self::USER, 'type' => 'task', 'status' => 4]);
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
        $this->assertSame('.lt-tabs-actions .btn-group.pull-left', $todos['emptyTarget']);
        $this->assertSame(__('help.guide.todos.move_point_empty'), $todos['emptyPoint']);
    }
}

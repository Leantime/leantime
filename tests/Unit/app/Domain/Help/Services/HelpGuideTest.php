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
use PDO;
use Unit\TestCase;

/**
 * The help guide: page entries and plugin hooks, the dot, and opening by itself only once.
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

        session(['userdata.id' => self::USER]);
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
    private function guide(?string $stage = 'steps', bool $pluginModal = false): HelpGuide
    {
        $progress = $this->createMock(OnboardingProgress::class);
        $progress->method('forUser')->willReturn($stage === null ? null : [
            'stage' => $stage,
            'steps' => ['todo' => true, 'plan' => $stage === 'extras', 'timer' => $stage === 'extras'],
            'extras' => $stage === 'extras' ? ['app' => false, 'logicmodel' => true, 'community' => false, 'docs' => false] : [],
        ]);

        $helper = $this->createMock(Helper::class);
        $helper->method('hasHelperModalForRoute')->willReturn($pluginModal);

        return new HelpGuide(new UiState($this->db), $progress, $helper);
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
            ['type' => 'tab', 'key' => 'leo', 'label' => 'Leo', 'view' => 'copilot::partials.guideTab'],
            ['type' => 'row', 'key' => '', 'label' => 'No key, left out'],
            ['type' => 'tab', 'key' => 'noview', 'label' => 'No view, left out'],
        ]);

        $sections = $this->guide()->sections('dashboard.home', self::USER);

        $this->assertCount(1, $sections['rows']);
        $this->assertSame('lt:copilot:open', $sections['rows'][0]['event']);
        $this->assertCount(1, $sections['tabs']);
        $this->assertSame('copilot::partials.guideTab', $sections['tabs'][0]['view']);
    }

    public function test_it_opens_by_itself_once_on_my_work_for_someone_new(): void
    {
        $this->assertTrue(HelpGuide::shouldAutoOpen('dashboard.home', false, false, true));
        $this->assertFalse(HelpGuide::shouldAutoOpen('dashboard.home', true, false, true), 'only once');
        $this->assertFalse(HelpGuide::shouldAutoOpen('dashboard.home', false, true, true), 'not under the first-login pop-up');
        $this->assertFalse(HelpGuide::shouldAutoOpen('dashboard.home', false, false, false), 'not for existing users');
        $this->assertFalse(HelpGuide::shouldAutoOpen('tickets.showKanban', false, false, true), 'only on My Work');

        $first = $this->guide()->forPage(self::USER, 'dashboard.home', false, false);
        $this->assertTrue($first['autoOpen']);
        $this->assertTrue($first['open']);
        $this->assertSame('hello', $first['view']);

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

    public function test_getting_started_names_the_weekly_planner_only_when_it_is_on(): void
    {
        $withPlanner = $this->guide()->forPage(self::USER, 'dashboard.home', false, true)['gettingStarted'];
        $this->assertSame('plan', $withPlanner['next']);
        $this->assertSame(1, $withPlanner['done']);
        $this->assertStringEndsWith('/my-week/show', $withPlanner['steps'][1]['href']);
        $this->assertSame(__('help.guide.steps.plan_hint_planner'), $withPlanner['steps'][1]['hint']);

        $without = $this->guide()->forPage(self::USER, 'dashboard.home', false, false)['gettingStarted'];
        $this->assertSame(__('help.guide.steps.plan_hint_calendar'), $without['steps'][1]['hint']);
        $this->assertStringEndsWith('/dashboard/home', $without['steps'][1]['href']);
    }

    public function test_extras_open_outside_links_in_a_new_tab(): void
    {
        $extras = $this->guide('extras')->forPage(self::USER, 'dashboard.home', false, false)['gettingStarted']['extras'];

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
        $guide->saveState(true, 'steps');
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
}

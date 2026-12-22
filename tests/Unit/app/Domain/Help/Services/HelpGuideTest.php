<?php

namespace Unit\app\Domain\Help\Services;

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\SQLiteConnection;
use Leantime\Core\Events\EventDispatcher;
use Leantime\Core\UI\UiState;
use Leantime\Domain\Help\Services\HelpGuide;
use Leantime\Domain\Setting\Repositories\Setting;
use PDO;
use Unit\TestCase;

/**
 * The help guide's page entries, plugin hooks and saved state.
 */
class HelpGuideTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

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

    private function guide(): HelpGuide
    {
        return new HelpGuide(new UiState($this->db));
    }

    private function state(string $name): ?string
    {
        return (new UiState($this->db))->get($name);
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

    public function test_a_plugin_adds_rows_and_tabs_through_the_sections_filter(): void
    {
        EventDispatcher::add_filter_listener(HelpGuide::HOOK_CONTEXT.'.sections', fn () => [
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
        $this->assertTrue($two->markSeen('Weekly-Planner'));

        $this->assertSame('1', $this->state(HelpGuide::STATE_SEEN.'todos'));
        $this->assertSame('1', $this->state(HelpGuide::STATE_SEEN.'weekly-planner'), 'saved in small letters');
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
        $saved = [];
        app()->instance(Setting::class, $this->make(Setting::class, [
            'saveSetting' => function (string $key, mixed $value) use (&$saved): bool {
                $saved[$key] = $value;

                return true;
            },
        ]));

        $this->assertTrue($this->guide()->finishCoach());
        $this->assertSame('1', $this->state(HelpGuide::STATE_COACH), 'the arrow never shows again');
        $this->assertSame(['user.'.self::USER.'.firstLoginCompleted' => true], $saved);
    }

    public function test_language_keys_are_translated_and_plain_text_is_kept(): void
    {
        $this->assertSame(__('help.guide.todos.title'), HelpGuide::text('help.guide.todos.title'));
        $this->assertSame('Ask a question', HelpGuide::text('Ask a question'));
        $this->assertSame('', HelpGuide::text(null));
    }

    public function test_every_built_in_step_has_a_target(): void
    {
        foreach ($this->guide()->pages() as $key => $page) {
            foreach ((array) ($page['items'] ?? []) as $item) {
                $raw = $item['target'] ?? [];
                $raw = is_array($raw) && ! isset($raw['selector']) ? $raw : [$raw];
                $targets = array_filter($raw, fn ($t) => is_array($t) ? trim((string) ($t['selector'] ?? '')) !== '' : (is_string($t) && trim($t) !== ''));
                $source = is_string($item['source'] ?? null) ? trim($item['source']) : '';
                $this->assertTrue($targets !== [], $key.': "'.$item['title'].'" has no target');
                if ($targets !== []) {
                    $this->assertNotEmpty($item['point'] ?? '', $key.': "'.$item['title'].'" has a target but no words for the arrow');
                }
            }
        }
    }

    public function test_a_plugin_adds_a_page_entry_through_the_pages_filter(): void
    {
        EventDispatcher::add_filter_listener(HelpGuide::HOOK_CONTEXT.'.pages', function (array $pages) {
            $pages['weekly-planner'] = ['key' => 'weekly-planner', 'routes' => ['myWeek.show'], 'title' => 'Weekly Planner', 'items' => []];

            return $pages;
        });

        $this->assertSame('Weekly Planner', HelpGuide::pageForRoute($this->guide()->pages(), 'myweek.show')['title']);
    }

    public function test_it_opens_by_itself_once_on_my_work_for_someone_new(): void
    {
        $this->assertTrue(HelpGuide::shouldAutoOpen('dashboard.home', false, true));
        $this->assertFalse(HelpGuide::shouldAutoOpen('dashboard.home', true, true), 'only once');
        $this->assertFalse(HelpGuide::shouldAutoOpen('dashboard.home', false, false), 'not for existing users');
        $this->assertFalse(HelpGuide::shouldAutoOpen('tickets.showKanban', false, true), 'only on My Work');
    }

    public function test_the_dot_shows_until_the_guide_is_opened_on_that_page(): void
    {
        $this->assertTrue(HelpGuide::showDot(true, false, false));
        $this->assertFalse(HelpGuide::showDot(true, false, true), 'not while open');
        $this->assertFalse(HelpGuide::showDot(true, true, false), 'not once seen');
        $this->assertFalse(HelpGuide::showDot(false, false, false), 'not without an entry');
    }

    public function test_accounts_from_before_the_guide_get_the_quiet_guide(): void
    {
        $this->assertSame('full', HelpGuide::modeFor(null, true), 'a new account or teammate');
        $this->assertSame('quiet', HelpGuide::modeFor(null, false), 'an account that finished its first login');
        $this->assertSame('full', HelpGuide::modeFor('full', false), 'kept once set');
        $this->assertSame('quiet', HelpGuide::modeFor('quiet', true), 'kept once set');
    }

    public function test_the_guide_comes_first_while_steps_are_left_then_the_last_tab(): void
    {
        $this->assertTrue(HelpGuide::isTabView('tab-leo'));
        $this->assertFalse(HelpGuide::isTabView('tab-'));
        $this->assertFalse(HelpGuide::isTabView('tab-leo<b>'));

        $this->assertSame('page', HelpGuide::viewFor('tab-leo', ['tab-leo'], true), 'steps left: the guide');
        $this->assertSame('tab-leo', HelpGuide::viewFor('tab-leo', ['tab-leo'], false), 'no steps left: last used');
        $this->assertSame('page', HelpGuide::viewFor('tab-leo', [], false), 'the tab is gone');
    }

    public function test_the_open_state_and_the_view_are_saved(): void
    {
        $this->assertTrue($this->guide()->saveState(true, 'tab-leo'));
        $this->assertSame('1', $this->state(HelpGuide::STATE_OPEN));
        $this->assertSame('tab-leo', $this->state(HelpGuide::STATE_VIEW));
        $this->assertSame('1', $this->state(HelpGuide::STATE_AUTO_OPENED), 'it never opens by itself after that');

        $this->guide()->saveState(false, 'tab-<x>');
        $this->assertSame('0', $this->state(HelpGuide::STATE_OPEN));
        $this->assertSame('tab-leo', $this->state(HelpGuide::STATE_VIEW), 'odd views are not saved');
    }

    public function test_the_arrow_shows_on_a_new_accounts_first_my_work_until_closed(): void
    {
        $this->assertTrue(HelpGuide::showCoach('dashboard.home', true, false, false));
        $this->assertFalse(HelpGuide::showCoach('tickets.showKanban', true, false, false), 'only on My Work');
        $this->assertFalse(HelpGuide::showCoach('dashboard.home', false, false, false), 'first login finished');
        $this->assertFalse(HelpGuide::showCoach('dashboard.home', true, true, false), 'closed before');
        $this->assertFalse(HelpGuide::showCoach('dashboard.home', true, false, true), 'already has a to-do');
    }

    public function test_a_drag_step_names_what_to_point_at_when_nothing_can_be_dragged(): void
    {
        $found = 0;
        foreach ($this->guide()->pages() as $key => $page) {
            foreach ($page['items'] as $item) {
                if (empty($item['source'])) {
                    continue;
                }
                $found++;
                foreach (['empty', 'far'] as $case) {
                    $this->assertNotEmpty($item[$case]['target'] ?? '', $key.': '.$case);
                    $this->assertNotEmpty($item[$case]['point'] ?? '', $key.': '.$case);
                }
            }
        }
        $this->assertSame(2, $found, 'Plan two to-dos and Move one along');
    }
}

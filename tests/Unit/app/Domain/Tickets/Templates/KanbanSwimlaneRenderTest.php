<?php

namespace Unit\app\Domain\Tickets\Templates;

use DOMDocument;
use DOMXPath;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\SQLiteConnection;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Plugins\Plugins;
use Leantime\Core\UI\UiState;
use PDO;
use Unit\TestCase;

final class KanbanSwimlaneRenderTest extends TestCase
{
    private SQLiteConnection $db;

    protected function setUp(): void
    {
        parent::setUp();
        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }
        $plugins = $this->createMock(Plugins::class);
        $plugins->method('getEnabledPluginPaths')->willReturn([]);
        app()->instance(Plugins::class, $plugins);
        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('currentUserCan')->willReturn(false);
        app()->instance(PermissionService::class, $permissions);
        session(['userdata.id' => 7]);
        app()->instance(Gate::class, app(Gate::class)->forUser((object) ['id' => 7]));

        $this->db = new SQLiteConnection(new PDO('sqlite::memory:'));
        $this->db->getSchemaBuilder()->create('zp_settings', function ($table): void {
            $table->string('key', 175)->primary();
            $table->text('value')->nullable();
        });
    }

    public function test_saved_collapse_survives_a_new_request_and_can_be_reopened(): void
    {
        (new UiState($this->db))->set('swimlane_milestoneid_launch', 'closed');
        $html = $this->renderBoard();
        $this->assertStringContainsString('data-expanded="false" id="swimlane-row-launch"', $html);
        $this->assertStringContainsString('kanban-swimlane-content collapsed', $html);
        $this->assertStringContainsString('aria-expanded="false"', $html);

        (new UiState($this->db))->set('swimlane_milestoneid_launch', 'open');
        $html = $this->renderBoard();
        $this->assertStringContainsString('data-expanded="true" id="swimlane-row-launch"', $html);
        $this->assertStringNotContainsString('kanban-swimlane-content collapsed', $html);
    }

    public function test_new_user_does_not_inherit_another_users_collapse(): void
    {
        (new UiState($this->db))->set('swimlane_milestoneid_launch', 'closed');
        session(['userdata.id' => 8]);
        $this->assertStringContainsString('data-expanded="true" id="swimlane-row-launch"', $this->renderBoard());
    }

    public function test_a_fold_saved_for_another_grouping_does_not_fold_this_lane(): void
    {
        // Lanes of different groupings can share an id (user 2, sprint 2, milestone 2).
        (new UiState($this->db))->set('swimlane_editorId_launch', 'closed');
        (new UiState($this->db))->set('swimlane_launch', 'closed');

        $this->assertStringContainsString('data-expanded="true" id="swimlane-row-launch"', $this->renderBoard());
    }

    public function test_the_lane_carries_the_value_a_dropped_card_saves(): void
    {
        $this->assertStringContainsString('id="kanboard-launch" data-lane-value="12"', $this->renderBoard());
    }

    /** @dataProvider alerts */
    public function test_board_renders_the_breakdown_alert(string $alert, string $label): void
    {
        $this->assertStringContainsString($label, $this->renderBoard($alert));
    }

    public static function alerts(): array
    {
        return [
            ['overdue', 'Overdue - Past due date'],
            ['dueSoon', 'Due Soon - Within 3 days'],
            ['stale', 'Stale - No activity for 14+ days'],
        ];
    }

    public function test_a_lane_without_an_alert_does_not_render_an_indicator(): void
    {
        $dom = new DOMDocument;
        @$dom->loadHTML($this->renderBoard());
        $this->assertSame(0, (new DOMXPath($dom))->query('//span[contains(@class, "swimlane-time-indicator")]')->length);
    }

    /**
     * With hundreds of cards the menus were most of the page. core/chips.js fills a menu when it opens.
     */
    public function test_the_board_prints_each_menu_once(): void
    {
        $html = $this->renderBoard(cards: 30);

        $this->assertSame(30, substr_count($html, 'data-lt-chip-menu="milestone"'));
        foreach (['milestone', 'priority', 'user'] as $menu) {
            $this->assertSame(1, substr_count($html, 'data-lt-chip-choices="'.$menu.'"'), $menu);
        }
    }

    /** A milestone's own menu can't offer the milestone itself. */
    public function test_a_milestone_card_prints_its_own_milestone_menu(): void
    {
        $milestones = [(object) ['id' => 1, 'headline' => 'Launch', 'tags' => '#1b75bb'], (object) ['id' => 2, 'headline' => 'Opening', 'tags' => '#1b75bb']];
        $card = fn (int $id, string $type): array => ['type' => $type] + $this->card($id);
        $lanes = [['id' => 'launch', 'label' => 'Launch', 'value' => '12', 'laneValue' => '12', 'items' => [$card(1, 'milestone'), $card(7, 'task'), $card(8, 'task')]]];

        $html = $this->renderBoard(variables: ['milestones' => $milestones, 'allTickets' => $lanes]);

        $this->assertSame(2, substr_count($html, 'data-lt-chip-menu="milestone"'));
        $this->assertSame(1, substr_count($html, 'data-label="Launch"'), 'In the shared menu, not in the milestone\'s own.');
        $this->assertSame(2, substr_count($html, 'data-label="Opening"'));
    }

    public function test_a_long_column_starts_with_its_first_cards_and_a_button_for_the_rest(): void
    {
        $html = $this->renderBoard(cards: 60, variables: ['moreCardsUrl' => 'http://localhost/hx/tickets/kanbanCards/more?groupBy=milestoneid', 'kanbanViewProjectId' => 7]);

        $this->assertSame(20, substr_count($html, 'id="ticket_'));
        $this->assertStringContainsString('data-lt-more-cards="40"', $html);
        $this->assertStringContainsString('hx-post="http://localhost/hx/tickets/kanbanCards/more?groupBy=milestoneid"', $html);
        $this->assertStringContainsString(e('{"projectId":7,"sprint":"","lane":"12","column":"1"}'), $html);
    }

    public function test_a_refresh_shows_as_many_cards_as_the_column_had(): void
    {
        $html = $this->renderBoard(cards: 60, variables: ['moreCardsUrl' => 'http://localhost/more', 'kanbanViewProjectId' => 7, 'cardsShownBefore' => ['12' => [1 => 50]]]);

        $this->assertSame(50, substr_count($html, 'id="ticket_'));
        $this->assertStringContainsString('data-lt-more-cards="10"', $html);
        $this->assertStringContainsString('data-lt-cards-added', $html, 'the next refresh keeps them too');
    }

    public function test_a_board_that_cannot_load_more_shows_every_card(): void
    {
        $html = $this->renderBoard(cards: 60);

        $this->assertSame(60, substr_count($html, 'id="ticket_'));
        $this->assertStringNotContainsString('data-lt-more-cards', $html);
    }

    /**
     * kanban.css gives the first columns their final width with this, while the rest still loads.
     */
    public function test_the_header_and_each_lane_say_how_many_columns_will_come(): void
    {
        $columns = [1 => ['name' => 'New', 'class' => ''], 2 => ['name' => 'Blocked', 'class' => ''], 0 => ['name' => 'Done', 'class' => '']];

        $html = $this->renderBoard(variables: ['allKanbanColumns' => $columns]);

        $this->assertSame(2, substr_count($html, '--board-columns: 3'));
    }

    private function renderBoard(?string $alert = null, int $cards = 0, array $variables = []): string
    {
        // Exercise the actual board and components; unrelated navigation/layout is a stand-in.
        $dir = sys_get_temp_dir().'/lt-swimlane-render-'.getmypid();
        if (! is_dir($dir.'/submodules')) {
            mkdir($dir.'/submodules', 0777, true);
        }
        file_put_contents($dir.'/layout.blade.php', '@yield("content")');
        file_put_contents($dir.'/submodules/ticketHeader.blade.php', '');
        file_put_contents($dir.'/submodules/ticketBoardTabs.blade.php', '');
        app('view')->addNamespace('swimlanetest', $dir);
        app('view')->prependNamespace('tickets', $dir);
        app()->instance(UiState::class, new UiState($this->db));
        $globals = ['tpl' => new class
        {
            public function __call(string $name, array $arguments): string
            {
                return '';
            }
        }];
        app('view')->share($globals);

        return view('tickets::showKanban', $globals + $variables + [
            'onTheClock' => false,
            'milestones' => [],
            'priorities' => [],
            'users' => [],
            'layout' => 'swimlanetest::layout',
            'ticketTypeIcons' => [],
            'allTickets' => [['id' => 'launch', 'label' => 'Launch', 'value' => '12', 'laneValue' => '12', 'items' => array_map($this->card(...), $cards > 0 ? range(1, $cards) : [])]],
            'allKanbanColumns' => [1 => ['name' => 'New', 'class' => 'label-info']],
            'searchCriteria' => ['groupBy' => 'milestoneid'],
            'statusBreakdown' => ['launch' => ['statusCounts' => [1 => 0], 'totalCount' => 0, 'timeAlert' => $alert]],
        ])->render();
    }

    /** @return array<string, mixed> */
    private function card(int $id): array
    {
        return [
            'id' => $id, 'status' => 1, 'type' => 'task', 'headline' => 'To-do '.$id, 'priority' => '', 'dependingTicketId' => 0,
            'description' => '', 'dateToFinish' => '0000-00-00 00:00:00', 'milestoneid' => 0, 'storypoints' => '', 'editorId' => '',
            'commentCount' => 0, 'subtaskCount' => 0, 'tags' => '', 'projectId' => 7,
        ];
    }
}

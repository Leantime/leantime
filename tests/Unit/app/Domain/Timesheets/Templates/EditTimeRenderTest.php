<?php

namespace Unit\app\Domain\Timesheets\Templates;

use Illuminate\Contracts\Auth\Access\Gate;
use Leantime\Core\Plugins\Plugins;
use Leantime\Core\UI\Template;
use Unit\TestCase;

/** The to-do picker has no blank option, so an entry whose to-do isn't listed moves to the first one on save. */
final class EditTimeRenderTest extends TestCase
{
    /** Render the form without a plugin or permissions database. */
    protected function setUp(): void
    {
        parent::setUp();

        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }

        $plugins = $this->createStub(Plugins::class);
        $plugins->method('getEnabledPluginPaths')->willReturn([]);
        app()->instance(Plugins::class, $plugins);

        app()->instance(Gate::class, $this->createStub(Gate::class));
        app('view')->share('tpl', $this->createStub(Template::class));
        $_GET['id'] = 7;
    }

    protected function tearDown(): void
    {
        unset($_GET['id']);

        parent::tearDown();
    }

    public function test_a_general_work_entry_stays_general_work_on_save(): void
    {
        $this->assertStringContainsString('<option value="-1" selected="selected">', $this->renderForTicket(-1));
    }

    public function test_an_entry_on_a_to_do_does_not_offer_general_work(): void
    {
        $this->assertStringNotContainsString('value="-1"', $this->renderForTicket(3));
    }

    public function test_only_a_list_with_more_to_dos_searches_on_the_server(): void
    {
        $this->assertStringNotContainsString('data-lt-search-url', $this->renderForTicket(3));

        $long = $this->renderForTicket(3, more: true);
        $this->assertStringContainsString('/hx/timesheets/ticketChoices/entry?projectId=2"', $long);
        $this->assertStringContainsString('<option value="more" class="lt-more-options" disabled>', $long);
    }

    public function test_the_card_and_the_rows_show_what_the_entry_belongs_to(): void
    {
        $html = $this->renderForTicket(3);

        $this->assertMatchesRegularExpression('/value="3"\s+selected[^>]*>\s*Write the release notes/', $html);
        $this->assertMatchesRegularExpression('/<option value="5"\s+selected[^>]*>Riverside/', $html, 'the client of the project');
        $this->assertMatchesRegularExpression('/<option value="2" data-client-id="5"\s+selected/', $html);
        $this->assertMatchesRegularExpression('/<option value="-1" selected="selected">General</', $this->renderForTicket(-1));
    }

    public function test_it_is_built_from_the_same_parts_as_the_todo_window(): void
    {
        $html = $this->renderForTicket(3);

        foreach (['lt-modal-header--band', 'lt-detail-body', 'lt-detail-side', 'lt-detail-foot'] as $part) {
            $this->assertStringContainsString($part, $html);
        }
        foreach (['hours', 'datepicker', 'description', 'tickets'] as $field) {
            $this->assertMatchesRegularExpression('/<label(?=[^>]*for="'.$field.'")/', $html);
        }
    }

    /** One click opens the list: the card is the list itself, not a part that folds out first. */
    public function test_the_to_do_is_one_dropdown_that_looks_like_a_card(): void
    {
        $html = $this->renderForTicket(3);

        $this->assertMatchesRegularExpression('/<div class="lt-select-card"><span class="lt-list-item-tile[^"]*"><i class="fa fa-thumbtack" aria-hidden="true"><\/i><\/span>\s*<select(?=[^>]*name="tickets")(?=[^>]*data-lt-select="true")/', $html);
        $this->assertSame(1, substr_count($html, 'class="lt-select-card"'), 'the other lists keep their look');
        $this->assertSame(1, substr_count($html, 'lt-select-card-list'), 'its open list has its own look too');
        $this->assertStringNotContainsString('<details', $html);
    }

    public function test_billing_is_only_for_people_who_manage_timesheets(): void
    {
        $this->assertStringNotContainsString('name="paid"', $this->renderForTicket(3));

        $gate = $this->createStub(Gate::class);
        $gate->method('check')->willReturn(true);
        app()->instance(Gate::class, $gate);
        $html = $this->renderForTicket(3);

        foreach (['invoicedEmpl', 'invoicedComp', 'paid'] as $field) {
            $this->assertMatchesRegularExpression('/<input(?=[^>]*name="'.$field.'")(?=[^>]*value="on")/', $html);
            $this->assertStringContainsString('name="'.$field.'Date"', $html);
        }
    }

    private function renderForTicket(int $ticketId, bool $more = false): string
    {
        return view('timesheets::editTime', [
            'allClients' => [['id' => 5, 'name' => 'Riverside'], ['id' => 6, 'name' => 'Northside']],
            'allProjects' => [['id' => 2, 'name' => 'Reading', 'clientId' => 5]],
            'searchTickets' => $more,
            'ticketChoices' => ['choices' => [(object) ['id' => 3, 'projectId' => 2, 'headline' => 'Write the release notes']], 'more' => $more],
            'kind' => ['GENERAL_BILLABLE' => 'label.general_billable'],
            'values' => [
                'id' => 7,
                'project' => $ticketId === 3 ? 2 : null,
                'ticket' => $ticketId,
                'kind' => 'GENERAL_BILLABLE',
                'date' => '2026-12-18 00:00:00',
                'hours' => 1.5,
                'description' => '',
                'invoicedEmplDate' => '2026-12-18 00:00:00',
                'invoicedCompDate' => '2026-12-18 00:00:00',
                'paidDate' => '2026-12-18 00:00:00',
            ],
        ])->render();
    }
}

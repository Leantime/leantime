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
        $this->assertStringContainsString('/hx/timesheets/ticketChoices/entry"', $long);
        $this->assertStringContainsString('<option value="more" class="lt-more-options" disabled>', $long);
    }

    private function renderForTicket(int $ticketId, bool $more = false): string
    {
        return view('timesheets::editTime', [
            'allClients' => [],
            'allProjects' => [],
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
            ],
        ])->render();
    }
}

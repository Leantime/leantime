<?php

namespace Unit\app\Domain\Timesheets\Templates;

use Carbon\CarbonImmutable;
use Carbon\FactoryImmutable;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Contracts\Auth\Access\Gate;
use Leantime\Core\Plugins\Plugins;
use Leantime\Core\Support\CarbonMacros;
use Leantime\Core\Support\DateTimeHelper;
use Leantime\Core\UI\Template;
use Unit\TestCase;

/** The All Timesheets CSV should use the displayed date even when the UTC day differs. */
class ShowAllRenderTest extends TestCase
{
    /** Render the table without a plugin or permissions database. */
    protected function setUp(): void
    {
        parent::setUp();

        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }

        $plugins = $this->createStub(Plugins::class);
        $plugins->method('getEnabledPluginPaths')->willReturn([]);
        app()->instance(Plugins::class, $plugins);

        $gate = $this->createStub(Gate::class);
        $gate->method('check')->willReturn(true);
        app()->instance(Gate::class, $gate);
        app('view')->share('tpl', $this->createStub(Template::class));
    }

    /** Local midnight in Kolkata falls on the previous UTC day. */
    public function test_the_work_date_exports_as_the_date_the_table_shows(): void
    {
        session(['usersettings.timezone' => 'Asia/Kolkata']);
        app()->forgetInstance(DateTimeHelper::class);

        // Localization registers the user's date macros on the shared Carbon factory.
        $factory = FactoryImmutable::getDefaultInstance();
        $settings = $factory->getSettings();
        try {
            CarbonImmutable::mixin(new CarbonMacros('Asia/Kolkata', 'en-US', 'm/d/Y', 'h:i A'));
            $html = $this->renderWithEntry('2026-12-18 18:30:00');
        } finally {
            $factory->setSettings($settings);
        }

        $dom = new DOMDocument;
        $dom->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $cell = (new DOMXPath($dom))->query('//td[@data-order="2026-12-18 18:30:00"]')->item(0);
        $this->assertInstanceOf(DOMElement::class, $cell);
        $this->assertSame('12/19/2026', trim($cell->textContent));
        $this->assertSame('12/19/2026', $cell->getAttribute('data-export'));
    }

    /** Render one stored work date with the standard blank layout. */
    private function renderWithEntry(string $workDate): string
    {
        return view('timesheets::showAll', [
            'layout' => 'global::layouts.blank',
            'employeeFilter' => -1,
            'employees' => [],
            'dateFrom' => '2026-12-01 00:00:00',
            'dateTo' => '2026-12-31 23:59:59',
            'actKind' => 'all',
            'kind' => ['GENERAL_BILLABLE' => 'label.general_billable'],
            'invComp' => '0',
            'invEmpl' => '0',
            'paid' => '0',
            'allProjects' => [],
            'projectFilter' => -1,
            'allTickets' => [],
            'ticketFilter' => -1,
            'clientFilter' => -1,
            'allClients' => [],
            'allTimesheets' => [[
                'id' => 7,
                'workDate' => $workDate,
                'hours' => 1.5,
                'planHours' => 2,
                'headline' => 'Write the release notes',
                'ticketId' => 3,
                'name' => 'Sample project',
                'projectId' => 2,
                'clientName' => 'Sample client',
                'clientId' => 1,
                'firstname' => 'Sam',
                'lastname' => 'Sample',
                'kind' => 'GENERAL_BILLABLE',
                'milestone' => '',
                'tags' => '',
                'description' => 'Drafted the notes',
                'invoicedEmpl' => '0',
                'invoicedEmplDate' => '',
                'invoicedComp' => '0',
                'invoicedCompDate' => '',
                'paid' => '0',
                'paidDate' => '',
                'userId' => 1,
            ]],
        ])->render();
    }
}

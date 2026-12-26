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
final class ShowAllRenderTest extends TestCase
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

        $row = $this->rows($html)[0];
        $this->assertSame('2026-12-18 18:30:00', $row[1], 'The column sorts on the stored date.');
        $this->assertSame('12/19/2026', $row[2], 'The column shows and exports the date the user sees.');
    }

    /** The page carries the entries as values: text in them must not end the script or add HTML. */
    public function test_text_of_an_entry_stays_inside_the_rows(): void
    {
        $description = '</script><script>alert(1)</script> & "Müller"';
        $html = $this->renderWithEntry('2026-12-18 18:30:00', ['description' => $description]);

        $this->assertStringNotContainsString('alert(1)</script>', $html);
        $this->assertSame($description, $this->rows($html)[0][17]);
    }

    public function test_the_total_counts_every_entry(): void
    {
        $html = $this->renderWithEntry('2026-12-18 18:30:00');

        $this->assertStringContainsString('<strong>1.5</strong>', $html);
    }

    /**
     * The rows the table is drawn from.
     *
     * @return array<int, array<int, string|null>>
     */
    private function rows(string $html): array
    {
        $dom = new DOMDocument;
        $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $source = (new DOMXPath($dom))->query('//script[@id="allTimesheetsRows"]')->item(0);
        $this->assertInstanceOf(DOMElement::class, $source);

        return json_decode($source->textContent, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Render one stored work date with the standard blank layout.
     *
     * @param  array<string, mixed>  $changes  Values that differ from the sample entry.
     */
    private function renderWithEntry(string $workDate, array $changes = []): string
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
            'allTimesheets' => [array_merge([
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
            ], $changes)],
        ])->render();
    }
}

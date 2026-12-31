<?php

declare(strict_types=1);

namespace Unit\app\Domain\Timesheets\Templates;

use Illuminate\Contracts\Auth\Access\Gate;
use Leantime\Core\Plugins\Plugins;
use Leantime\Core\UI\Template;
use Unit\TestCase;

/** The list view shows entries with an unknown type, and the Add Time page sends the type, not its label. */
final class WorkTypeRenderTest extends TestCase
{
    private const KINDS = [
        'GENERAL_BILLABLE' => 'label.general_billable',
        'DEVELOPMENT' => 'label.development',
        'TESTING' => 'label.testing',
    ];

    /** Render without a plugin or permissions database. */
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
    }

    /** One made-up type, one stored label, one correct type and one without a type: none breaks the page. */
    public function test_my_list_shows_every_entry_whatever_type_is_stored(): void
    {
        $html = view('timesheets::showMyList', [
            'layout' => 'global::layouts.blank',
            'dateFrom' => now()->toImmutable(),
            'dateTo' => now()->toImmutable(),
            'actKind' => 'all',
            'kind' => self::KINDS,
            'allTimesheets' => [
                $this->entry(1, 'Consulting'),
                $this->entry(2, 'label.development'),
                $this->entry(3, 'TESTING'),
                $this->entry(4, null),
            ],
        ])->render();

        preg_match_all('/id="editTimesheet-(\d+)".*?<\/tr>/s', $html, $rows);
        $this->assertSame(['1', '2', '3', '4'], $rows[1]);
        foreach (['label.general_billable', 'label.development', 'label.testing', 'label.general_billable'] as $row => $label) {
            $this->assertMatchesRegularExpression('/<td>\s*'.preg_quote(__($label), '/').'\s*<\/td>/', $rows[0][$row]);
        }
        $this->assertStringNotContainsString('Consulting', $html);
    }

    public function test_the_add_time_page_sends_the_type(): void
    {
        $html = view('timesheets::addTime', [
            'layout' => 'global::layouts.blank',
            'info' => '',
            'allClients' => [],
            'allProjects' => [],
            'allTickets' => [],
            'kind' => self::KINDS,
            'values' => [
                'project' => '', 'ticket' => '', 'kind' => 'TESTING', 'date' => '', 'hours' => '', 'description' => '',
                'invoicedEmpl' => '', 'invoicedComp' => '', 'invoicedEmplDate' => '', 'invoicedCompDate' => '', 'paid' => '', 'paidDate' => '',
            ],
        ])->render();

        preg_match('/<select[^>]*name="kind".*?<\/select>/s', $html, $select);
        preg_match_all('/<option value="([^"]*)"\s*(selected)?/', $select[0] ?? '', $options);
        $this->assertSame(array_keys(self::KINDS), $options[1]);
        $this->assertSame(['', '', 'selected'], $options[2], 'the chosen type stays chosen after an error');
    }

    /** @return array<string, mixed> */
    private function entry(int $id, ?string $kind): array
    {
        return [
            'id' => $id, 'workDate' => '2026-12-22 12:00:00', 'hours' => 1, 'planHours' => 2, 'ticketId' => 3, 'headline' => 'Plan the reading night',
            'projectId' => 2, 'name' => 'Fall tutoring', 'firstname' => 'Quinn', 'lastname' => 'Test', 'kind' => $kind, 'description' => '',
            'invoicedEmpl' => 0, 'invoicedEmplDate' => null, 'invoicedComp' => 0, 'invoicedCompDate' => null, 'paid' => 0, 'paidDate' => null,
        ];
    }
}

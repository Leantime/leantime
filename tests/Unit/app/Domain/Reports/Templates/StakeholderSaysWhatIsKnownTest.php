<?php

namespace Unit\app\Domain\Reports\Templates;

use Carbon\CarbonImmutable;
use Leantime\Core\Plugins\Plugins;
use Leantime\Core\Support\CarbonMacros;
use Unit\TestCase;

/**
 * The strategy and program report goes to boards and funders: it only says that links are solid or
 * that there is no work when that is what was recorded.
 */
final class StakeholderSaysWhatIsKnownTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // View discovery otherwise asks the plugin repository which plugin paths exist.
        $plugins = $this->createMock(Plugins::class);
        $plugins->method('getEnabledPluginPaths')->willReturn([]);
        app()->instance(Plugins::class, $plugins);
    }

    /**
     * @dataProvider links
     *
     * @param  array<int, string>  $statuses
     */
    public function test_links_are_only_called_solid_when_all_of_them_were_assessed(array $statuses, bool $saysSolid, bool $saysNoneAssessed): void
    {
        $html = $this->overview(['healthBadges' => array_map(
            fn (string $status) => ['has_data' => true, 'health_status' => $status, 'connector_label' => ''],
            $statuses
        )]);

        $this->assertSame($saysSolid, str_contains($html, 'All stage-to-stage links look solid'));
        $this->assertSame($saysNoneAssessed, str_contains($html, 'None of the 4 links has been assessed yet.'));
    }

    /**
     * @return array<string, array{array<int, string>, bool, bool}>
     */
    public static function links(): array
    {
        return [
            'none assessed' => [[], false, true],
            'saved without a rating' => [[1 => ''], false, true],
            'some assessed' => [[1 => 'ok', 2 => 'ok'], false, false],
            'all solid' => [[1 => 'ok', 2 => 'ok', 3 => 'ok', 4 => 'ok'], true, false],
            'one needs work' => [[1 => 'ok', 2 => 'warning', 3 => 'ok', 4 => 'ok'], false, false],
        ];
    }

    public function test_a_status_update_shows_the_day_it_was_for_the_person(): void
    {
        CarbonImmutable::mixin(new CarbonMacros('America/Los_Angeles', 'en-US', 'm/d/Y', 'H:i'));

        $html = $this->overview(null, [3 => [(object) ['text' => 'Two tutors left.', 'date' => '2026-12-10 03:30:00']]]);

        $this->assertStringContainsString('12/09/2026', $html);
    }

    /**
     * @dataProvider capacityRows
     */
    public function test_open_work_without_estimates_is_not_called_no_work(int $open, string $expected, string $notExpected): void
    {
        $html = view('reports::partials.stakeholder.capacity-card', [
            'c' => ['name' => 'Book fair', 'verdict' => 'no_work', 'openTicketCount' => $open, 'referenceDemand' => 0.0, 'availableHours' => 40.0],
            'verdictLabels' => ['no_work' => 'No open work'],
        ])->render();

        $this->assertStringContainsString($expected, $html);
        $this->assertStringNotContainsString($notExpected, $html);
    }

    /**
     * @return array<string, array{int, string, string}>
     */
    public static function capacityRows(): array
    {
        return [
            'open, not estimated' => [3, 'Open work without estimates', 'No open work'],
            'nothing open' => [0, 'No open work', 'No estimates yet'],
        ];
    }

    /**
     * @param  array<string, mixed>|null  $logicModel
     * @param  array<int, array<int, object>>  $updates
     */
    private function overview(?array $logicModel, array $updates = []): string
    {
        return view('reports::partials.stakeholder.page-overview', [
            'scope' => 'strategy',
            'stats' => [],
            'completedCount' => 0,
            'completedDelta' => 0,
            'goalsOnTrack' => 0,
            'goalsTotal' => 0,
            'overdueCount' => 0,
            'hoursLogged' => 0.0,
            'needsAttn' => [],
            'logicModel' => $logicModel,
            'hasLM' => $logicModel !== null,
            'goalsGroup' => [],
            'report' => [],
            'strategyUpdates' => $updates,
            'programUpdates' => [],
            'programRows' => [],
            'subject' => 'Every child reads by 10',
        ])->render();
    }
}

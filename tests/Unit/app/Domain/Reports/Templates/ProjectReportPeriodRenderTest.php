<?php

declare(strict_types=1);

namespace Unit\app\Domain\Reports\Templates;

use Leantime\Core\Plugins\Plugins;
use Leantime\Domain\Reports\Hxcontrollers\ProjectReport;
use Leantime\Domain\Reports\Models\ReportPeriod;
use Unit\TestCase;

/**
 * Picking a period on the project status report redraws the report. The period button sits outside
 * it, so the answer brings the button along: it kept naming the period picked before.
 */
final class ProjectReportPeriodRenderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $plugins = $this->createMock(Plugins::class);
        $plugins->method('getEnabledPluginPaths')->willReturn([]);
        app()->instance(Plugins::class, $plugins);
    }

    public function test_the_answer_has_the_report_and_the_button_with_the_new_period(): void
    {
        $view = (new \ReflectionProperty(ProjectReport::class, 'view'))->getValue();
        $period = ReportPeriod::fromRequest(['preset' => ReportPeriod::PRESET_LAST_QUARTER]);
        $html = view($view, [
            'projectId' => 4,
            'period' => $period,
            'report' => [
                'summaries' => [],
                'stats' => ['completed' => 0, 'inFlight' => 0, 'overdue' => 0, 'upcoming' => 0, 'goalsOnTrack' => 0, 'goalsTotal' => 0, 'hoursLogged' => 0],
                'deltas' => ['completedPrior' => 0, 'completedDelta' => 0, 'hoursPrior' => 0, 'hoursDelta' => 0, 'priorPeriodLabel' => ''],
                'milestones' => ['overdue' => [], 'inProgress' => [], 'completed' => [], 'upcoming' => [], 'upcomingByQuarter' => [], 'slippage' => []],
                'effort' => ['total' => 0, 'byMilestone' => []],
                'needsAttention' => ['overdueMilestones' => [], 'goalAlerts' => [], 'statusAlerts' => []],
                'goals' => ['goals' => [], 'counts' => ['ontrack' => 0, 'atrisk' => 0, 'miss' => 0]],
                'statusUpdates' => [],
            ],
        ])->render();

        $this->assertSame(1, substr_count($html, 'id="reportBody"'));
        $this->assertMatchesRegularExpression('/id="reportPeriod" hx-sync="this:replace"\s+hx-swap-oob="true"/', $html);
        $this->assertMatchesRegularExpression('/lt-periodpicker-range">· '.$period->from->setToUserTimezone()->format('M j').' /u', $html);
        $this->assertSame(1, substr_count($html, 'aria-current="true"'));
        $this->assertMatchesRegularExpression('/<a href="[^"]*\?preset=lastQuarter"[^>]*aria-current="true"/', $html);
    }

    public function test_on_the_page_the_button_is_drawn_in_its_place(): void
    {
        $html = view('reports::partials.projectReportPeriod', ['period' => ReportPeriod::fromRequest([])])->render();

        $this->assertStringContainsString('id="reportPeriod"', $html);
        $this->assertStringNotContainsString('hx-swap-oob', $html);
    }
}

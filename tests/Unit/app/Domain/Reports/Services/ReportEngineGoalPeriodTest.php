<?php

declare(strict_types=1);

namespace Unit\app\Domain\Reports\Services;

use Carbon\CarbonImmutable;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Configuration\Environment;
use Leantime\Core\Language;
use Leantime\Core\Support\CarbonMacros;
use Leantime\Core\Support\DateTimeHelper;
use Leantime\Domain\Goalcanvas\Services\Goalcanvas as GoalcanvasService;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Reports\Models\ReportPeriod;
use Leantime\Domain\Reports\Repositories\ReportEngine as ReportEngineRepository;
use Leantime\Domain\Reports\Services\ReportEngine;
use Leantime\Domain\Tickets\Repositories\Tickets as TicketRepository;
use Unit\TestCase;

/**
 * A report about a period that has ended shows where the goals stood then, not today.
 */
final class ReportEngineGoalPeriodTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /** @var array<int, float> What was recorded by the period's last day */
    private array $past = [];

    protected function setUp(): void
    {
        parent::setUp();

        app()->instance(Environment::class, $this->make(Environment::class, ['defaultTimezone' => 'UTC', 'language' => 'en-US']));
        $language = $this->createMock(Language::class);
        $language->method('__')->willReturnCallback(fn (string $key): ?string => ['language.dateformat' => 'm/d/Y', 'language.timeformat' => 'h:i A'][$key] ?? null);
        app()->instance(Language::class, $language);
        CarbonImmutable::mixin(new CarbonMacros('UTC', 'en_US', 'm/d/Y', 'h:i A'));
        app()->instance(DateTimeHelper::class, new DateTimeHelper);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-07-08 12:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        app()->forgetInstance(DateTimeHelper::class);

        parent::tearDown();
    }

    public function test_an_ended_period_has_the_value_of_its_last_day_and_the_mark_someone_set(): void
    {
        $this->past = [1 => 142.0];

        foreach (['status_atrisk' => 1, 'status_ontrack' => 0, '' => 0] as $mark => $atRisk) {
            $report = $this->report(ReportPeriod::lastQuarter(), ['currentValue' => '240.00', 'status' => $mark]);

            $goal = $report['goals'][0];
            $this->assertSame([142.0, 47.0, 'recorded', $mark], [$goal->currentValue, $goal->goalProgress, $goal->valueSource, $goal->status]);
            $this->assertSame($atRisk, $report['counts']['atrisk']);
        }
    }

    public function test_a_period_with_today_in_it_uses_todays_value(): void
    {
        $goal = $this->report(ReportPeriod::thisQuarter(), ['currentValue' => '240.00', 'status' => 'status_atrisk'])['goals'][0];

        $this->assertSame(['240.00', 'today', 'status_atrisk'], [$goal->currentValue, $goal->valueSource, $goal->status]);
    }

    public function test_without_a_record_by_then_a_goal_keeps_todays_value_and_mark(): void
    {
        // As in every workspace for the time before it updated to 3.10.
        $report = $this->report(ReportPeriod::lastQuarter(), ['startValue' => '41.00', 'currentValue' => '58.00', 'endValue' => '70.00', 'status' => 'status_atrisk']);

        $goal = $report['goals'][0];
        $this->assertSame(['58.00', 59.0, 'today', 'status_atrisk'], [$goal->currentValue, $goal->goalProgress, $goal->valueSource, $goal->status]);
        $this->assertSame(1, $report['counts']['atrisk']);
    }

    public function test_the_start_value_is_only_for_goals_without_a_value(): void
    {
        foreach ([ReportPeriod::lastQuarter(), ReportPeriod::thisQuarter()] as $period) {
            $goal = $this->report($period, ['startValue' => '41.00', 'currentValue' => null, 'status' => 'status_atrisk'])['goals'][0];
            $this->assertSame([41.0, 'start', 'status_atrisk'], [$goal->currentValue, $goal->valueSource, $goal->status]);

            $goal = $this->report($period, ['startValue' => null, 'currentValue' => ''])['goals'][0];
            $this->assertSame([null, 'none'], [$goal->currentValue, $goal->valueSource]);
        }
    }

    public function test_a_goal_without_a_target_has_no_progress(): void
    {
        $goal = $this->report(ReportPeriod::thisQuarter(), ['startValue' => '10.00', 'currentValue' => '5.00', 'endValue' => null])['goals'][0];

        $this->assertSame(0.0, $goal->goalProgress);
    }

    public function test_a_missing_value_reads_as_a_dash(): void
    {
        $show = fn (string $attributes): string => trim(\Illuminate\Support\Facades\Blade::render('<x-reports::goal-value '.$attributes.' />'));

        $this->assertSame('–', $show(':value="null"'));
        $this->assertSame('–', $show(':value="null" metricType="percent"'));
        $this->assertSame('0%', $show(':value="0" metricType="percent"'));
        $this->assertSame('0', $show(''));
    }

    /**
     * @param  array<string, mixed>  $goal
     * @return array<string, mixed>
     */
    private function report(ReportPeriod $period, array $goal): array
    {
        $repository = $this->createMock(ReportEngineRepository::class);
        $repository->method('getGoalsForProjects')->willReturn([(object) ($goal + [
            'id' => 1, 'title' => 'Children tutored', 'status' => 'status_ontrack', 'metricType' => 'number', 'setting' => '',
            'startValue' => '0.00', 'currentValue' => '0.00', 'endValue' => '300.00', 'projectId' => 10,
        ])]);
        $goals = $this->createMock(GoalcanvasService::class);
        $goals->method('getMilestonesForGoals')->willReturn([]);
        $goals->method('getGoalValuesAsOf')->willReturnCallback(fn (): array => $this->past);

        $engine = new ReportEngine(
            $repository,
            $this->createMock(TicketRepository::class),
            $this->createMock(ProjectService::class),
            $goals,
            $this->allModulesOn(),
        );
        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('currentUserCan')->willReturn(true);
        $engine->setPermissionService($permissions);

        return $engine->getGoalReportForProjects([10], $period);
    }
}

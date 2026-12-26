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

    public function test_an_ended_period_has_the_value_of_its_last_day_and_a_status_that_fits(): void
    {
        $this->past = [1 => 142.0];

        // Apr 1 to Jun 30: 47% of the way after 23% of the time, though it is marked at risk today.
        $goal = $this->report(ReportPeriod::lastQuarter(), ['currentValue' => '240.00', 'status' => 'status_atrisk'])['goals'][0];

        $this->assertSame([142.0, 47.0, 'recorded'], [$goal->currentValue, $goal->goalProgress, $goal->valueSource]);
        $this->assertSame(['status_ontrack', true], [$goal->status, $goal->statusFromValue]);
    }

    public function test_the_counts_follow_the_same_value(): void
    {
        $this->past = [1 => 10.0];

        $report = $this->report(ReportPeriod::lastQuarter(), ['currentValue' => '240.00', 'status' => 'status_ontrack']);

        $this->assertSame(['ontrack' => 0, 'atrisk' => 1, 'miss' => 0], $report['counts']);
    }

    public function test_the_mark_someone_set_stays_while_the_value_is_the_same_as_today(): void
    {
        $this->past = [1 => 240.0];

        $goal = $this->report(ReportPeriod::lastQuarter(), ['currentValue' => '240.00', 'status' => 'status_atrisk'])['goals'][0];

        $this->assertSame(['status_atrisk', false], [$goal->status, $goal->statusFromValue]);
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
        $this->assertSame(['58.00', 59.0, 'today', 'status_atrisk', false], [$goal->currentValue, $goal->goalProgress, $goal->valueSource, $goal->status, $goal->statusFromValue]);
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
     * @dataProvider statuses
     *
     * @param  array<string, mixed>  $goal
     */
    public function test_status_of_a_past_value(array $goal, float $value, string $status): void
    {
        $this->past = [1 => $value];

        $this->assertSame($status, $this->report(ReportPeriod::lastQuarter(), $goal + ['currentValue' => '999.00'])['goals'][0]->status);
    }

    public static function statuses(): array
    {
        return [
            'already over the target' => [[], 310.0, 'status_ontrack'],
            'behind the time that passed' => [[], 30.0, 'status_atrisk'],
            'end date passed, not there' => [['endDate' => '2026-06-01 00:00:00'], 280.0, 'status_miss'],
            'end date passed, there' => [['endDate' => '2026-06-01 00:00:00'], 300.0, 'status_ontrack'],
            'no dates to compare with' => [['startDate' => null, 'endDate' => '0000-00-00 00:00:00'], 280.0, ''],
            'going down' => [['startValue' => '50.00', 'endValue' => '10.00'], 30.0, 'status_ontrack'],
            'going the wrong way' => [['startValue' => '50.00', 'endValue' => '10.00'], 60.0, 'status_atrisk'],
            'no target' => [['endValue' => '0.00'], 12.0, ''],
            'nobody set a target, end date passed' => [['startValue' => '10.00', 'endValue' => null, 'endDate' => '2026-06-01 00:00:00'], 5.0, ''],
            // 23.7% of the way after 23.8% of the time: rounded to 24% it would be on track.
            'just behind the time that passed' => [['endDate' => '2027-12-18 00:00:00'], 71.0, 'status_atrisk'],
        ];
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
            'startDate' => '2026-01-15 00:00:00', 'endDate' => '2027-12-31 00:00:00',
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

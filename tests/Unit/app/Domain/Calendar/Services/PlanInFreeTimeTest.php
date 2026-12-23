<?php

namespace Unit\app\Domain\Calendar\Services;

use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Configuration\Environment;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Core\Language;
use Leantime\Core\Support\DateTimeHelper;
use Leantime\Core\Support\OutboundHttpClient;
use Leantime\Domain\Calendar\Repositories\Calendar as CalendarRepository;
use Leantime\Domain\Calendar\Services\Calendar;
use Leantime\Domain\Setting\Repositories\Setting;
use Leantime\Domain\Tickets\Services\Tickets;
use Unit\TestCase;

/**
 * Calendar::planInFreeTime() fits items into the person's free working time. breakdownTask
 * (in order) and scheduleDay (by priority) both use it.
 *
 * The person is in Los Angeles (UTC-8 in December). Working hours are 09:00 to 18:00.
 */
final class PlanInFreeTimeTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private const DAY = '2026-12-12';

    /** @var array<int, array<string, string>> Calendar events, stored in UTC. */
    private array $events = [];

    /** @var array<int, array<string, string>> Scheduled to-dos, stored in UTC. */
    private array $scheduledTasks = [];

    /** Calendar reads so far: one per day the planner looks at. */
    private int $calendarReads = 0;

    protected function setUp(): void
    {
        parent::setUp();

        session(['userdata.id' => 1, 'usersettings.timezone' => 'America/Los_Angeles']);
        app()->forgetInstance(DateTimeHelper::class);

        app()->instance(Tickets::class, $this->make(Tickets::class, [
            'getOpenUserTicketsThisWeekAndLater' => fn (): array => [],
            'getScheduledTasks' => fn (): array => ['totalTasks' => $this->scheduledTasks, 'doneTasks' => []],
        ]));
    }

    protected function tearDown(): void
    {
        app()->forgetInstance(DateTimeHelper::class);

        parent::tearDown();
    }

    public function test_steps_keep_the_order_given(): void
    {
        $plan = $this->service()->planInFreeTime($this->steps([60, 90, 120, 120]), self::DAY.'T09:00:00-08:00', keepOrder: true);

        $this->assertSame([
            [1, '09:00', '10:00'],
            [2, '10:00', '11:30'],
            [3, '11:30', '13:30'],
            [4, '13:30', '15:30'],
        ], $this->times($plan['scheduled']));
        $this->assertSame([], $plan['unscheduled']);
    }

    public function test_the_start_time_counts_and_a_step_that_does_not_fit_moves_to_the_next_day_with_the_rest(): void
    {
        // From 14:00: the 4-hour step doesn't fit in the hour left, so it starts the next day, and
        // the short step after it doesn't jump back into today's free hour.
        $plan = $this->service()->planInFreeTime($this->steps([120, 60, 240, 30]), self::DAY.'T14:00:00-08:00', keepOrder: true);

        $this->assertSame([
            [1, '14:00', '16:00'],
            [2, '16:00', '17:00'],
            [3, '09:00', '13:00'],
            [4, '13:00', '13:30'],
        ], $this->times($plan['scheduled']));
        $this->assertSame('2026-12-13', substr($plan['scheduled'][2]['dateFrom'], 0, 10));
    }

    public function test_busy_time_is_skipped_without_changing_the_order(): void
    {
        $this->events = [['id' => 9, 'userId' => 1, 'dateFrom' => '2026-12-12 18:00:00', 'dateTo' => '2026-12-12 19:00:00', 'allDay' => 'false', 'description' => 'Call']]; // 10:00-11:00
        $this->scheduledTasks = [['editFrom' => '2026-12-12 21:00:00', 'editTo' => '2026-12-12 21:30:00']]; // 13:00-13:30

        $plan = $this->service()->planInFreeTime($this->steps([30, 90, 30, 60]), self::DAY.'T09:00:00-08:00', keepOrder: true);

        // Step 2 doesn't fit before the call, so it goes after it; step 3 follows step 2 instead of
        // filling the half hour before the call; step 4 goes after the scheduled to-do.
        $this->assertSame([
            [1, '09:00', '09:30'],
            [2, '11:00', '12:30'],
            [3, '12:30', '13:00'],
            [4, '13:30', '14:30'],
        ], $this->times($plan['scheduled']));
    }

    public function test_a_step_longer_than_a_working_day_is_reported_with_every_step_after_it(): void
    {
        $plan = $this->service()->planInFreeTime($this->steps([60, 600, 30]), self::DAY.'T09:00:00-08:00', keepOrder: true);

        $this->assertSame([[1, '09:00', '10:00']], $this->times($plan['scheduled']));
        $this->assertSame([2, 3], array_column($plan['unscheduled'], 'id'));
    }

    public function test_steps_that_do_not_fit_before_the_end_date_are_reported(): void
    {
        $plan = $this->service()->planInFreeTime($this->steps([300, 300]), self::DAY.'T09:00:00-08:00', self::DAY.'T18:00:00-08:00', keepOrder: true);

        $this->assertSame([1], array_column($plan['scheduled'], 'id'));
        $this->assertSame([2], array_column($plan['unscheduled'], 'id'));
    }

    public function test_without_keep_order_higher_priority_then_longer_items_go_first(): void
    {
        $items = [
            ['id' => 1, 'duration' => 30],
            ['id' => 2, 'duration' => 120],
            ['id' => 3, 'duration' => 60, 'priority' => 5],
        ];

        $plan = $this->service()->planInFreeTime($items, self::DAY.'T00:00:00-08:00', self::DAY.'T23:59:59-08:00');

        $this->assertSame([
            [3, '09:00', '10:00'],
            [2, '10:00', '12:00'],
            [1, '12:00', '12:30'],
        ], $this->times($plan['scheduled']));
    }

    public function test_durations_must_be_at_least_a_minute(): void
    {
        foreach ([-60, 0, 'an hour', 1.5, '1.9'] as $duration) {
            try {
                $this->service()->planInFreeTime([['id' => 1, 'duration' => 30], ['id' => 2, 'duration' => $duration]], self::DAY.'T09:00:00-08:00', keepOrder: true);
                $this->fail('Expected duration '.var_export($duration, true).' to be refused.');
            } catch (ValidationException $e) {
                $this->assertStringContainsString('item 2', $e->getMessage());
            }
        }
    }

    /**
     * By priority, an item longer than the working day can never be placed: it's reported without
     * looking through the window for a day it fits in.
     */
    public function test_an_item_longer_than_the_working_day_is_reported_without_walking_the_window(): void
    {
        $plan = $this->service()->planInFreeTime(
            [['id' => 1, 'duration' => 600], ['id' => 2, 'duration' => 30]],
            self::DAY.'T09:00:00-08:00',
            '2027-02-01T18:00:00-08:00'
        );

        $this->assertSame([[2, '09:00', '09:30']], $this->times($plan['scheduled']));
        $this->assertSame([1], array_column($plan['unscheduled'], 'id'));
        $this->assertSame(1, $this->calendarReads, 'only the first day is read');
    }

    public function test_a_far_future_end_is_moved_back_to_60_days_after_the_start(): void
    {
        $fullDays = array_map(fn (int $i): array => ['id' => $i, 'duration' => 540], range(1, 100));

        $plan = $this->service()->planInFreeTime($fullDays, self::DAY.'T09:00:00-08:00', '2999-12-31T18:00:00-08:00');

        $this->assertCount(Calendar::MAX_PLAN_DAYS + 1, $plan['scheduled'], 'one full-day item per day, from the start day to day 60');
        $this->assertStringStartsWith('2027-02-10', end($plan['scheduled'])['dateFrom']);
        $this->assertCount(100 - Calendar::MAX_PLAN_DAYS - 1, $plan['unscheduled']);
        $this->assertSame(Calendar::MAX_PLAN_DAYS + 1, $this->calendarReads);
    }

    public function test_working_hours_must_be_hh_mm_with_the_end_after_the_start(): void
    {
        foreach ([['9:00', '18:00'], ['09:00', '24:00'], ['09:00', 'evening'], ['18:00', '09:00'], ['09:00', '09:00']] as [$start, $end]) {
            try {
                $this->service()->planInFreeTime([['id' => 1, 'duration' => 30]], self::DAY.'T09:00:00-08:00', null, false, $start, $end);
                $this->fail("Expected working hours {$start} to {$end} to be refused.");
            } catch (ValidationException) {
            }
        }

        $this->assertSame(0, $this->calendarReads);
    }

    public function test_the_planned_times_replace_any_the_item_came_with(): void
    {
        $plan = $this->service()->planInFreeTime(
            [['id' => 1, 'duration' => 60, 'dateFrom' => '2026-12-01T06:00:00-08:00', 'dateTo' => '2026-12-01T07:00:00-08:00']],
            self::DAY.'T09:00:00-08:00',
            keepOrder: true
        );

        $this->assertSame([[1, '09:00', '10:00']], $this->times($plan['scheduled']));
        $this->assertStringStartsWith(self::DAY, $plan['scheduled'][0]['dateFrom']);
    }

    /**
     * @param  array<int, int>  $durations
     * @return array<int, array{id: int, duration: int}>
     */
    private function steps(array $durations): array
    {
        return array_map(fn (int $minutes, int $index): array => ['id' => $index + 1, 'duration' => $minutes], $durations, array_keys($durations));
    }

    /**
     * @param  array<int, array<string, mixed>>  $scheduled
     * @return array<int, array{0: int, 1: string, 2: string}>
     */
    private function times(array $scheduled): array
    {
        return array_map(fn (array $item): array => [$item['id'], substr($item['dateFrom'], 11, 5), substr($item['dateTo'], 11, 5)], $scheduled);
    }

    private function service(): Calendar
    {
        $service = new Calendar(
            calendarRepo: $this->make(CalendarRepository::class, ['getAll' => function (): array {
                $this->calendarReads++;

                return $this->events;
            }]),
            language: $this->make(Language::class),
            settingsRepo: $this->make(Setting::class, ['getSetting' => '']),
            config: $this->make(Environment::class),
            outboundHttpClient: $this->make(OutboundHttpClient::class),
        );
        $service->setPermissionService($this->make(PermissionService::class, [
            'currentUserCan' => fn (): bool => true,
            'authorize' => fn (): null => null,
        ]));

        return $service;
    }
}

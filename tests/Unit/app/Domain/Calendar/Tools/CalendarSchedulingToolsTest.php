<?php

namespace Unit\app\Domain\Calendar\Tools;

use Laravel\Mcp\Request;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Domain\Calendar\Services\Calendar;
use Leantime\Domain\Calendar\Tools\BreakdownTaskTool;
use Leantime\Domain\Calendar\Tools\BulkEditCalendarEventsTool;
use Leantime\Domain\Calendar\Tools\EditCalendarEventTool;
use Leantime\Domain\Calendar\Tools\ScheduleDayTool;
use Leantime\Domain\Tickets\Models\Tickets as TicketModel;
use Leantime\Domain\Tickets\Services\Tickets;
use Unit\TestCase;

/**
 * The calendar tools wrap the Calendar service: scheduling goes through planInFreeTime()
 * (breakdownTask in order, scheduleDay by priority), and event edits keep what they don't send.
 */
final class CalendarSchedulingToolsTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /** @var array<int, array<string, mixed>> */
    private array $planned = [];

    /** @var array<int, array<string, mixed>> */
    private array $edits = [];

    /** @var array<int, array<int, mixed>> */
    private array $patches = [];

    protected function setUp(): void
    {
        parent::setUp();

        session(['userdata.id' => 1]);
        $this->planned = $this->edits = $this->patches = [];
    }

    public function test_breakdown_task_schedules_the_steps_in_order_and_names_the_ones_that_did_not_fit(): void
    {
        $nextId = 100;
        $tickets = $this->make(Tickets::class, [
            'getTicket' => fn () => $this->make(TicketModel::class, ['id' => 7, 'projectId' => 12]),
            'addSubtask' => function () use (&$nextId) {
                return $nextId++;
            },
            'patch' => function ($id, array $values): bool {
                $this->patches[] = [$id, $values['editFrom']];

                return true;
            },
        ]);

        $calendar = $this->calendar(fn (array $items): array => [
            'scheduled' => [
                $items[0] + ['dateFrom' => '2026-12-12T09:00:00-08:00', 'dateTo' => '2026-12-12T10:00:00-08:00'],
                $items[1] + ['dateFrom' => '2026-12-12T10:00:00-08:00', 'dateTo' => '2026-12-12T11:30:00-08:00'],
            ],
            'unscheduled' => [$items[2]],
        ]);

        $text = (string) (new BreakdownTaskTool($calendar, $tickets))->handle(new Request([
            'taskId' => 7,
            'startDate' => '2026-12-12T09:00:00-08:00',
            'subtasks' => [
                ['title' => 'Buy paint, tape and rollers', 'duration' => 60],
                ['title' => 'Tape and prep the walls', 'duration' => 90],
                ['title' => 'First coat', 'duration' => 120],
            ],
        ]))->content();

        $this->assertTrue($this->planned[0]['keepOrder']);
        $this->assertSame([[0, 60], [1, 90], [2, 120]], array_map(fn (array $i): array => [$i['step'], $i['duration']], $this->planned[0]['items']));
        $this->assertSame([[100, '2026-12-12T09:00:00-08:00'], [101, '2026-12-12T10:00:00-08:00']], $this->patches);
        $this->assertStringContainsString("Working hours used: 07:00 to 15:00, from the person's profile.", $text);
        $this->assertStringContainsString('Not scheduled', $text);
        $this->assertStringContainsString('102', $text);
    }

    public function test_breakdown_task_is_refused_before_any_subtask_is_created(): void
    {
        // Planning reads the person's calendar. Someone who may not see it is refused there,
        // before a subtask exists, so a retry can't create the subtasks twice.
        $created = 0;
        $tickets = $this->make(Tickets::class, [
            'getTicket' => fn () => $this->make(TicketModel::class, ['id' => 7, 'projectId' => 12]),
            'addSubtask' => function () use (&$created) {
                return 100 + $created++;
            },
        ]);
        $calendar = $this->calendar(fn (): never => throw new AuthorizationException);

        try {
            (new BreakdownTaskTool($calendar, $tickets))->handle(new Request([
                'taskId' => 7,
                'startDate' => '2026-12-12T09:00:00-08:00',
                'subtasks' => [['title' => 'Buy paint', 'duration' => 60]],
            ]));
            $this->fail('Expected the calendar check to refuse.');
        } catch (AuthorizationException) {
            $this->assertSame(0, $created);
        }
    }

    public function test_breakdown_task_plans_again_without_a_step_that_could_not_be_created(): void
    {
        $nextId = 100;
        $tickets = $this->make(Tickets::class, [
            'getTicket' => fn () => $this->make(TicketModel::class, ['id' => 7, 'projectId' => 12]),
            // The first step has no title, so quick add refuses it.
            'addSubtask' => fn ($parentId, $values): int => $values['headline'] === '' ? throw new ValidationException(['headline' => ['Headline Missing']], 'Headline Missing') : $nextId++,
            'patch' => fn (): bool => true,
        ]);
        $calendar = $this->calendar(fn (array $items): array => ['scheduled' => array_map(fn ($i): array => $i + ['dateFrom' => '2026-12-12T09:00:00-08:00', 'dateTo' => '2026-12-12T09:30:00-08:00'], $items), 'unscheduled' => []]);

        (new BreakdownTaskTool($calendar, $tickets))->handle(new Request([
            'taskId' => 7,
            'startDate' => '2026-12-12T09:00:00-08:00',
            'subtasks' => [['title' => '', 'duration' => '540'], ['title' => 'Paint', 'duration' => 30]],
        ]));

        $this->assertCount(2, $this->planned);
        $this->assertSame([['step' => 0, 'duration' => '540'], ['step' => 1, 'duration' => 30]], $this->planned[0]['items'], 'durations are passed as given');
        $this->assertSame([['step' => 1, 'duration' => 30]], $this->planned[1]['items'], 'the plan is redone with the created step only');
    }

    public function test_schedule_day_plans_by_priority_within_the_day(): void
    {
        $calendar = $this->calendar(fn (array $items): array => ['scheduled' => [], 'unscheduled' => $items], [
            'addEvent' => fn (): int => 1,
        ]);

        $text = (string) (new ScheduleDayTool($calendar, $this->make(Tickets::class)))->handle(new Request([
            'date' => '2026-12-12T00:00:00-08:00',
            'events' => [['title' => 'Groceries', 'duration' => 45]],
        ]))->content();

        $this->assertFalse($this->planned[0]['keepOrder']);
        $this->assertSame([null, null], $this->planned[0]['workday'], 'hours left out are left to the profile');
        $this->assertStringContainsString("Working hours used: 07:00 to 15:00, from the person's profile.", $text);
        $this->assertStringContainsString('No free time left for: Groceries', $text);
    }

    public function test_schedule_day_passes_the_hours_given(): void
    {
        $calendar = $this->calendar(fn (array $items): array => ['scheduled' => [], 'unscheduled' => []]);

        (new ScheduleDayTool($calendar, $this->make(Tickets::class)))->handle(new Request([
            'date' => '2026-12-12T00:00:00-08:00',
            'events' => [],
            'workingHoursStart' => '10:00',
        ]));

        $this->assertSame(['10:00', null], $this->planned[0]['workday']);
    }

    public function test_edit_event_keeps_the_all_day_setting_when_it_is_left_out(): void
    {
        $calendar = $this->calendar(null);

        (new EditCalendarEventTool($calendar))->handle(new Request([
            'id' => 5, 'eventTitle' => 'Dentist', 'dateFrom' => '2026-12-12T09:00:00-08:00', 'dateTo' => '2026-12-12T10:00:00-08:00',
        ]));
        (new EditCalendarEventTool($calendar))->handle(new Request([
            'id' => 5, 'eventTitle' => 'Dentist', 'dateFrom' => '2026-12-12T09:00:00-08:00', 'dateTo' => '2026-12-12T10:00:00-08:00', 'allDay' => false,
        ]));

        $this->assertSame([null, false], array_column($this->edits, 'allDay'));
    }

    public function test_bulk_edit_sends_only_the_fields_given(): void
    {
        (new BulkEditCalendarEventsTool($this->calendar(null)))->handle(new Request([
            'updates' => [['id' => 5, 'eventTitle' => 'Dentist (moved)']],
        ]));

        $this->assertSame(['id' => 5, 'description' => 'Dentist (moved)', 'allDay' => null], $this->edits[0]);
    }

    private function calendar(?\Closure $plan, array $more = []): Calendar
    {
        return $this->make(Calendar::class, $more + [
            'planInFreeTime' => function (array $items, $from, $until = null, bool $keepOrder = false, ?string $workdayStart = null, ?string $workdayEnd = null) use ($plan) {
                $this->planned[] = ['items' => $items, 'keepOrder' => $keepOrder, 'workday' => [$workdayStart, $workdayEnd]];

                return $plan($items) + ['workday' => ['start' => '07:00', 'end' => '15:00', 'note' => "Working hours used: 07:00 to 15:00, from the person's profile."]];
            },
            'editEvent' => function (array $values): bool {
                $this->edits[] = $values;

                return true;
            },
        ]);
    }
}

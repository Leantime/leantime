<?php

namespace Unit\app\Domain\Notifications\Services;

use Carbon\CarbonImmutable;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Core\Language;
use Leantime\Core\Support\DateTimeHelper;
use Leantime\Core\UI\UiState;
use Leantime\Domain\Calendar\Permissions\CalendarPermissions;
use Leantime\Domain\Calendar\Services\Calendar;
use Leantime\Domain\Notifications\Services\QuickPlan;
use Leantime\Domain\Notifications\Services\ReminderSettings;
use Leantime\Domain\Plugins\Services\Plugins;
use Leantime\Domain\Projects\Services\Projects;
use Leantime\Domain\Tickets\Services\Planning;
use Leantime\Domain\Tickets\Services\Suggestions;
use Leantime\Domain\Tickets\Services\Tickets;
use Leantime\Domain\Users\Services\Users;
use Unit\TestCase;

/**
 * "Set a quick plan for tomorrow?": when the bell asks, and what the dialog saves. The person is in
 * Los Angeles and works 8 to 16, so the clock is set in their time while the server runs in UTC.
 */
final class QuickPlanTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private const TZ = 'America/Los_Angeles';

    /** @var array{workStart: int, workEnd: int} */
    private array $hours = ['workStart' => 8, 'workEnd' => 16];

    private bool $on = true;

    private bool $workspaceOn = true;

    private bool $planner = false;

    private bool $mayOpenCalendar = true;

    private bool $showsPlannedDays = true;

    /** @var array<string, string> */
    private array $states = [];

    /** @var list<array<int, mixed>> calls that changed something */
    private array $changes = [];

    private int|array $created = 9;

    /** @var array<string, mixed> */
    private array $tomorrow = [];

    protected function setUp(): void
    {
        parent::setUp();

        session(['userdata' => ['id' => 7, 'role' => 'editor'], 'usersettings.timezone' => self::TZ]);
        $this->tomorrow = ['day' => '2026-11-25', 'openCount' => 3, 'planned' => [], 'suggestions' => [$this->task(1, 'due_tomorrow')]];
        $this->setClock('2026-11-24 15:00'); // a Tuesday
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        app()->forgetInstance(DateTimeHelper::class);

        parent::tearDown();
    }

    public function test_the_bell_asks_from_an_hour_before_the_work_day_ends_until_midnight(): void
    {
        $this->setClock('2026-11-24 14:59');
        $this->assertFalse($this->service()->shouldAsk());

        foreach (['15:00', '16:30', '23:59'] as $time) {
            $this->setClock('2026-11-24 '.$time);
            $this->assertTrue($this->service()->shouldAsk(), $time);
        }

        $this->setClock('2026-11-25 00:00');
        $this->assertFalse($this->service()->shouldAsk());
    }

    public function test_it_follows_the_persons_own_work_hours(): void
    {
        $this->setClock('2026-11-24 22:30');
        $this->hours = ['workStart' => 14, 'workEnd' => 0];
        $this->assertFalse($this->service()->shouldAsk(), 'ends at midnight: asks from 23:00');
        $this->setClock('2026-11-24 23:00');
        $this->assertTrue($this->service()->shouldAsk());

        $this->hours = ['workStart' => 22, 'workEnd' => 6];
        $this->assertFalse($this->service()->shouldAsk(), 'a night shift is never asked');
    }

    public function test_it_only_asks_about_monday_to_friday(): void
    {
        $asked = [];
        foreach (range(23, 29) as $day) { // Monday to Sunday
            $this->setClock('2026-11-'.$day.' 15:00');
            $asked[] = $this->service()->shouldAsk();
        }

        $this->assertSame([true, true, true, true, false, false, true], $asked, 'not on Friday and Saturday');
    }

    public function test_it_needs_a_few_open_to_dos_and_an_empty_tomorrow(): void
    {
        $this->tomorrow['openCount'] = 2;
        $this->assertFalse($this->service()->shouldAsk());

        $this->tomorrow['openCount'] = 3;
        $this->tomorrow['planned'] = [$this->task(2) + ['timeBoxed' => false, 'canClear' => true]];
        $this->assertFalse($this->service()->shouldAsk());

        $this->tomorrow['planned'] = [];
        $this->tomorrow['suggestions'] = [];
        $this->assertFalse($this->service()->shouldAsk(), 'nothing they could plan');
    }

    public function test_it_can_be_switched_off_by_the_person_and_the_workspace(): void
    {
        $this->on = false;
        $this->assertFalse($this->service()->shouldAsk());

        $this->on = true;
        $this->workspaceOn = false;
        $this->assertFalse($this->service()->shouldAsk());
    }

    public function test_closing_it_lasts_for_the_persons_day(): void
    {
        $this->service()->closeForToday();
        $this->assertSame('2026-11-24', reset($this->states), 'their day, not the UTC one');
        $this->setClock('2026-11-24 20:00');
        $this->assertFalse($this->service()->shouldAsk());

        $this->setClock('2026-11-25 15:00');
        $this->assertTrue($this->service()->shouldAsk());
    }

    public function test_the_panel_says_why_each_to_do_is_there(): void
    {
        $this->tomorrow['planned'] = [
            $this->task(2) + ['timeBoxed' => false, 'canClear' => true],
            ['editFrom' => '2026-11-25 18:00:00'] + $this->task(3) + ['timeBoxed' => true, 'canClear' => false],
        ];
        $this->tomorrow['suggestions'] = [
            $this->task(1, 'due_tomorrow'),
            $this->task(4, 'due_soon', '2026-11-27'),
            $this->task(5, 'other'),
        ];

        $panel = $this->service()->getPanel();

        $this->assertSame('Wed 25', $panel['day']);
        $this->assertSame(['Spring workshop', format('2026-11-25 18:00:00')->time().' · Spring workshop'], array_column($panel['planned'], 'why'));
        $this->assertSame([true, false], array_column($panel['planned'], 'canClear'));
        $this->assertSame(['Due tomorrow · Spring workshop', 'Due by Fri · Spring workshop', 'Spring workshop'], array_column($panel['suggestions'], 'why'));
    }

    public function test_with_weekly_planner_the_dialog_links_to_the_planner_only(): void
    {
        $this->planner = true;
        $panel = $this->service()->getPanel();
        $this->assertStringEndsWith('/my-week/show', $panel['plannerUrl']);
        $this->assertNull($panel['calendarUrl']);

        $this->tomorrow['day'] = '2026-11-30'; // a Monday: the planner's next week
        $this->assertStringEndsWith('/my-week/show?week=1', $this->service()->getPanel()['plannerUrl']);
    }

    public function test_without_weekly_planner_the_dialog_links_to_the_calendar_on_that_day(): void
    {
        $panel = $this->service()->getPanel();
        $this->assertNull($panel['plannerUrl']);
        $this->assertStringEndsWith('/calendar/showMyCalendar?date=2026-11-25', $panel['calendarUrl']);
    }

    public function test_there_is_no_calendar_link_when_the_calendar_does_not_show_the_picks(): void
    {
        $this->showsPlannedDays = false;
        $this->assertNull($this->service()->getPanel()['calendarUrl'], 'planned days are turned off');

        $this->showsPlannedDays = true;
        $this->mayOpenCalendar = false;
        $this->assertNull($this->service()->getPanel()['calendarUrl'], 'they may not open the calendar');
    }

    public function test_picks_are_saved_for_the_persons_tomorrow(): void
    {
        $this->setClock('2026-11-24 23:30'); // the 25th in UTC

        $this->service()->add(4);
        $this->service()->remove(4);
        $this->assertSame([['plan', 4, '2026-11-25'], ['clear', 4]], $this->changes);
    }

    public function test_a_day_shown_before_midnight_is_not_tomorrow_after_it(): void
    {
        $this->setClock('2026-11-24 23:59');
        $this->assertTrue($this->service()->isTomorrow('2026-11-25'));

        $this->setClock('2026-11-25 00:01');
        $this->assertFalse($this->service()->isTomorrow('2026-11-25'));
    }

    public function test_a_new_to_do_is_planned_for_tomorrow(): void
    {
        $this->service()->addNew('  Call the venue ', 3);

        [, $params] = $this->changes[0];
        $this->assertSame(['Call the venue', 3], [$params['headline'], $params['projectId']]);
        $this->assertSame('2026-11-25 08:00:00', $params['editFrom']->setTimezone('UTC')->format('Y-m-d H:i:s'), 'midnight in Los Angeles');
    }

    public function test_a_new_to_do_needs_a_name_and_an_offered_project(): void
    {
        foreach ([['  ', 3], ['Call the venue', 0], ['Call the venue', 9]] as [$headline, $projectId]) {
            try {
                $this->service()->addNew($headline, $projectId);
                $this->fail('Expected a refusal');
            } catch (ValidationException) {
                $this->assertSame([], $this->changes);
            }
        }

        $this->created = ['status' => 'error', 'message' => 'Headline Missing'];
        $this->expectException(ValidationException::class);
        $this->service()->addNew('Call the venue', 3);
    }

    private function setClock(string $local): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse($local, self::TZ)->utc());
        app()->forgetInstance(DateTimeHelper::class);
    }

    private function service(): QuickPlan
    {
        $strings = parse_ini_file(APP_ROOT.'/app/Language/en-US.ini', false, INI_SCANNER_RAW);

        $quickPlan = new QuickPlan(
            $this->make(Suggestions::class, ['forTomorrow' => fn (): array => $this->tomorrow]),
            $this->make(Planning::class, [
                'planTaskForDay' => function (int $taskId, string $date): array {
                    $this->changes[] = ['plan', $taskId, $date];

                    return [];
                },
                'clearTaskPlan' => function (int $taskId): bool {
                    $this->changes[] = ['clear', $taskId];

                    return true;
                },
            ]),
            $this->make(Tickets::class, ['quickAddTicket' => function (array $params): int|array {
                $this->changes[] = ['new', $params];

                return $this->created;
            }]),
            $this->make(Projects::class, ['getProjectsAssignedToUser' => [], 'todoProjects' => [], 'whereAllowed' => [['id' => '3', 'name' => 'Spring workshop']]]),
            $this->make(Users::class, ['getWorkHours' => fn (): array => $this->hours]),
            $this->make(Plugins::class, ['isEnabled' => fn (): bool => $this->planner]),
            $this->make(Calendar::class, ['getShowPlannedDays' => fn (): bool => $this->showsPlannedDays]),
            $this->make(ReminderSettings::class, ['workspaceEnabled' => fn (): bool => $this->workspaceOn, 'quickPlanOn' => fn (): bool => $this->on]),
            $this->make(UiState::class, [
                'get' => fn (string $name) => $this->states[$name] ?? null,
                'set' => function (string $name, string $value): void {
                    $this->states[$name] = $value;
                },
            ]),
            $this->make(Language::class, ['__' => fn (string $key) => $strings[$key] ?? $key]),
        );
        $quickPlan->setPermissionService($this->make(PermissionService::class, [
            'currentUserCan' => fn (string $permission): bool => $permission === CalendarPermissions::VIEW && $this->mayOpenCalendar,
        ]));

        return $quickPlan;
    }

    /**
     * @return array<string, mixed>
     */
    private function task(int $id, string $reason = 'other', ?string $dueDay = null): array
    {
        return ['id' => $id, 'headline' => 'To-do '.$id, 'projectName' => 'Spring workshop', 'editFrom' => null, 'reason' => $reason, 'dueDay' => $dueDay];
    }
}

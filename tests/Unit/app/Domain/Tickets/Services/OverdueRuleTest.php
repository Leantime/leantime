<?php

namespace Unit\app\Domain\Tickets\Services;

use Carbon\CarbonImmutable;
use Leantime\Core\Language;
use Leantime\Core\Support\DateTimeHelper;
use Leantime\Domain\Clients\Services\Clients;
use Leantime\Domain\Comments\Services\Comments;
use Leantime\Domain\Goalcanvas\Services\Goalcanvas;
use Leantime\Domain\Projects\Services\Projects;
use Leantime\Domain\Setting\Repositories\Setting;
use Leantime\Domain\Sprints\Services\Sprints;
use Leantime\Domain\Tickets\Repositories\TicketHistory;
use Leantime\Domain\Tickets\Repositories\Tickets as TicketRepository;
use Leantime\Domain\Tickets\Services\Tickets;
use Leantime\Domain\Timesheets\Repositories\Timesheets as TimesheetRepository;
use Leantime\Domain\Timesheets\Services\Timesheets;
use Unit\TestCase;

/**
 * My To-Dos, the board's due-date groups and the swimlane alerts decide "overdue" the same
 * way: on the person's own day (dates are UTC in the database, local in the UI), and never for
 * a done to-do.
 */
class OverdueRuleTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        session()->forget('usersettings.timezone');
        app()->forgetInstance(DateTimeHelper::class);

        parent::tearDown();
    }

    private function atLocalTime(string $timezone, string $localNow): void
    {
        session(['usersettings.timezone' => $timezone]);
        app()->forgetInstance(DateTimeHelper::class);
        CarbonImmutable::setTestNow(CarbonImmutable::parse($localNow, $timezone));
    }

    /**
     * @dataProvider dayBoundaries
     */
    public function test_my_todos_board_groups_and_swimlane_alerts_agree(string $timezone, string $stored, string $localNow, bool $overdue): void
    {
        $this->atLocalTime($timezone, $localNow);
        $service = $this->service();

        $groupKey = $this->invokePrivate($service, 'getGroupKeyForTicket', ['id' => 1, 'dateToFinish' => $stored], 'time');
        $bucket = $this->invokePrivate($service, 'getDueDateBucket', $stored, dtHelper()->userNow()->startOfDay());
        $alert = $service->getStatusBreakdownBySwimlane(
            [['id' => 'lane', 'label' => 'Lane', 'items' => [['status' => 3, 'dateToFinish' => $stored, 'modified' => $stored]]]],
            [3 => ['name' => 'New', 'statusType' => 'NEW']]
        )['lane']['timeAlert'];

        $this->assertSame($overdue, $groupKey === 'overdue', 'My To-Dos group');
        $this->assertSame($overdue, $bucket === 'overdue', 'Board due-date group');
        $this->assertSame($overdue, $alert === 'overdue', 'Swimlane alert');
    }

    public static function dayBoundaries(): array
    {
        return [
            'Los Angeles, the morning after the due day' => ['America/Los_Angeles', '2026-12-22 07:59:59', '2026-12-22 07:00:00', true],
            'Los Angeles, due at 2:59 pm today, now 6 pm' => ['America/Los_Angeles', '2026-12-21 22:59:59', '2026-12-21 18:00:00', false],
            'Berlin, just after midnight' => ['Europe/Berlin', '2026-12-21 22:59:59', '2026-12-22 00:30:00', true],
            'Berlin, late on the due day' => ['Europe/Berlin', '2026-12-21 22:59:59', '2026-12-21 23:30:00', false],
            'Tokyo, the morning after the due day' => ['Asia/Tokyo', '2026-12-21 14:59:59', '2026-12-22 08:00:00', true],
            'Tokyo, evening of the due day' => ['Asia/Tokyo', '2026-12-21 14:59:59', '2026-12-21 20:00:00', false],
        ];
    }

    public function test_a_done_to_do_does_not_make_its_lane_overdue(): void
    {
        $this->atLocalTime('Europe/Berlin', '2026-12-28 09:00:00');

        $lanes = $this->service()->getStatusBreakdownBySwimlane(
            [
                ['id' => 'done', 'label' => 'Done', 'items' => [['status' => 0, 'dateToFinish' => '2026-12-21 22:59:59', 'modified' => '2026-12-28 08:00:00']]],
                ['id' => 'program', 'label' => 'Program', 'items' => [['statusType' => 'DONE', 'dateToFinish' => '2026-12-21 22:59:59', 'modified' => '2026-12-28 08:00:00']]],
                ['id' => 'open', 'label' => 'Open', 'items' => [['status' => 3, 'dateToFinish' => '2026-12-21 22:59:59', 'modified' => '2026-12-28 08:00:00']]],
            ],
            [0 => ['name' => 'Done', 'statusType' => 'DONE'], 3 => ['name' => 'New', 'statusType' => 'NEW']]
        );

        $this->assertNull($lanes['done']['timeAlert']);
        $this->assertNull($lanes['program']['timeAlert']);
        $this->assertSame('overdue', $lanes['open']['timeAlert']);
    }

    public function test_a_done_to_do_on_a_program_board_or_in_a_hidden_column_is_not_overdue(): void
    {
        $this->atLocalTime('Europe/Berlin', '2026-12-28 09:00:00');
        $service = $this->service(['getStateLabels' => fn ($projectId = null) => [
            0 => ['name' => 'Done', 'statusType' => 'DONE'],
            3 => ['name' => 'New', 'statusType' => 'NEW'],
        ]]);
        $due = '2026-12-21 22:59:59';
        $modified = '2026-12-28 08:00:00';

        // Program boards annotate rows with a lowercase type.
        $program = $service->getStatusBreakdownBySwimlane(
            [['id' => 'lane', 'label' => 'Lane', 'items' => [['statusType' => 'done', 'dateToFinish' => $due, 'modified' => $modified]]]],
            ['DONE' => 'Done', 'NEW' => 'New'],
            'statusType'
        );
        $this->assertNull($program['lane']['timeAlert']);

        // Done is hidden from the board, so its column (and type) isn't passed in.
        $hidden = $service->getStatusBreakdownBySwimlane(
            [
                ['id' => 'done', 'label' => 'Done', 'items' => [['status' => 0, 'projectId' => 5, 'dateToFinish' => $due, 'modified' => $modified]]],
                ['id' => 'open', 'label' => 'Open', 'items' => [['status' => 3, 'projectId' => 5, 'dateToFinish' => $due, 'modified' => $modified]]],
            ],
            [3 => ['name' => 'New', 'statusType' => 'NEW']]
        );
        $this->assertNull($hidden['done']['timeAlert']);
        $this->assertSame('overdue', $hidden['open']['timeAlert']);
    }

    public function test_this_week_ends_on_the_persons_last_day_of_the_week(): void
    {
        // Saturday Dec 26, 11 pm in Los Angeles is already Sunday Dec 27 in UTC, where a new
        // week has started. Weeks start on Sunday in English.
        $this->atLocalTime('America/Los_Angeles', '2026-12-26 23:00:00');
        $service = $this->service();

        // Due Saturday Dec 26 (stored at the end of that day in Los Angeles): today.
        $this->assertSame('thisWeek', $this->invokePrivate($service, 'getGroupKeyForTicket', ['id' => 1, 'dateToFinish' => '2026-12-27 07:59:59'], 'time'));
        // Due Sunday Dec 27: next week.
        $this->assertSame('later', $this->invokePrivate($service, 'getGroupKeyForTicket', ['id' => 1, 'dateToFinish' => '2026-12-28 07:59:59'], 'time'));
    }

    private function invokePrivate(Tickets $service, string $method, mixed ...$arguments): mixed
    {
        $reflection = new \ReflectionMethod(Tickets::class, $method);
        $reflection->setAccessible(true);

        return $reflection->invoke($service, ...$arguments);
    }

    /**
     * @param  array<string, mixed>  $repository  Stubbed repository methods.
     */
    private function service(array $repository = []): Tickets
    {
        return new Tickets(
            language: $this->make(Language::class),
            ticketRepository: $this->make(TicketRepository::class, $repository),
            timesheetsRepo: $this->make(TimesheetRepository::class),
            settingsRepo: $this->make(Setting::class),
            projectService: $this->make(Projects::class),
            timesheetService: $this->make(Timesheets::class),
            sprintService: $this->make(Sprints::class),
            ticketHistoryRepo: $this->make(TicketHistory::class),
            goalcanvasService: $this->make(Goalcanvas::class),
            dateTimeHelper: $this->make(DateTimeHelper::class),
            commentService: $this->make(Comments::class),
            clientService: $this->make(Clients::class),
            projectModules: $this->allModulesOn(),
        );
    }
}

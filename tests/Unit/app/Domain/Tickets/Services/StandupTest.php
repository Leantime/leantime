<?php

namespace Unit\app\Domain\Tickets\Services;

use Carbon\CarbonImmutable;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Core\Modules\ProjectModules;
use Leantime\Core\Support\DateTimeHelper;
use Leantime\Domain\Comments\Permissions\CommentsPermissions;
use Leantime\Domain\Comments\Repositories\Comments as CommentRepository;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Tickets\Models\Tickets as TicketModel;
use Leantime\Domain\Tickets\Repositories\TicketHistory;
use Leantime\Domain\Tickets\Repositories\Tickets as TicketRepository;
use Leantime\Domain\Tickets\Services\Standup;
use Leantime\Domain\Timesheets\Permissions\TimesheetsPermissions;
use Leantime\Domain\Timesheets\Services\Timesheets as TimesheetService;
use Unit\TestCase;

/**
 * getStandup(): a project's standup or weekly summary in one read. The clock is fixed at
 * Wednesday 2026-11-25 14:00 in New York (19:00 UTC).
 */
final class StandupTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private const TZ = 'America/New_York';

    /** Default status labels: 3 New, 1 Blocked, 4 In Progress, 2 Waiting for Approval, 0 Done, -1 Archived. */
    private const LABELS = [
        3 => ['name' => 'New', 'statusType' => 'NEW', 'sortKey' => 1],
        1 => ['name' => 'Blocked', 'statusType' => 'INPROGRESS', 'sortKey' => 2],
        4 => ['name' => 'In Progress', 'statusType' => 'INPROGRESS', 'sortKey' => 3],
        2 => ['name' => 'Waiting for Approval', 'statusType' => 'INPROGRESS', 'sortKey' => 4],
        0 => ['name' => 'Done', 'statusType' => 'DONE', 'sortKey' => 5],
        -1 => ['name' => 'Archived', 'statusType' => 'DONE', 'sortKey' => 6],
    ];

    /** @var list<array<string, mixed>> Status history rows the repository returns. */
    private array $events = [];

    /** @var array<int, array<string, mixed>> Current ticket rows by id (for the done list). */
    private array $ticketsById = [];

    /** @var list<array<string, mixed>> Open to-dos of the project. */
    private array $open = [];

    /** @var array<int, array<string, mixed>> Latest comment per ticket id. */
    private array $latestComments = [];

    /** @var list<array<string, mixed>> Project updates (newest first). */
    private array $updates = [];

    /** @var array{0: string, 1: string}|null The UTC period the updates were read for. */
    private ?array $updatesPeriod = null;

    /** @var list<array<string, mixed>> Timesheet entries. */
    private array $timeEntries = [];

    /** @var array<string, mixed>|null The arguments the timesheet service was called with. */
    private ?array $timeCall = null;

    private bool $canManageTime = true;

    private bool $timeModuleOn = true;

    private bool $canViewProject = true;

    private bool $canViewComments = true;

    private bool $latestCommentsRead = false;

    /** @var list<TicketModel> Milestones the repository returns (flat). */
    private array $milestoneRows = [];

    /** @var list<array<string, mixed>> To-dos of the milestones (one search for all). */
    private array $milestoneTasks = [];

    /** @var array<string, mixed>|null The criteria of that search. */
    private ?array $milestoneSearch = null;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-25 19:00:00', 'UTC'));
        session([
            'userdata' => ['id' => 7, 'role' => 'editor', 'name' => 'Editor'],
            'usersettings.timezone' => self::TZ,
        ]);
        app()->forgetInstance(DateTimeHelper::class);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        app()->forgetInstance(DateTimeHelper::class);

        parent::tearDown();
    }

    public function test_done_means_moved_to_done_in_the_period_not_just_edited(): void
    {
        $this->ticketsById = [
            10 => $this->ticket(10, status: 0, editorId: 5),  // finished in the period
            11 => $this->ticket(11, status: 0, editorId: 5),  // finished earlier, only edited now
            12 => $this->ticket(12, status: -1, editorId: 5), // archived in the period
            13 => $this->ticket(13, status: 4, editorId: 5),  // done, then reopened
        ];
        $this->events = [
            $this->event(13, '4', '2026-11-25 15:00:00', 6),
            $this->event(10, '0', '2026-11-24 20:00:00', 6),
            $this->event(13, '0', '2026-11-24 18:00:00', 6),
            $this->event(12, '-1', '2026-11-24 17:00:00', 6),
            $this->event(10, '4', '2026-11-24 13:00:00', 5),
            $this->event(11, '3', '2026-11-24 12:00:00', 5), // a status change, but not into Done
        ];

        $done = $this->service()->getStandup(4, '2026-11-24T00:00:00', '2026-11-25T23:59:59')['done'];

        $this->assertSame([10], array_column($done, 'id'));
        $this->assertSame('Ada Lovelace', $done[0]['assignee']);
        $this->assertSame('Ben Example', $done[0]['closedBy']);
        $this->assertSame('2026-11-24T15:00:00-05:00', $done[0]['closedAt']);
    }

    public function test_done_counts_a_to_do_moved_on_to_another_done_status_after_the_period(): void
    {
        // Closed into Done in the period, archived afterwards: the period's history still shows it closing.
        $this->ticketsById = [40 => $this->ticket(40, status: -1, editorId: 5)];
        $this->events = [$this->event(40, '0', '2026-11-24 20:00:00', 6)];

        $done = $this->service()->getStandup(4, '2026-11-24T00:00:00', '2026-11-25T23:59:59')['done'];

        $this->assertSame([40], array_column($done, 'id'));
        $this->assertSame('Done', $done[0]['status']);
    }

    public function test_dates_with_an_offset_are_read_in_the_persons_timezone(): void
    {
        $period = $this->service()->getStandup(4, '2026-11-24T05:00:00Z', '2026-11-25T04:59:59Z')['period'];

        $this->assertSame('2026-11-24T00:00:00-05:00', $period['since']);
        $this->assertSame('2026-11-24T23:59:59-05:00', $period['until']);
        $this->assertSame(self::TZ, $period['timezone']);
    }

    public function test_open_milestones_under_a_done_parent_are_kept_and_sorted_by_end(): void
    {
        // The repository's flat list: the parent (done) isn't in it, its open children are.
        $this->milestoneRows = [
            $this->milestone(51, 'Launch', parentId: 50, end: '2026-12-10 05:00:00'),
            $this->milestone(52, 'Beta', parentId: 50, end: '2026-11-20 05:00:00'),
            $this->milestone(53, 'Someday', parentId: 0, end: null),
        ];

        $milestones = $this->service()->getStandup(4)['milestones'];

        $this->assertSame([52, 51, 53], array_column($milestones, 'id'));
        // One search for all milestones, across every sprint.
        $this->assertSame('51,52,53', $this->milestoneSearch['milestone']);
        $this->assertSame('', $this->milestoneSearch['sprint']);
        $this->assertTrue($milestones[0]['pastEnd']);
        $this->assertSame('2026-12-10', $milestones[1]['end']);
    }

    public function test_milestone_progress_weighs_effort_and_priority_of_done_to_dos(): void
    {
        $this->milestoneRows = [$this->milestone(60, 'Release', parentId: 0, end: '2026-12-10 05:00:00')];
        $this->milestoneTasks = [
            ['id' => 1, 'milestoneid' => 60, 'status' => 0, 'storypoints' => 3, 'priority' => 3], // done: 4.5
            ['id' => 2, 'milestoneid' => 60, 'status' => 4, 'storypoints' => 3, 'priority' => 3], // open: 4.5
            ['id' => 3, 'milestoneid' => 99, 'status' => 0, 'storypoints' => 8, 'priority' => 1], // another milestone
        ];

        $this->assertSame(50.0, $this->service()->getStandup(4)['milestones'][0]['progress']);
    }

    public function test_comments_and_project_updates_need_comments_view(): void
    {
        $this->canViewComments = false;
        $this->open = [$this->openTicket(21, status: 1)];
        $this->latestComments = [21 => ['text' => 'Secret', 'date' => '2026-11-24 15:30:00', 'firstname' => 'Chloe', 'lastname' => 'Example']];
        $this->updates = [['id' => 3, 'date' => '2026-11-25 13:00:00', 'status' => 'green', 'text' => 'Secret', 'firstname' => 'Ada', 'lastname' => 'Lovelace']];

        $standup = $this->service()->getStandup(4);

        $this->assertNull($standup['open'][0]['tasks'][0]['latestComment']);
        $this->assertSame([], $standup['projectUpdates']);
        $this->assertFalse($this->latestCommentsRead);

        $this->expectException(AuthorizationException::class);
        $this->service()->getProjectUpdates(4);
    }

    public function test_the_period_is_sent_to_the_database_in_utc(): void
    {
        $seen = null;
        $history = $this->make(TicketHistory::class, [
            'getStatusChangesInProject' => function ($projectId, $from, $to) use (&$seen): array {
                $seen = [$from, $to];

                return [];
            },
            'getUserNames' => fn (): array => [],
        ]);

        $this->service(history: $history)->getStandup(4, '2026-11-24T09:00:00', '2026-11-25T09:00:00');

        $this->assertSame(['2026-11-24 14:00:00', '2026-11-25 14:00:00'], $seen);
    }

    public function test_open_work_is_grouped_by_in_progress_status_with_hours_and_the_latest_comment(): void
    {
        $this->open = [
            $this->openTicket(20, status: 4, hours: '1.50'),
            $this->openTicket(21, status: 1),
            $this->openTicket(22, status: 3), // New: not in the standup's open work
            $this->openTicket(23, status: 2),
        ];
        $this->latestComments = [
            21 => ['text' => '<p>Waiting on the <strong>vendor</strong> &amp; legal.</p>', 'date' => '2026-11-24 15:30:00', 'firstname' => 'Chloe', 'lastname' => 'Example'],
        ];

        $open = $this->service()->getStandup(4)['open'];

        $this->assertSame(['Blocked', 'In Progress', 'Waiting for Approval'], array_column($open, 'status'));
        $this->assertSame(21, $open[0]['tasks'][0]['id']);
        $this->assertSame('Waiting on the vendor & legal.', $open[0]['tasks'][0]['latestComment']['text']);
        $this->assertSame('Chloe Example', $open[0]['tasks'][0]['latestComment']['author']);
        $this->assertSame(1.5, $open[1]['tasks'][0]['hoursLogged']);
        $this->assertNull($open[1]['tasks'][0]['latestComment']);
    }

    public function test_coming_up_covers_the_next_seven_days_and_overdue_is_separate(): void
    {
        $this->open = [
            $this->openTicket(30, status: 3, due: '2026-11-24 04:59:59'), // Nov 23 in New York: overdue
            $this->openTicket(31, status: 4, due: '2026-11-26 04:59:59'), // Nov 25 (today)
            $this->openTicket(32, status: 3, due: '2026-12-03 04:59:59'), // Dec 2: day 7
            $this->openTicket(33, status: 3, due: '2026-12-04 04:59:59'), // Dec 3: too far
            $this->openTicket(34, status: 3, due: '0000-00-00 00:00:00'), // no due date
        ];

        $standup = $this->service()->getStandup(4);

        $this->assertSame([31, 32], array_column($standup['comingUp'], 'id'));
        $this->assertSame(['2026-11-25', '2026-12-02'], array_column($standup['comingUp'], 'due'));
        $this->assertSame([30], array_column($standup['overdue'], 'id'));
        $this->assertSame('New', $standup['overdue'][0]['status']);
    }

    public function test_project_updates_are_those_posted_in_the_period(): void
    {
        $this->updates = [
            ['id' => 3, 'date' => '2026-11-25 13:00:00', 'status' => 'yellow', 'text' => '<p>Decided to ship Friday.</p>', 'firstname' => 'Ada', 'lastname' => 'Lovelace'],
            ['id' => 2, 'date' => '2026-11-23 12:00:00', 'status' => 'green', 'text' => 'Older', 'firstname' => 'Ada', 'lastname' => 'Lovelace'],
        ];

        $updates = $this->service()->getStandup(4, '2026-11-24T00:00:00')['projectUpdates'];

        $this->assertSame([3], array_column($updates, 'id'));
        // The period goes to the database query in UTC, so old updates are never loaded.
        $this->assertSame(CarbonImmutable::parse('2026-11-24 00:00:00', self::TZ)->utc()->format('Y-m-d H:i:s'), $this->updatesPeriod[0]);
        $this->assertSame('Decided to ship Friday.', $updates[0]['text']);
        $this->assertSame('yellow', $updates[0]['status']);
    }

    public function test_time_is_everyones_with_timesheets_manage(): void
    {
        $this->timeEntries = [
            ['userId' => 5, 'firstname' => 'Ada', 'lastname' => 'Lovelace', 'hours' => '1.5'],
            ['userId' => 6, 'firstname' => 'Ben', 'lastname' => 'Example', 'hours' => '3'],
            ['userId' => 5, 'firstname' => 'Ada', 'lastname' => 'Lovelace', 'hours' => '2'],
        ];

        $time = $this->service()->getStandup(4)['time'];

        $this->assertSame('everyone', $time['scope']);
        $this->assertNull($this->timeCall['userId']);
        $this->assertSame([['userId' => 5, 'name' => 'Ada Lovelace', 'hours' => 3.5], ['userId' => 6, 'name' => 'Ben Example', 'hours' => 3.0]], $time['byPerson']);
        $this->assertSame(6.5, $time['total']);
        // Whole days of the period (Tuesday, the previous working day, through today), in UTC.
        $this->assertSame(['2026-11-24', '2026-11-25'], [$time['from'], $time['to']]);
        $this->assertSame('2026-11-24 05:00:00', $this->timeCall['dateFrom']->format('Y-m-d H:i:s'));
    }

    public function test_time_is_only_your_own_without_timesheets_manage(): void
    {
        $this->canManageTime = false;

        $time = $this->service()->getStandup(4)['time'];

        $this->assertSame('you', $time['scope']);
        $this->assertSame(7, $this->timeCall['userId']);
    }

    public function test_time_is_off_when_the_project_switched_time_tracking_off(): void
    {
        $this->timeModuleOn = false;

        $time = $this->service()->getStandup(4)['time'];

        $this->assertSame('off', $time['scope']);
        $this->assertNull($this->timeCall);
    }

    public function test_someone_who_cannot_view_the_project_is_refused(): void
    {
        $this->canViewProject = false;

        $this->expectException(AuthorizationException::class);

        $this->service()->getStandup(4);
    }

    public function test_bad_periods_are_refused(): void
    {
        foreach ([['2026-11-25T00:00:00', '2026-11-24T00:00:00'], ['2026-01-01T00:00:00', '2026-11-25T00:00:00'], ['next tuesday', null]] as [$since, $until]) {
            try {
                $this->service()->getStandup(4, $since, $until);
                $this->fail("Accepted since={$since} until={$until}");
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_previous_working_day_skips_the_weekend(): void
    {
        $monday = CarbonImmutable::parse('2026-11-30 08:00:00', self::TZ);
        $wednesday = CarbonImmutable::parse('2026-11-25 08:00:00', self::TZ);

        $this->assertSame('2026-11-27 00:00', Standup::previousWorkingDay($monday)->format('Y-m-d H:i'));
        $this->assertSame('2026-11-24 00:00', Standup::previousWorkingDay($wednesday)->format('Y-m-d H:i'));
    }

    private function service(?TicketHistory $history = null): Standup
    {
        $test = $this;

        $service = new Standup(
            $this->make(TicketRepository::class, [
                'getAllMilestones' => fn () => $test->milestoneRows,
                'getStateLabels' => fn (): array => self::LABELS,
                'getAllBySearchCriteria' => function (array $criteria) use ($test) {
                    if (isset($criteria['milestone'])) {
                        $test->milestoneSearch = $criteria;

                        return $test->milestoneTasks;
                    }

                    return $test->open;
                },
                'getTicketsByIdsWithinProjects' => fn (array $ids): array => array_values(array_intersect_key($test->ticketsById, array_flip($ids))),
            ]),
            $history ?? $this->make(TicketHistory::class, [
                'getStatusChangesInProject' => fn () => $test->events,
                'getUserNames' => fn (array $ids): array => array_intersect_key([5 => 'Ada Lovelace', 6 => 'Ben Example'], array_flip($ids)),
            ]),
            $this->make(CommentRepository::class, [
                'getLatestComments' => function () use ($test) {
                    $test->latestCommentsRead = true;

                    return $test->latestComments;
                },
                'getCommentsBetween' => function (string $module, int $projectId, string $from, string $until) use ($test): array {
                    $test->updatesPeriod = [$from, $until];

                    // The repository applies the period; the stub does the same.
                    return array_values(array_filter($test->updates, fn (array $u): bool => $u['date'] >= $from && $u['date'] <= $until));
                },
            ]),
            $this->make(TimesheetService::class, [
                'getAll' => function ($dateFrom, $dateTo, $projectId = -1, $kind = 'all', $userId = null) use ($test) {
                    $test->timeCall = compact('dateFrom', 'dateTo', 'projectId', 'kind', 'userId');

                    return $test->timeEntries;
                },
            ]),
            $this->make(ProjectService::class, ['getProject' => fn (): array => ['id' => 4, 'name' => 'Website']]),
            $this->make(ProjectModules::class, ['isEnabled' => fn () => $test->timeModuleOn]),
        );

        $service->setPermissionService($this->make(PermissionService::class, [
            'currentUserCan' => fn (string $permission) => $test->allows($permission),
            'authorize' => function (string $permission) use ($test): void {
                if (! $test->allows($permission)) {
                    throw new AuthorizationException;
                }
            },
        ]));

        return $service;
    }

    /** Whether the stubbed person has $permission in the project. */
    private function allows(string $permission): bool
    {
        return match ($permission) {
            TimesheetsPermissions::MANAGE => $this->canManageTime,
            CommentsPermissions::VIEW => $this->canViewComments,
            default => $this->canViewProject,
        };
    }

    private function milestone(int $id, string $headline, int $parentId, ?string $end): TicketModel
    {
        $milestone = new TicketModel;
        $milestone->id = $id;
        $milestone->headline = $headline;
        $milestone->type = 'milestone';
        $milestone->milestoneid = $parentId;
        $milestone->editFrom = $end === null ? null : '2026-11-01 05:00:00';
        $milestone->editTo = $end;

        return $milestone;
    }

    /** @return array<string, mixed> */
    private function ticket(int $id, int $status, int $editorId): array
    {
        return ['id' => $id, 'headline' => "To-do {$id}", 'status' => $status, 'editorId' => $editorId, 'projectId' => 4];
    }

    /** @return array<string, mixed> */
    private function openTicket(int $id, int $status, string $hours = '0', string $due = '0000-00-00 00:00:00'): array
    {
        return [
            'id' => $id, 'headline' => "To-do {$id}", 'status' => $status, 'type' => 'task', 'projectId' => 4,
            'editorFirstname' => 'Ada', 'editorLastname' => 'Lovelace', 'bookedHours' => $hours, 'dateToFinish' => $due,
        ];
    }

    /** @return array{ticketId: int, changeValue: string, dateModified: string, userId: int} */
    private function event(int $ticketId, string $value, string $date, int $userId): array
    {
        return ['ticketId' => $ticketId, 'changeValue' => $value, 'dateModified' => $date, 'userId' => $userId];
    }
}

<?php

namespace Unit\app\Domain\Timesheets\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Configuration\Environment as EnvironmentCore;
use Leantime\Core\Events\EventDispatcher;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Core\Language as LanguageCore;
use Leantime\Core\Modules\Contracts\StoresProjectModules;
use Leantime\Core\Modules\Module;
use Leantime\Core\Modules\ModuleRegistry;
use Leantime\Core\Modules\ProjectModules;
use Leantime\Core\Support\CarbonMacros;
use Leantime\Domain\Tickets\Models\Tickets as TicketModel;
use Leantime\Domain\Tickets\Repositories\Tickets as TicketRepository;
use Leantime\Domain\Timesheets\Events\TimeEntryCreated;
use Leantime\Domain\Timesheets\Events\TimerStarted;
use Leantime\Domain\Timesheets\Events\TimerStopped;
use Leantime\Domain\Timesheets\Permissions\TimesheetsPermissions;
use Leantime\Domain\Timesheets\Repositories\Timesheets as TimesheetRepository;
use Leantime\Domain\Timesheets\Services\Timesheets as TimesheetService;
use Leantime\Domain\Users\Repositories\Users as UserRepository;
use Unit\TestCase;

/**
 * Unit tests for the Timesheets service helpers extracted during the
 * thin-controller refactor (getUsersTickets, validateAndSaveTime,
 * resolveShowAllTicketFilter, getWeeklyTimesheetsWithTicketIds).
 */
final class TimesheetsServiceTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    protected function setUp(): void
    {
        parent::setUp();

        // Session values required by dtHelper() and Auth role checks.
        session(['usersettings.timezone' => 'UTC']);
        session(['usersettings.language' => 'en-US']);
        session(['usersettings.date_format' => 'Y-m-d']);
        session(['usersettings.time_format' => 'H:i']);
        session(['userdata.id' => 1]);

        $envMock = $this->make(EnvironmentCore::class, [
            'defaultTimezone' => 'UTC',
            'language' => 'en-US',
        ]);
        app()->instance(EnvironmentCore::class, $envMock);

        $langMock = $this->createMock(LanguageCore::class);
        $langMock->method('__')->willReturnCallback(function (string $index): string {
            $map = [
                'language.dateformat' => 'Y-m-d',
                'language.timeformat' => 'H:i',
            ];

            return $map[$index] ?? $index;
        });
        app()->instance(LanguageCore::class, $langMock);

        CarbonImmutable::mixin(new CarbonMacros('UTC', 'en-US', 'Y-m-d', 'H:i'));
    }

    /** Permission stub that grants everything (default for the non-authz helper tests). */
    private function allowingPermissions(): PermissionService
    {
        return $this->make(PermissionService::class, [
            'authorize' => fn (): null => null,
            'currentUserCan' => fn (): bool => true,
        ]);
    }

    /**
     * Permission stub that grants a specific allow-list of keys (others denied). Used to model a
     * non-manager (editor): timesheets.view/create/edit/delete granted, timesheets.manage denied.
     *
     * @param  array<int, string>  $granted
     */
    private function permissionsGranting(array $granted): PermissionService
    {
        return $this->make(PermissionService::class, [
            'authorize' => function (string $key) use ($granted): void {
                if (! in_array($key, $granted, true)) {
                    throw new AuthorizationException;
                }
            },
            'currentUserCan' => fn (string $key): bool => in_array($key, $granted, true),
        ]);
    }

    /**
     * Builds a real Timesheets service with each dependency stubbable and a permission service
     * (defaults to allow-all).
     */
    private function makeService(
        ?TimesheetRepository $timesheetsRepo = null,
        ?UserRepository $userRepo = null,
        ?TicketRepository $ticketRepo = null,
        ?PermissionService $perms = null,
        ?ProjectModules $projectModules = null,
    ): TimesheetService {
        $service = new TimesheetService(
            $timesheetsRepo ?? $this->make(TimesheetRepository::class),
            $userRepo ?? $this->make(UserRepository::class),
            $ticketRepo ?? $this->make(TicketRepository::class),
            $projectModules ?? $this->allModulesOn(),
        );
        $service->setPermissionService($perms ?? $this->allowingPermissions());

        return $service;
    }

    // Non-manager (editor) verb set: own-time keys, but NOT timesheets.manage.
    private const EDITOR_KEYS = [
        TimesheetsPermissions::VIEW,
        TimesheetsPermissions::CREATE,
        TimesheetsPermissions::EDIT,
        TimesheetsPermissions::DELETE,
    ];

    public function test_get_users_tickets_normalizes_false_to_empty_array(): void
    {
        $ticketRepo = $this->make(TicketRepository::class, [
            'getUsersTickets' => fn (): bool => false,
        ]);

        $result = $this->makeService(ticketRepo: $ticketRepo)->getUsersTickets(1, -1);

        $this->assertSame([], $result);
    }

    public function test_get_users_tickets_passes_through_array_result(): void
    {
        $tickets = [['id' => 5], ['id' => 9]];
        $ticketRepo = $this->make(TicketRepository::class, [
            'getUsersTickets' => fn (): array => $tickets,
        ]);

        $result = $this->makeService(ticketRepo: $ticketRepo)->getUsersTickets(1, -1);

        $this->assertSame($tickets, $result);
    }

    public function test_validate_and_save_time_returns_no_ticket_when_ticket_missing(): void
    {
        $addCalls = 0;
        $repo = $this->make(TimesheetRepository::class, [
            'addTime' => function () use (&$addCalls): bool {
                $addCalls++;

                return true;
            },
        ]);

        $values = $this->makeService(timesheetsRepo: $repo)->getDefaultTimeValues();
        $status = $this->makeService(timesheetsRepo: $repo)->validateAndSaveTime($values);

        $this->assertSame('NO_TICKET', $status);
        $this->assertSame(0, $addCalls, 'Invalid time must never reach the repository');
    }

    public function test_validate_and_save_time_returns_no_kind_when_kind_missing(): void
    {
        $service = $this->makeService();
        $values = $service->getDefaultTimeValues();
        $values['ticket'] = 3;
        $values['project'] = 2;

        $this->assertSame('NO_KIND', $service->validateAndSaveTime($values));
    }

    public function test_validate_and_save_time_returns_no_date_when_date_missing(): void
    {
        $service = $this->makeService();
        $values = $service->getDefaultTimeValues();
        $values['ticket'] = 3;
        $values['project'] = 2;
        $values['kind'] = 'DEVELOPMENT';

        $this->assertSame('NO_DATE', $service->validateAndSaveTime($values));
    }

    public function test_validate_and_save_time_returns_no_hours_when_hours_invalid(): void
    {
        $service = $this->makeService();
        $values = $service->getDefaultTimeValues();
        $values['ticket'] = 3;
        $values['project'] = 2;
        $values['kind'] = 'DEVELOPMENT';
        $values['date'] = '2026-05-29 00:00:00';
        $values['hours'] = 0;

        $this->assertSame('NO_HOURS', $service->validateAndSaveTime($values));
    }

    public function test_resolve_ticket_filter_returns_minus_one_when_no_filters(): void
    {
        $this->assertSame('-1', $this->makeService()->resolveShowAllTicketFilter(-1, -1, null));
    }

    public function test_resolve_ticket_filter_keeps_ticket_when_project_matches(): void
    {
        // Project 7 selected, ticket on project 7 -> keep the ticket filter.
        $this->assertSame('42', $this->makeService()->resolveShowAllTicketFilter(7, '42', 7));
    }

    public function test_resolve_ticket_filter_collapses_on_project_mismatch(): void
    {
        // Ticket belongs to project 3 but filter is project 7 -> mismatch -> '-1'.
        $this->assertSame('-1', $this->makeService()->resolveShowAllTicketFilter(7, '42', 3));
    }

    public function test_resolve_ticket_filter_collapses_when_no_project_selected(): void
    {
        // No project selected (-1) but a ticket filter set -> '-1'.
        $this->assertSame('-1', $this->makeService()->resolveShowAllTicketFilter(-1, '42', null));
    }

    public function test_resolve_ticket_filter_ignores_missing_ticket_project(): void
    {
        // Ticket not accessible (null project id) -> no mismatch, keep ticket filter.
        $this->assertSame('42', $this->makeService()->resolveShowAllTicketFilter(7, '42', null));
    }

    public function test_get_weekly_timesheets_with_ticket_ids_derives_existing_ids(): void
    {
        $fromDate = dtHelper()->userNow()->startOfWeek()->setToDbTimezone();
        $workDate = $fromDate->format('Y-m-d H:i:s');

        $rows = [
            [
                'ticketId' => 11,
                'kind' => 'DEVELOPMENT',
                'clientName' => 'Acme',
                'name' => 'Project A',
                'headline' => 'Task A',
                'workDate' => $workDate,
                'hours' => 2,
                'description' => 'work',
            ],
            [
                'ticketId' => 22,
                'kind' => 'TESTING',
                'clientName' => 'Acme',
                'name' => 'Project A',
                'headline' => 'Task B',
                'workDate' => $workDate,
                'hours' => 1,
                'description' => 'qa',
            ],
        ];

        $repo = $this->make(TimesheetRepository::class, [
            'getWeeklyTimesheets' => fn (): array => $rows,
        ]);

        $result = $this->makeService(timesheetsRepo: $repo)
            ->getWeeklyTimesheetsWithTicketIds(-1, $fromDate, 1);

        $this->assertArrayHasKey('timesheets', $result);
        $this->assertArrayHasKey('existingTicketIds', $result);
        $this->assertSame([11, 22], array_values($result['existingTicketIds']));
    }

    // ---------------------------------------------------------------------
    // Ownership / fail-closed authorization (session user id = 1).
    // ---------------------------------------------------------------------

    public function test_get_timesheet_returns_own_entry_for_editor(): void
    {
        $repo = $this->make(TimesheetRepository::class, [
            'getTimesheet' => fn (): array => ['id' => 5, 'userId' => 1, 'projectId' => 9],
        ]);

        $result = $this->makeService(timesheetsRepo: $repo, perms: $this->permissionsGranting(self::EDITOR_KEYS))->getTimesheet(5);

        $this->assertSame(5, $result['id']);
    }

    public function test_get_timesheet_soft_denies_another_users_entry_for_editor(): void
    {
        // Editor (no timesheets.manage) reading another user's entry → false, same as not-found.
        $repo = $this->make(TimesheetRepository::class, [
            'getTimesheet' => fn (): array => ['id' => 5, 'userId' => 2, 'projectId' => 9],
        ]);

        $result = $this->makeService(timesheetsRepo: $repo, perms: $this->permissionsGranting(self::EDITOR_KEYS))->getTimesheet(5);

        $this->assertFalse($result);
    }

    public function test_get_timesheet_returns_false_for_missing(): void
    {
        $repo = $this->make(TimesheetRepository::class, ['getTimesheet' => fn (): bool => false]);

        $this->assertFalse($this->makeService(timesheetsRepo: $repo)->getTimesheet(999));
    }

    public function test_update_invoices_requires_manage(): void
    {
        $updated = 0;
        $repo = $this->make(TimesheetRepository::class, [
            'updateInvoices' => function () use (&$updated): bool {
                $updated++;

                return true;
            },
        ]);

        $this->expectException(AuthorizationException::class);
        try {
            $this->makeService(timesheetsRepo: $repo, perms: $this->permissionsGranting(self::EDITOR_KEYS))->updateInvoices([1], [], []);
        } finally {
            $this->assertSame(0, $updated, 'Invoices must not be touched without timesheets.manage');
        }
    }

    public function test_get_all_for_own_user_needs_only_view(): void
    {
        $repo = $this->make(TimesheetRepository::class, ['getAll' => fn (): array => [['id' => 1]]]);

        $result = $this->makeService(timesheetsRepo: $repo, perms: $this->permissionsGranting(self::EDITOR_KEYS))
            ->getAll(dtHelper()->userNow(), dtHelper()->userNow(), userId: 1);

        $this->assertSame([['id' => 1]], $result);
    }

    public function test_get_all_for_another_user_requires_manage(): void
    {
        $repo = $this->make(TimesheetRepository::class, ['getAll' => fn (): array => [['id' => 1]]]);

        $this->expectException(AuthorizationException::class);
        $this->makeService(timesheetsRepo: $repo, perms: $this->permissionsGranting(self::EDITOR_KEYS))
            ->getAll(dtHelper()->userNow(), dtHelper()->userNow(), userId: 2);
    }

    public function test_get_all_for_all_users_requires_manage(): void
    {
        // userId null = the company-wide report → manager only.
        $repo = $this->make(TimesheetRepository::class, ['getAll' => fn (): array => [['id' => 1]]]);

        $this->expectException(AuthorizationException::class);
        $this->makeService(timesheetsRepo: $repo, perms: $this->permissionsGranting(self::EDITOR_KEYS))
            ->getAll(dtHelper()->userNow(), dtHelper()->userNow(), userId: null);
    }

    public function test_delete_time_denies_another_users_entry_for_editor(): void
    {
        $deleted = 0;
        $repo = $this->make(TimesheetRepository::class, [
            'getTimesheet' => fn (): array => ['id' => 5, 'userId' => 2],
            'deleteTime' => function () use (&$deleted): void {
                $deleted++;
            },
        ]);

        $result = $this->makeService(timesheetsRepo: $repo, perms: $this->permissionsGranting(self::EDITOR_KEYS))->deleteTime(5);

        $this->assertFalse($result);
        $this->assertSame(0, $deleted, "An editor must not delete another user's time");
    }

    public function test_delete_time_allows_own_entry_for_editor(): void
    {
        $deleted = 0;
        $repo = $this->make(TimesheetRepository::class, [
            'getTimesheet' => fn (): array => ['id' => 5, 'userId' => 1],
            'deleteTime' => function () use (&$deleted): void {
                $deleted++;
            },
        ]);

        $result = $this->makeService(timesheetsRepo: $repo, perms: $this->permissionsGranting(self::EDITOR_KEYS))->deleteTime(5);

        $this->assertTrue($result);
        $this->assertSame(1, $deleted);
    }

    public function test_users_ticket_hours_soft_denies_another_user_for_editor(): void
    {
        $loaded = 0;
        $repo = $this->make(TimesheetRepository::class, [
            'getUsersTicketHours' => function () use (&$loaded): int {
                $loaded++;

                return 7;
            },
        ]);

        // The ticket resolves to a project the caller is a member of (tickets.view granted).
        $ticketRepo = $this->make(TicketRepository::class, [
            'getTicket' => fn (): TicketModel => new TicketModel(['id' => 3, 'projectId' => 1]),
        ]);
        $perms = $this->permissionsGranting([...self::EDITOR_KEYS, 'tickets.view']);

        $result = $this->makeService(timesheetsRepo: $repo, ticketRepo: $ticketRepo, perms: $perms)->getUsersTicketHours(3, 2);

        $this->assertSame(0, $result);
        $this->assertSame(0, $loaded, "An editor must not read another user's ticket hours");
    }

    /**
     * The ticket-hour reads are keyed by a caller-supplied ticket id (and are @api), so they
     * must authorize tickets.view on the ticket's REAL project: a member of other projects
     * only must not learn hours for a ticket outside their projects.
     */
    public function test_ticket_hours_reads_deny_a_ticket_outside_the_callers_projects(): void
    {
        $repo = $this->make(TimesheetRepository::class, [
            'getLoggedHoursForTicket' => function (): void {
                $this->fail('hours must not be loaded for a ticket the caller cannot view');
            },
            'getEntryHoursOnTicket' => function (): void {
                $this->fail('hours must not be loaded for a ticket the caller cannot view');
            },
            'getUsersTicketHours' => function (): void {
                $this->fail('hours must not be loaded for a ticket the caller cannot view');
            },
            'getTicketPlanHours' => function (): void {
                $this->fail('plan hours must not be loaded before the ticket is authorized');
            },
        ]);
        $ticketRepo = $this->make(TicketRepository::class, [
            'getTicket' => fn (): TicketModel => new TicketModel(['id' => 3, 'projectId' => 9]),
        ]);
        // Editor verbs only — no tickets.view anywhere, i.e. not a member of project 9.
        $service = $this->makeService(timesheetsRepo: $repo, ticketRepo: $ticketRepo, perms: $this->permissionsGranting(self::EDITOR_KEYS));

        foreach (['getLoggedHoursForTicketByDate', 'getHoursPerDayForTicket', 'getSumLoggedHoursForTicket', 'getRemainingHours'] as $method) {
            try {
                $service->$method(3);
                $this->fail("$method must throw for a ticket outside the caller's projects");
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        }

        try {
            $service->getUsersTicketHours(3, 1);
            $this->fail("getUsersTicketHours must throw for a ticket outside the caller's projects");
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }
    }

    /** Midnight in Berlin is 23:00 UTC the day before: the entry belongs to the day the person picked. */
    public function test_hours_per_day_use_the_readers_own_days(): void
    {
        $repo = $this->make(TimesheetRepository::class, ['getEntryHoursOnTicket' => fn (): array => [
            ['workDate' => '2026-12-27 23:00:00', 'hours' => '1.50'],
            ['workDate' => '2026-12-27 10:00:00', 'hours' => '2'],
            ['workDate' => '2026-12-26 23:00:00', 'hours' => '0.25'],
            ['workDate' => '2026-12-01 10:00:00', 'hours' => '0'],
        ]]);
        $ticketRepo = $this->make(TicketRepository::class, ['getTicket' => fn (): TicketModel => new TicketModel(['id' => 3, 'projectId' => 9])]);
        CarbonImmutable::mixin(new CarbonMacros('Europe/Berlin', 'en-US', 'Y-m-d', 'H:i'));

        try {
            $days = $this->makeService(timesheetsRepo: $repo, ticketRepo: $ticketRepo)->getHoursPerDayForTicket(3);

            $this->assertSame(
                [['2026-12-28', 1.5], ['2026-12-27', 2.25]],
                array_map(fn (array $day): array => [$day['date']->formatDateForUser(), $day['hours']], $days)
            );
        } finally {
            CarbonImmutable::mixin(new CarbonMacros('UTC', 'en-US', 'Y-m-d', 'H:i'));
        }
    }

    public function test_users_tickets_soft_denies_another_user_for_editor(): void
    {
        $repo = $this->make(TimesheetRepository::class);
        $ticketRepo = $this->make(TicketRepository::class, ['getUsersTickets' => fn (): array => [['id' => 1]]]);

        $result = $this->makeService(timesheetsRepo: $repo, ticketRepo: $ticketRepo, perms: $this->permissionsGranting(self::EDITOR_KEYS))
            ->getUsersTickets(2, -1);

        $this->assertSame([], $result);
    }

    public function test_add_time_pins_non_manager_to_own_user(): void
    {
        $captured = null;
        $repo = $this->make(TimesheetRepository::class, [
            'addTime' => function ($values) use (&$captured): bool {
                $captured = $values;

                return true;
            },
        ]);

        $ticketRepo = $this->make(TicketRepository::class, [
            'getTicket' => fn (): TicketModel => new TicketModel(['id' => 3, 'projectId' => 1]),
        ]);

        // Editor (no manage) tries to log for user 2 → pinned to self (user 1).
        $this->makeService(timesheetsRepo: $repo, ticketRepo: $ticketRepo, perms: $this->permissionsGranting([...self::EDITOR_KEYS, 'tickets.view']))
            ->addTime(['userId' => 2, 'hours' => 1, 'ticket' => 3, 'kind' => 'DEVELOPMENT']);

        $this->assertSame(1, $captured['userId'], 'A non-manager must be pinned to their own userId');
    }

    /**
     * Timesheet capabilities are company-wide, so the WRITE paths must additionally fence the
     * ticket the time is booked on to a project the caller can view — otherwise any editor could
     * log/punch time onto another project's tickets by id.
     */
    public function test_time_writes_deny_a_ticket_outside_the_callers_projects(): void
    {
        $repo = $this->make(TimesheetRepository::class, [
            'addTime' => function (): void {
                $this->fail('time must not be added to a ticket the caller cannot view');
            },
            'upsertTimesheetEntry' => function (): void {
                $this->fail('time must not be upserted on a ticket the caller cannot view');
            },
            'updateTime' => function (): void {
                $this->fail('an entry must not be moved onto a ticket the caller cannot view');
            },
            'punchIn' => function (): void {
                $this->fail('the timer must not start on a ticket the caller cannot view');
            },
        ]);
        $ticketRepo = $this->make(TicketRepository::class, [
            'getTicket' => fn (): TicketModel => new TicketModel(['id' => 3, 'projectId' => 9]),
        ]);
        // Editor verbs only — no tickets.view, i.e. not a member of project 9.
        $service = $this->makeService(timesheetsRepo: $repo, ticketRepo: $ticketRepo, perms: $this->permissionsGranting(self::EDITOR_KEYS));

        $calls = [
            'logTime' => fn (): array|bool => $service->logTime(3, ['date' => '2026-01-01', 'hours' => 1, 'kind' => 'GENERAL_BILLABLE']),
            'upsertTime' => fn (): array|bool => $service->upsertTime(3, ['date' => '2026-01-01', 'hours' => 1, 'kind' => 'GENERAL_BILLABLE']),
            'addTime' => fn () => $service->addTime(['ticket' => 3, 'hours' => 1]),
            'updateTime' => fn () => $service->updateTime(['ticket' => 3, 'hours' => 1]),
            'punchIn' => fn () => $service->punchIn(3),
        ];

        foreach ($calls as $method => $call) {
            try {
                $call();
                $this->fail("$method must throw for a ticket outside the caller's projects");
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_stopping_a_timer_on_an_inaccessible_ticket_discards_it_without_booking(): void
    {
        $discarded = [];
        $repo = $this->make(TimesheetRepository::class, [
            'isClocked' => fn (): array => ['id' => 3],
            'punchOut' => function (): void {
                $this->fail('no time may be booked on a ticket the caller can no longer view');
            },
            'discardPunch' => function ($ticketId) use (&$discarded): bool {
                $discarded[] = $ticketId;

                return true;
            },
        ]);
        $ticketRepo = $this->make(TicketRepository::class, [
            'getTicket' => fn (): TicketModel => new TicketModel(['id' => 3, 'projectId' => 9]),
        ]);
        $service = $this->makeService(timesheetsRepo: $repo, ticketRepo: $ticketRepo, perms: $this->permissionsGranting(self::EDITOR_KEYS));

        $this->assertFalse($service->punchOut(3));
        $this->assertFalse($service->stopActiveTimer());
        $this->assertSame([3, 3], $discarded);
    }

    public function test_stopping_a_timer_on_an_accessible_ticket_books_time(): void
    {
        $repo = $this->make(TimesheetRepository::class, [
            'punchOut' => fn (): float => 1.5,
        ]);
        $ticketRepo = $this->make(TicketRepository::class, [
            'getTicket' => fn (): TicketModel => new TicketModel(['id' => 3, 'projectId' => 1]),
        ]);
        $service = $this->makeService(timesheetsRepo: $repo, ticketRepo: $ticketRepo, perms: $this->permissionsGranting([...self::EDITOR_KEYS, 'tickets.view']));

        $this->assertSame(1.5, $service->punchOut(3));
    }

    public function test_stopping_a_timer_without_the_create_capability_discards_it(): void
    {
        $discarded = 0;
        $repo = $this->make(TimesheetRepository::class, [
            'punchOut' => function (): void {
                $this->fail('no time may be booked once timesheets.create is revoked');
            },
            'discardPunch' => function () use (&$discarded): bool {
                $discarded++;

                return true;
            },
        ]);
        $ticketRepo = $this->make(TicketRepository::class, [
            'getTicket' => fn (): TicketModel => new TicketModel(['id' => 3, 'projectId' => 1]),
        ]);
        // Ticket still viewable, but timesheets.create was revoked.
        $service = $this->makeService(timesheetsRepo: $repo, ticketRepo: $ticketRepo, perms: $this->permissionsGranting([TimesheetsPermissions::VIEW, 'tickets.view']));

        $this->assertFalse($service->punchOut(3));
        $this->assertSame(1, $discarded);
    }

    public function test_update_time_denies_an_existing_entry_on_an_inaccessible_ticket(): void
    {
        $repo = $this->make(TimesheetRepository::class, [
            // Entry 50 is the caller's own, but booked on ticket 8 in a project they cannot view.
            'getTimesheet' => fn (): array => ['id' => 50, 'userId' => 1, 'ticketId' => 8],
            'updateTime' => function (): void {
                $this->fail('a foreign-project entry must not be rewritten');
            },
        ]);
        $ticketRepo = $this->make(TicketRepository::class, [
            'getTicket' => fn ($id): TicketModel => new TicketModel(['id' => (int) $id, 'projectId' => (int) $id === 8 ? 9 : 1]),
        ]);
        $perms = $this->make(PermissionService::class, [
            'authorize' => function (string $key, ?int $projectId = null): void {
                if ($key === 'tickets.view' && $projectId !== 1) {
                    throw new AuthorizationException;
                }
            },
            'currentUserCan' => fn (): bool => true,
        ]);
        $service = $this->makeService(timesheetsRepo: $repo, ticketRepo: $ticketRepo, perms: $perms);

        $this->expectException(AuthorizationException::class);

        // Destination ticket 3 is accessible; the entry's current ticket 8 is not.
        $service->updateTime(['id' => 50, 'ticket' => 3, 'hours' => 1]);
    }

    public function test_weekly_save_skips_malformed_ticket_keys(): void
    {
        $upserted = [];
        $repo = $this->make(TimesheetRepository::class, [
            'upsertTimesheetEntry' => function ($values) use (&$upserted): bool {
                $upserted[] = $values['ticket'];

                return true;
            },
        ]);
        $ticketRepo = $this->make(TicketRepository::class, [
            'getTicket' => fn ($id): TicketModel => new TicketModel(['id' => (int) $id, 'projectId' => 1]),
        ]);
        $userRepo = $this->make(UserRepository::class, ['getUser' => fn (): array => ['wage' => 0]]);
        $service = $this->makeService(timesheetsRepo: $repo, userRepo: $userRepo, ticketRepo: $ticketRepo);

        $service->saveWeeklyTimesheetEntries([
            '12abc|GENERAL_BILLABLE|2026-01-05|1767571200' => '2',
            ' 12|GENERAL_BILLABLE|2026-01-05|1767571200' => '2',
            '+12|GENERAL_BILLABLE|2026-01-05|1767571200' => '2',
            '12|GENERAL_BILLABLE|2026-01-05|1767571200' => '2',
        ]);

        $this->assertSame([12], $upserted, 'Only the canonical integer key may be logged');
    }

    public function test_weekly_save_gives_back_hours_typed_without_a_todo(): void
    {
        $service = $this->makeService(timesheetsRepo: $this->make(TimesheetRepository::class, [
            'upsertTimesheetEntry' => fn (): never => $this->fail('Hours without a to-do must not be saved'),
        ]));
        $typed = [
            'new|GENERAL_BILLABLE|2026-01-05|1767571200' => '2',
            'new|GENERAL_BILLABLE|2026-01-06|1767657600' => '0',
            'new|GENERAL_BILLABLE|2026-01-07|1767744000' => '1.5',
            'ticketId' => '',
            'kindId' => 'DEVELOPMENT',
        ];

        $this->assertSame(['error'], array_column($service->saveWeeklyTimesheetEntries($typed), 'type'));
        $this->assertEquals(
            ['kind' => 'DEVELOPMENT', 'hours' => ['1767571200' => '2', '1767744000' => '1.5']],
            $service->getUnsavedNewEntryRow($typed)
        );

        // With a to-do they are saved, so there is nothing to give back.
        $this->assertSame(['kind' => '', 'hours' => []], $service->getUnsavedNewEntryRow(['ticketId' => '12'] + $typed));
    }

    /**
     * Every day of the new row starts as 0. Picking a to-do and saving without hours stores nothing
     * and says so; with hours on one day only that day is stored.
     */
    public function test_weekly_save_asks_for_hours_when_the_new_row_has_none(): void
    {
        app()->instance(LanguageCore::class, $this->make(LanguageCore::class, ['__' => fn (string $key): string => $key]));
        $written = [];
        $service = $this->makeService(
            timesheetsRepo: $this->make(TimesheetRepository::class, ['upsertTimesheetEntry' => function (array $values) use (&$written): bool {
                $written[] = [$values['ticket'], $values['hours']];

                return true;
            }]),
            userRepo: $this->make(UserRepository::class, ['getUser' => fn () => ['wage' => 0]]),
            ticketRepo: $this->make(TicketRepository::class, ['getTicket' => fn ($id) => new TicketModel(['id' => (int) $id, 'projectId' => 1])]),
        );
        $save = fn (string $monday, string $ticketId): array => $service->saveWeeklyTimesheetEntries([
            'new|GENERAL_BILLABLE|x|1767571200' => $monday,
            'new|GENERAL_BILLABLE|x|1767657600' => '0',
            'ticketId' => $ticketId, 'kindId' => 'TESTING',
        ]);

        $this->assertSame([['type' => 'error', 'message' => 'notifications.time_logged_error_no_hours']], $save('0', '13'));
        $this->assertSame([], $save('0', ''), 'nothing picked and nothing typed');
        $this->assertSame([], $written);

        $this->assertSame(['success'], array_column($save('2', '13'), 'type'));
        $this->assertSame([[13, 2.0]], $written);
    }

    /**
     * The weekly timesheet reads "1,5" as 1.5 in existing and new rows. Cells it can't read aren't
     * saved and are listed in the last message, the one the page shows; the other cells are saved.
     */
    public function test_weekly_save_lists_the_hours_it_cannot_read_and_saves_the_rest(): void
    {
        app()->instance(LanguageCore::class, $this->make(LanguageCore::class, ['__' => fn (string $key): string => $key === 'notifications.hours_not_saved' ? 'Not saved: %s.' : $key]));

        $written = [];
        $service = $this->makeService(
            timesheetsRepo: $this->make(TimesheetRepository::class, ['upsertTimesheetEntry' => function (array $values) use (&$written): bool {
                $written[] = [$values['ticket'], $values['kind'], $values['hours']];

                return true;
            }]),
            userRepo: $this->make(UserRepository::class, ['getUser' => fn (): array => ['wage' => 0]]),
            ticketRepo: $this->make(TicketRepository::class, ['getTicket' => fn ($id): TicketModel => new TicketModel(['id' => (int) $id, 'projectId' => 1])]),
        );
        $cell = fn (string $row, int $day): string => $row.'|GENERAL_BILLABLE|x|'.(1767571200 + $day * 86400);

        $messages = $service->saveWeeklyTimesheetEntries([
            $cell('12', 0) => '1,5', $cell('12', 1) => '1:30', $cell('12', 2) => '0', $cell('12', 3) => '2',
            $cell('new', 0) => '0,5', $cell('new', 1) => '<b>2h</b>', $cell('new', 2) => '',
            'ticketId' => '13', 'kindId' => 'TESTING',
        ]);
        $this->assertSame([[12, 'GENERAL_BILLABLE', 1.5], [12, 'GENERAL_BILLABLE', 0.0], [12, 'GENERAL_BILLABLE', 2.0], [13, 'TESTING', 0.5]], $written);
        $this->assertSame(['type' => 'error', 'message' => 'Not saved: 1:30 (2026-01-06), &lt;b&gt;2h&lt;/b&gt; (2026-01-06).'], end($messages));

        // Without a to-do the new row isn't saved either. Both problems are in the one message shown.
        $written = [];
        $messages = $service->saveWeeklyTimesheetEntries([$cell('12', 0) => 'abc', $cell('new', 0) => '1,5', 'ticketId' => '', 'kindId' => 'TESTING']);
        $this->assertSame([], $written);
        $this->assertSame([['type' => 'error', 'message' => 'notifications.task_id_required_new_entries Not saved: abc (2026-01-05).']], $messages);

        $this->assertSame(['success', 'success'], array_column($service->saveWeeklyTimesheetEntries([$cell('12', 0) => '1.5', $cell('12', 1) => '1.19209E-8']), 'type'));
    }

    /**
     * A cell whose save fails is named in the last message too, once, with its error as plain text.
     * The other cells are saved.
     */
    public function test_weekly_save_names_failed_cells_next_to_unreadable_ones(): void
    {
        $written = [];
        $service = $this->makeService(
            timesheetsRepo: $this->make(TimesheetRepository::class, ['upsertTimesheetEntry' => function (array $values) use (&$written): bool {
                if ($values['ticket'] === 13) {
                    throw new \RuntimeException('<b>No</b>');
                }
                $written[] = [$values['ticket'], $values['hours']];

                return true;
            }]),
            userRepo: $this->make(UserRepository::class, ['getUser' => fn (): array => ['wage' => 0]]),
            ticketRepo: $this->make(TicketRepository::class, ['getTicket' => fn ($id): TicketModel => new TicketModel(['id' => (int) $id, 'projectId' => 1])]),
        );
        app()->instance(LanguageCore::class, $this->make(LanguageCore::class, ['__' => fn (string $key): string => match ($key) {
            'notifications.hours_not_saved' => 'Not saved: %s.',
            'notifications.error_logging_time' => 'Error: %s.',
            default => $key,
        }]));
        $save = function (array $cells) use ($service): array {
            $messages = $service->saveWeeklyTimesheetEntries($cells);

            return end($messages);
        };

        $this->assertSame(
            ['type' => 'error', 'message' => 'Error: &lt;b&gt;No&lt;/b&gt;. Not saved: abc (2026-01-05).'],
            $save(['13|TESTING|x|1767571200' => '1', '13|TESTING|x|1767657600' => '1', '12|TESTING|x|1767571200' => 'abc', '12|TESTING|x|1767657600' => '2']),
        );
        $this->assertSame([[12, 2.0]], $written);

    }

    /**
     * An emptied cell arrives as null and keeps its hours. Only then a short hint says how to remove
     * them, after any other problem. An emptied cell without hours says nothing.
     */
    public function test_weekly_save_says_how_to_remove_the_hours_of_an_emptied_cell(): void
    {
        app()->instance(LanguageCore::class, $this->make(LanguageCore::class, ['__' => fn (string $key): string => $key]));
        $written = [];
        $service = $this->makeService(
            timesheetsRepo: $this->make(TimesheetRepository::class, [
                'hasHours' => fn (int $userId, int $ticketId, string $workDate, string $kind): bool => [$ticketId, $workDate, $kind] === [12, '2026-01-05 00:00:00', 'TESTING'],
                'upsertTimesheetEntry' => function (array $values) use (&$written): bool {
                    $written[] = $values['hours'];

                    return true;
                },
            ]),
            userRepo: $this->make(UserRepository::class, ['getUser' => fn (): array => ['wage' => 0]]),
            ticketRepo: $this->make(TicketRepository::class, ['getTicket' => fn ($id): TicketModel => new TicketModel(['id' => (int) $id, 'projectId' => 1])]),
        );
        $save = function (mixed $monday, mixed $tuesday) use ($service): array {
            $messages = $service->saveWeeklyTimesheetEntries(['12|TESTING|x|1767571200' => $monday, '12|TESTING|x|1767657600' => $tuesday]);

            return end($messages);
        };
        $hint = 'notifications.enter_zero_to_remove_hours';

        $this->assertSame(['type' => 'info', 'message' => $hint], $save(null, '3'));
        $this->assertSame(['type' => 'error', 'message' => 'notifications.hours_not_saved '.$hint], $save(null, 'abc'));
        $this->assertSame('success', $save('2', null)['type'], 'nothing was stored on Tuesday');
        $this->assertSame('success', $save('0', '3')['type'], 'a 0 removes the hours');
        $this->assertSame([3.0, 2.0, 0.0, 3.0], $written);
    }

    public function test_time_writes_reject_a_missing_or_malformed_ticket(): void
    {
        $ticketRepo = $this->make(TicketRepository::class, [
            'getTicket' => fn (): bool => false,
        ]);
        $service = $this->makeService(ticketRepo: $ticketRepo);

        foreach ([['ticket' => 404], ['ticket' => [3]], []] as $values) {
            try {
                $service->addTime($values + ['hours' => 1]);
                $this->fail('addTime must reject an unknown or non-scalar ticket id');
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // ---- General work: time on no to-do (ticket id -1), so on no project ----

    /**
     * Service whose repository records its writes and holds entry 50 on general work, owned by
     * $entryOwner. No ticket may be looked up: general work has none.
     *
     * @param  array<int, string>  $granted  The caller's capabilities.
     * @param  array<int, array{0: string, 1: array<string, mixed>}>  $writes  Filled with [method, values].
     */
    private function generalWorkService(array $granted, array &$writes, int $entryOwner = 1): TimesheetService
    {
        $record = function (string $method) use (&$writes) {
            return function (...$arguments) use (&$writes, $method): bool {
                $writes[] = [$method, ...$arguments];

                return true;
            };
        };
        $repo = $this->make(TimesheetRepository::class, [
            'addTime' => $record('addTime'),
            'upsertTimesheetEntry' => $record('upsertTimesheetEntry'),
            'updateTime' => function ($values) use (&$writes): void {
                $writes[] = ['updateTime', $values];
            },
            'patchTime' => $record('patchTime'),
            'deleteTime' => function ($id) use (&$writes): void {
                $writes[] = ['deleteTime', $id];
            },
            'punchIn' => $record('punchIn'),
            'getTimesheet' => fn (): array => ['id' => 50, 'userId' => $entryOwner, 'ticketId' => -1, 'projectId' => null, 'invoicedEmpl' => 0, 'paid' => 0],
        ]);
        $ticketRepo = $this->make(TicketRepository::class, [
            'getTicket' => fn ($id) => (int) $id > 0
                ? new TicketModel(['id' => (int) $id, 'projectId' => 9])
                : $this->fail('general work has no ticket to look up'),
        ]);
        $userRepo = $this->make(UserRepository::class, ['getUser' => fn (): array => ['wage' => 0]]);

        return $this->makeService(timesheetsRepo: $repo, userRepo: $userRepo, ticketRepo: $ticketRepo, perms: $this->permissionsGranting($granted));
    }

    public function test_general_work_is_logged_for_yourself_without_any_project(): void
    {
        $writes = [];
        // EDITOR_KEYS has no tickets.view, so every project check would be refused.
        $service = $this->generalWorkService(self::EDITOR_KEYS, $writes);
        $params = ['userId' => 2, 'date' => '2026-01-05', 'hours' => 1.5, 'kind' => 'GENERAL_BILLABLE'];

        $events = $this->collectEvents(TimeEntryCreated::class, function () use ($service, $params): void {
            $this->assertTrue($service->logTime(-1, $params));
            $this->assertTrue($service->upsertTime(-1, $params));
            $service->addTime(['ticket' => '-1'] + $params);
        });

        $this->assertSame(['addTime', 'upsertTimesheetEntry', 'addTime'], array_column($writes, 0));
        foreach ($writes as [$method, $values]) {
            $this->assertEquals(-1, $values['ticket']);
            $this->assertSame(1, $values['userId'], "$method: without timesheets.manage the time is always your own");
        }
        $this->assertCount(3, $events);
        $this->assertSame(-1, $events[0]->ticketId);
        $this->assertNull($events[0]->projectId);
    }

    public function test_a_manager_can_log_general_work_for_someone_else(): void
    {
        $writes = [];
        $service = $this->generalWorkService([...self::EDITOR_KEYS, TimesheetsPermissions::MANAGE], $writes);

        $service->logTime(-1, ['userId' => 2, 'date' => '2026-01-05', 'hours' => 1, 'kind' => 'GENERAL_BILLABLE']);

        $this->assertSame(2, $writes[0][1]['userId']);
    }

    public function test_general_work_needs_the_right_to_log_time(): void
    {
        $writes = [];
        $service = $this->generalWorkService([TimesheetsPermissions::VIEW, 'tickets.view'], $writes);
        $params = ['date' => '2026-01-05', 'hours' => 1, 'kind' => 'GENERAL_BILLABLE'];

        $this->assertRefused([
            'logTime' => fn (): array|bool => $service->logTime(-1, $params),
            'upsertTime' => fn (): array|bool => $service->upsertTime(-1, $params),
            'addTime' => fn () => $service->addTime(['ticket' => -1] + $params),
            'updateTime' => fn () => $service->updateTime(['id' => 50, 'ticket' => -1] + $params),
            'patchTime' => fn (): bool => $service->patchTime(50, ['hours' => 2]),
        ]);
        $this->assertSame([], $writes);
    }

    public function test_only_minus_one_is_general_work(): void
    {
        $writes = [];
        $service = $this->makeService(
            timesheetsRepo: $this->make(TimesheetRepository::class, ['addTime' => function () use (&$writes): bool {
                $writes[] = 'addTime';

                return true;
            }]),
            ticketRepo: $this->make(TicketRepository::class, ['getTicket' => fn (): bool => false]),
        );
        $params = ['date' => '2026-01-05', 'hours' => 1, 'kind' => 'GENERAL_BILLABLE'];

        $calls = [
            'logTime 0' => fn (): array|bool => $service->logTime(0, $params),
            'logTime -2' => fn (): array|bool => $service->logTime(-2, $params),
            'upsertTime 0' => fn (): array|bool => $service->upsertTime(0, $params),
            'upsertTime -2' => fn (): array|bool => $service->upsertTime(-2, $params),
        ];
        foreach ([0, -2, '0', '-2', '', 'general', '-1abc', ' -1', '-01', '-1.0', -1.0, true, null, [-1]] as $ticket) {
            $calls['addTime '.json_encode($ticket)] = fn () => $service->addTime(['ticket' => $ticket] + $params);
        }

        $this->assertRefused($calls);
        $this->assertSame([], $writes);
    }

    public function test_your_own_general_work_can_be_edited_and_deleted(): void
    {
        $writes = [];
        $service = $this->generalWorkService(self::EDITOR_KEYS, $writes);

        // The database can return the stored ticket id as text, and the edit form posts it as text.
        $service->updateTime(['id' => 50, 'ticket' => '-1', 'hours' => 2, 'kind' => 'DEVELOPMENT']);
        $this->assertTrue($service->patchTime(50, ['hours' => 3]));
        $this->assertTrue($service->deleteTime(50));

        $this->assertSame(['updateTime', 'patchTime', 'deleteTime'], array_column($writes, 0));
    }

    public function test_someone_elses_general_work_stays_theirs(): void
    {
        $writes = [];
        $service = $this->generalWorkService(self::EDITOR_KEYS, $writes, entryOwner: 2);

        $service->updateTime(['id' => 50, 'ticket' => -1, 'hours' => 2]);
        $this->assertFalse($service->patchTime(50, ['hours' => 3]));
        $this->assertFalse($service->deleteTime(50));

        $this->assertSame([], $writes);
    }

    public function test_general_work_moves_only_onto_a_to_do_the_caller_can_view(): void
    {
        $writes = [];
        $service = $this->generalWorkService(self::EDITOR_KEYS, $writes);

        $this->assertRefused(['updateTime' => fn () => $service->updateTime(['id' => 50, 'ticket' => 3, 'hours' => 2])]);
        $this->assertSame([], $writes);
    }

    public function test_a_timer_needs_a_to_do(): void
    {
        $writes = [];
        $service = $this->makeService(timesheetsRepo: $this->make(TimesheetRepository::class, ['punchIn' => function () use (&$writes): bool {
            $writes[] = 'punchIn';

            return true;
        }]));

        $this->assertRefused(['punchIn' => fn () => $service->punchIn(-1)]);
        $this->assertSame([], $writes);
    }

    public function test_weekly_save_keeps_the_general_work_row(): void
    {
        $writes = [];
        $service = $this->generalWorkService(self::EDITOR_KEYS, $writes);

        $service->saveWeeklyTimesheetEntries([
            '-1|GENERAL_BILLABLE|2026-01-05|1767571200' => '2',
            '-2|GENERAL_BILLABLE|2026-01-05|1767571200' => '2',
            ' -1|GENERAL_BILLABLE|2026-01-05|1767571200' => '2',
        ]);

        $this->assertCount(1, $writes);
        $this->assertSame(-1, $writes[0][1]['ticket']);
        $this->assertSame(2.0, $writes[0][1]['hours']);
    }

    /** @param  array<string, callable>  $calls  Calls that must all be refused, by name. */
    private function assertRefused(array $calls): void
    {
        foreach ($calls as $name => $call) {
            $refused = false;
            try {
                $call();
            } catch (AuthorizationException) {
                $refused = true;
            }
            $this->assertTrue($refused, "$name must be refused");
        }
    }

    // ---- Weekly grid bucketing across DST (#3310: Monday entry echoed on previous week's Sunday) ----

    /** Switches the datetime helpers to America/New_York for the DST bucketing tests. */
    private function useNewYorkTimezone(): void
    {
        session(['usersettings.timezone' => 'America/New_York']);
        CarbonImmutable::mixin(new CarbonMacros('America/New_York', 'en-US', 'Y-m-d', 'H:i'));
    }

    /** A timesheet row as returned by the repository's weekly query. */
    private function weeklyRow(string $workDate, float $hours = 1.0): array
    {
        return [
            'workDate' => $workDate,
            'ticketId' => 42,
            'kind' => 'GENERAL_BILLABLE',
            'hours' => $hours,
            'description' => 'work',
            'clientName' => 'Acme',
            'name' => 'Project',
            'headline' => 'Ticket',
        ];
    }

    public function test_weekly_grid_buckets_entry_into_its_local_calendar_day(): void
    {
        $this->useNewYorkTimezone();

        // Week of Mon 2026-01-05 (EST, UTC-5): anchor is local midnight in UTC.
        $fromDate = CarbonImmutable::parse('2026-01-05 05:00:00', 'UTC');
        // Entry logged for Wednesday 2026-01-07 (local midnight EST → 05:00 UTC).
        $repo = $this->make(TimesheetRepository::class, [
            'getWeeklyTimesheets' => fn (): array => [$this->weeklyRow('2026-01-07 05:00:00', 2.5)],
        ]);

        $groups = $this->makeService(timesheetsRepo: $repo)->getWeeklyTimesheets(-1, $fromDate, 1);

        $this->assertCount(1, $groups);
        $group = array_values($groups)[0];
        $this->assertSame(2.5, (float) $group['day3']['hours'], 'Wednesday entry must land in the Wednesday column');
        $this->assertSame(2.5, (float) $group['rowSum']);
    }

    public function test_monday_entry_does_not_render_in_previous_weeks_sunday_column(): void
    {
        $this->useNewYorkTimezone();

        // US DST 2026 starts Sun 2026-03-08. An entry logged for Monday 2026-03-09
        // (local midnight EDT) is stored as 04:00 UTC — inside the PREVIOUS week's flat
        // +168h UTC window anchored at Mon 2026-03-02 05:00 UTC (EST).
        $previousWeekAnchor = CarbonImmutable::parse('2026-03-02 05:00:00', 'UTC');
        $repo = $this->make(TimesheetRepository::class, [
            'getWeeklyTimesheets' => fn (): array => [$this->weeklyRow('2026-03-09 04:00:00')],
        ]);

        $groups = $this->makeService(timesheetsRepo: $repo)->getWeeklyTimesheets(-1, $previousWeekAnchor, 1);

        $this->assertSame([], $groups, 'A Monday entry must not appear in the previous week (was rendered on Sunday)');
    }

    public function test_monday_entry_renders_on_monday_in_its_own_week(): void
    {
        $this->useNewYorkTimezone();

        // The same entry viewed in ITS week: anchor Mon 2026-03-09 local midnight EDT = 04:00 UTC.
        $weekAnchor = CarbonImmutable::parse('2026-03-09 04:00:00', 'UTC');
        $repo = $this->make(TimesheetRepository::class, [
            'getWeeklyTimesheets' => fn (): array => [$this->weeklyRow('2026-03-09 04:00:00')],
        ]);

        $groups = $this->makeService(timesheetsRepo: $repo)->getWeeklyTimesheets(-1, $weekAnchor, 1);

        $this->assertCount(1, $groups);
        $group = array_values($groups)[0];
        $this->assertSame(1.0, (float) $group['day1']['hours'], 'Monday entry must land in the Monday column');
    }

    public function test_entry_stored_under_previous_dst_offset_still_buckets_to_intended_day(): void
    {
        $this->useNewYorkTimezone();

        // Entry logged for Monday 2026-03-09 while the clock was still EST (05:00 UTC),
        // viewed in the EDT-anchored week (anchor 04:00 UTC). Locally that's Mon 01:00 —
        // rounding to the nearest midnight keeps it on Monday.
        $weekAnchor = CarbonImmutable::parse('2026-03-09 04:00:00', 'UTC');
        $repo = $this->make(TimesheetRepository::class, [
            'getWeeklyTimesheets' => fn (): array => [$this->weeklyRow('2026-03-09 05:00:00')],
        ]);

        $groups = $this->makeService(timesheetsRepo: $repo)->getWeeklyTimesheets(-1, $weekAnchor, 1);

        $group = array_values($groups)[0];
        $this->assertSame(1.0, (float) $group['day1']['hours'], 'Offset-drifted Monday entry must stay in the Monday column');
    }

    /**
     * Runs $action with a listener collecting the given class events, restoring the dispatcher's
     * static registry afterwards so the listener does not leak into other tests.
     *
     * @param  class-string  $eventClass
     * @return array<int, object> The dispatched events.
     */
    private function collectEvents(string $eventClass, callable $action): array
    {
        $reflection = new \ReflectionClass(EventDispatcher::class);
        $snapshot = [];
        foreach (['eventRegistry', 'available_hooks', 'patternMatchCache', 'compiledPatternCache', 'eventRegistryVersion'] as $prop) {
            $snapshot[$prop] = $reflection->getProperty($prop)->getValue();
        }

        $events = [];
        EventDispatcher::add_event_listener($eventClass, function ($event) use (&$events): void {
            $events[] = $event;
        });

        try {
            $action();
        } finally {
            foreach ($snapshot as $prop => $value) {
                $reflection->getProperty($prop)->setValue(null, $value);
            }
        }

        return $events;
    }

    /** Service whose ticket 3 lives in project 1 and whose repository reports $insertsNewRow. */
    private function timeEntryService(bool $insertsNewRow): TimesheetService
    {
        $repo = $this->make(TimesheetRepository::class, [
            'addTime' => fn (): bool => $insertsNewRow,
            'upsertTimesheetEntry' => fn (): bool => $insertsNewRow,
            'punchIn' => fn (): bool => true,
        ]);
        $ticketRepo = $this->make(TicketRepository::class, [
            'getTicket' => fn (): TicketModel => new TicketModel(['id' => 3, 'projectId' => 1]),
        ]);
        $userRepo = $this->make(UserRepository::class, ['getUser' => fn (): array => ['wage' => 0]]);

        return $this->makeService(timesheetsRepo: $repo, userRepo: $userRepo, ticketRepo: $ticketRepo);
    }

    public function test_logging_time_into_a_new_row_fires_time_entry_created(): void
    {
        $service = $this->timeEntryService(insertsNewRow: true);

        $events = $this->collectEvents(TimeEntryCreated::class, fn (): array|bool => $service->logTime(3, ['date' => '2026-01-01', 'hours' => 1.5, 'kind' => 'GENERAL_BILLABLE']));

        $this->assertCount(1, $events);
        $this->assertSame(3, $events[0]->ticketId);
        $this->assertSame(1.5, $events[0]->hours);
        $this->assertSame(1, $events[0]->projectId);
    }

    public function test_time_added_to_an_existing_row_does_not_fire_time_entry_created(): void
    {
        $service = $this->timeEntryService(insertsNewRow: false);

        $events = $this->collectEvents(TimeEntryCreated::class, function () use ($service): void {
            $service->logTime(3, ['date' => '2026-01-01', 'hours' => 1, 'kind' => 'GENERAL_BILLABLE']);
            $service->upsertTime(3, ['date' => '2026-01-01', 'hours' => 2, 'kind' => 'GENERAL_BILLABLE']);
        });

        $this->assertSame([], $events);
    }

    public function test_an_empty_weekly_cell_does_not_fire_time_entry_created(): void
    {
        $service = $this->timeEntryService(insertsNewRow: true);

        $events = $this->collectEvents(TimeEntryCreated::class, fn (): array|bool => $service->upsertTime(3, ['date' => '2026-01-01', 'hours' => '', 'kind' => 'GENERAL_BILLABLE']));

        $this->assertSame([], $events);
    }

    public function test_punch_in_fires_timer_started(): void
    {
        $service = $this->timeEntryService(insertsNewRow: true);

        $events = $this->collectEvents(TimerStarted::class, fn () => $service->punchIn(3));

        $this->assertCount(1, $events);
        $this->assertSame(3, $events[0]->ticketId);
    }

    public function test_punch_out_fires_timer_stopped_with_the_booked_hours(): void
    {
        $repo = $this->make(TimesheetRepository::class, ['punchOut' => fn (): float => 1.25]);
        $ticketRepo = $this->make(TicketRepository::class, [
            'getTicket' => fn (): TicketModel => new TicketModel(['id' => 3, 'projectId' => 1]),
        ]);
        $service = $this->makeService(timesheetsRepo: $repo, ticketRepo: $ticketRepo);

        $events = $this->collectEvents(TimerStopped::class, function () use ($service): void {
            $service->punchOut(3);
            $service->punchOut(3, automatic: true);
        });

        $this->assertCount(2, $events);
        $this->assertSame(3, $events[0]->ticketId);
        $this->assertSame(1.25, $events[0]->hours);
        $this->assertFalse($events[0]->automatic);
        $this->assertTrue($events[1]->automatic, 'a stop caused by completing the task is automatic');
    }

    public function test_a_punch_out_that_booked_nothing_does_not_fire_timer_stopped(): void
    {
        $repo = $this->make(TimesheetRepository::class, ['punchOut' => fn (): bool => false]);
        $ticketRepo = $this->make(TicketRepository::class, [
            'getTicket' => fn (): TicketModel => new TicketModel(['id' => 3, 'projectId' => 1]),
        ]);
        $service = $this->makeService(timesheetsRepo: $repo, ticketRepo: $ticketRepo);

        $this->assertSame([], $this->collectEvents(TimerStopped::class, fn (): float|false|int => $service->punchOut(3)));
    }

    /** Project modules where project 9 has the Timesheets module switched off. */
    private function timesheetsOffInProject9(): ProjectModules
    {
        $registry = new ModuleRegistry;
        $registry->register(new Module(id: 'timesheets', title: 'Time tracking'));

        $store = $this->makeEmpty(StoresProjectModules::class, [
            'getModuleOverrides' => fn (int $projectId): array => $projectId === 9 ? ['timesheets' => false] : [],
        ]);

        return new ProjectModules($registry, $store);
    }

    public function test_time_writes_are_refused_in_a_project_with_timesheets_switched_off(): void
    {
        $repo = $this->make(TimesheetRepository::class, [
            'addTime' => function (): void {
                $this->fail('no time may be added in a project with Timesheets off');
            },
            'upsertTimesheetEntry' => function (): void {
                $this->fail('no time may be upserted in a project with Timesheets off');
            },
            'updateTime' => function (): void {
                $this->fail('no entry may be written in a project with Timesheets off');
            },
            'punchIn' => function (): void {
                $this->fail('no timer may start in a project with Timesheets off');
            },
        ]);
        $ticketRepo = $this->make(TicketRepository::class, [
            'getTicket' => fn (): TicketModel => new TicketModel(['id' => 3, 'projectId' => 9]),
        ]);
        // A project member (tickets.view) with full time rights: only the module says no.
        $service = $this->makeService(
            timesheetsRepo: $repo,
            ticketRepo: $ticketRepo,
            perms: $this->permissionsGranting([...self::EDITOR_KEYS, TimesheetsPermissions::MANAGE, 'tickets.view']),
            projectModules: $this->timesheetsOffInProject9(),
        );

        $calls = [
            'logTime' => fn (): array|bool => $service->logTime(3, ['date' => '2026-01-01', 'hours' => 1, 'kind' => 'GENERAL_BILLABLE']),
            'upsertTime' => fn (): array|bool => $service->upsertTime(3, ['date' => '2026-01-01', 'hours' => 1, 'kind' => 'GENERAL_BILLABLE']),
            'addTime' => fn () => $service->addTime(['ticket' => 3, 'hours' => 1]),
            'updateTime' => fn () => $service->updateTime(['ticket' => 3, 'hours' => 1]),
            'punchIn' => fn () => $service->punchIn(3),
        ];

        foreach ($calls as $method => $call) {
            try {
                $call();
                $this->fail("$method must throw in a project with Timesheets off");
            } catch (AuthorizationException $e) {
                $this->assertSame('notifications.timesheets_switched_off', $e->getMessage());
            }
        }
    }

    public function test_time_is_booked_in_a_project_with_timesheets_on(): void
    {
        $added = [];
        $repo = $this->make(TimesheetRepository::class, [
            'addTime' => function (array $values) use (&$added): bool {
                $added[] = $values;

                return true;
            },
        ]);
        $ticketRepo = $this->make(TicketRepository::class, [
            'getTicket' => fn (): TicketModel => new TicketModel(['id' => 4, 'projectId' => 1]),
        ]);
        $service = $this->makeService(
            timesheetsRepo: $repo,
            ticketRepo: $ticketRepo,
            perms: $this->permissionsGranting([...self::EDITOR_KEYS, 'tickets.view']),
            projectModules: $this->timesheetsOffInProject9(),
        );

        $service->addTime(['ticket' => 4, 'hours' => 2, 'kind' => 'DEVELOPMENT']);

        $this->assertCount(1, $added);
    }

    public function test_stopping_a_timer_in_a_project_with_timesheets_switched_off_discards_it(): void
    {
        $discarded = [];
        $repo = $this->make(TimesheetRepository::class, [
            'punchOut' => function (): void {
                $this->fail('no time may be booked in a project with Timesheets off');
            },
            'discardPunch' => function ($ticketId) use (&$discarded): bool {
                $discarded[] = $ticketId;

                return true;
            },
        ]);
        $ticketRepo = $this->make(TicketRepository::class, [
            'getTicket' => fn (): TicketModel => new TicketModel(['id' => 3, 'projectId' => 9]),
        ]);
        $service = $this->makeService(
            timesheetsRepo: $repo,
            ticketRepo: $ticketRepo,
            perms: $this->permissionsGranting([...self::EDITOR_KEYS, 'tickets.view']),
            projectModules: $this->timesheetsOffInProject9(),
        );

        $this->assertFalse($service->punchOut(3));
        $this->assertSame([3], $discarded);
    }

    public function test_entries_in_a_project_with_timesheets_switched_off_can_still_be_deleted(): void
    {
        $deleted = [];
        $repo = $this->make(TimesheetRepository::class, [
            'getTimesheet' => fn (): array => ['id' => 7, 'userId' => 1, 'ticketId' => 3],
            'deleteTime' => function ($id) use (&$deleted): void {
                $deleted[] = $id;
            },
        ]);
        $ticketRepo = $this->make(TicketRepository::class, [
            'getTicket' => fn (): TicketModel => new TicketModel(['id' => 3, 'projectId' => 9]),
        ]);
        $service = $this->makeService(
            timesheetsRepo: $repo,
            ticketRepo: $ticketRepo,
            perms: $this->permissionsGranting([...self::EDITOR_KEYS, 'tickets.view']),
            projectModules: $this->timesheetsOffInProject9(),
        );

        $this->assertTrue($service->deleteTime(7));
        $this->assertSame([7], $deleted);
    }

    /**
     * patchTime() writes only the given columns (the date as logTime() stores it) and keeps the
     * rest; an invoiced or paid entry and bad values are refused before anything is written.
     */
    public function test_patch_time_writes_only_the_given_fields(): void
    {
        $entries = [
            50 => ['id' => 50, 'userId' => 1, 'ticketId' => 3, 'invoicedEmpl' => 0, 'paid' => 0],
            51 => ['id' => 51, 'userId' => 1, 'ticketId' => 3, 'invoicedEmpl' => 1, 'paid' => 0],
            52 => ['id' => 52, 'userId' => 1, 'ticketId' => 3, 'invoicedEmpl' => 0, 'paid' => 1],
        ];
        $saved = [];
        $repo = $this->make(TimesheetRepository::class, [
            'getTimesheet' => fn ($id): array|false => $entries[(int) $id] ?? false,
            'updateTime' => fn (): never => $this->fail('the whole row must not be rewritten'),
            'patchTime' => function (int $id, array $fields) use (&$saved): bool {
                $saved[] = [$id, $fields];

                return true;
            },
        ]);
        $ticketRepo = $this->make(TicketRepository::class, [
            'getTicket' => fn ($id): TicketModel => new TicketModel(['id' => (int) $id, 'projectId' => 1]),
        ]);
        $service = $this->makeService(timesheetsRepo: $repo, ticketRepo: $ticketRepo);

        $this->assertTrue($service->patchTime(50, ['hours' => '1.5', 'date' => '2026-12-10']));
        $this->assertSame([[50, ['hours' => 1.5, 'workDate' => '2026-12-10 00:00:00']]], $saved);

        $this->assertFalse($service->patchTime(99, ['hours' => 2]));

        foreach ([
            [51, ['hours' => 2], 'id'],
            [52, ['description' => 'Fixed'], 'id'],
            [50, ['hours' => 0], 'hours'],
            [50, ['hours' => 'two'], 'hours'],
            [50, ['date' => 'last week'], 'date'],
            [50, ['date' => '2026-02-30'], 'date'],
            [50, ['kind' => 'NAPPING'], 'kind'],
            [50, ['description' => ['x']], 'description'],
            [50, ['ticketId' => 9], 'params'],
            [50, [], 'params'],
        ] as [$id, $params, $key]) {
            try {
                $service->patchTime($id, $params);
                $this->fail('Expected '.json_encode([$id => $params]).' to be refused');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($key, $e->getErrorData(), json_encode([$id => $params]));
            }
        }
        $this->assertCount(1, $saved);
    }

    public function test_patch_time_leaves_another_users_entry_to_managers(): void
    {
        $repo = $this->make(TimesheetRepository::class, [
            'getTimesheet' => fn (): array => ['id' => 50, 'userId' => 2, 'ticketId' => 3, 'invoicedEmpl' => 0, 'paid' => 0],
            'patchTime' => fn (): never => $this->fail('an editor must not change another user\'s time'),
        ]);
        $ticketRepo = $this->make(TicketRepository::class, [
            'getTicket' => fn ($id): TicketModel => new TicketModel(['id' => (int) $id, 'projectId' => 1]),
        ]);
        $editorKeys = array_merge(self::EDITOR_KEYS, ['tickets.view']);
        $service = $this->makeService(timesheetsRepo: $repo, ticketRepo: $ticketRepo, perms: $this->permissionsGranting($editorKeys));

        $this->assertFalse($service->patchTime(50, ['hours' => 2]));
    }

    /**
     * The assistant's delete keeps invoiced and paid entries; the app's delete is unchanged.
     */
    public function test_delete_time_can_keep_invoiced_entries(): void
    {
        $deleted = [];
        $repo = $this->make(TimesheetRepository::class, [
            'getTimesheet' => fn ($id): array => ['id' => (int) $id, 'userId' => 1, 'invoicedEmpl' => (int) $id === 51 ? 1 : 0, 'paid' => 0],
            'deleteTime' => function ($id) use (&$deleted): void {
                $deleted[] = $id;
            },
            'deleteTimeIfNotInvoiced' => function ($id) use (&$deleted): bool {
                $deleted[] = $id;

                return true;
            },
        ]);
        $service = $this->makeService(timesheetsRepo: $repo);

        try {
            $service->deleteTime(51, keepInvoiced: true);
            $this->fail('Expected an invoiced entry to be kept');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('id', $e->getErrorData());
        }

        $this->assertTrue($service->deleteTime(50, keepInvoiced: true));
        $this->assertTrue($service->deleteTime(51), 'without the flag, as in the app');
        $this->assertSame([50, 51], $deleted);
    }

    /**
     * The edit window refuses hours or a date that are missing or can't be used, instead of keeping
     * the old ones and reporting success. Nothing is written, and what else was typed stays.
     */
    public function test_the_edit_form_refuses_missing_hours_or_date(): void
    {
        $saved = [];
        $service = $this->makeService(timesheetsRepo: $this->make(TimesheetRepository::class, [
            'getTimesheet' => fn (): array => [
                'id' => 50, 'userId' => 1, 'ticketId' => -1, 'projectId' => 2, 'workDate' => '2026-12-22 00:00:00', 'kind' => 'TESTING',
                'hours' => 1, 'description' => 'Stored text', 'invoicedEmpl' => 0, 'invoicedComp' => 0, 'paid' => 0,
                'invoicedEmplDate' => null, 'invoicedCompDate' => null, 'paidDate' => null,
            ],
            'updateTime' => function (array $values) use (&$saved): void {
                $saved[] = [(string) $values['date'], $values['hours']];
            },
        ]));
        $save = fn (array $post): array => $service->validateAndUpdateTime(
            50,
            $service->applyEditTimePostUpdates($post + ['description' => 'Typed text'], $service->getTimesheetForEdit(50)),
        );

        $refused = [
            'time_logged_error_no_hours' => [['hours' => ''], ['hours' => null], ['hours' => '0'], ['hours' => '-1'], ['hours' => 'abc']],
            'time_logged_error_no_date' => [['date' => ''], ['date' => null], ['date' => 'abc'], ['date' => '2026-02-30']],
        ];
        foreach ($refused as $message => $posts) {
            foreach ($posts as $post) {
                $result = $save($post);
                $this->assertSame(['message' => 'notifications.'.$message, 'type' => 'error'], $result['notification'], json_encode($post));
                $this->assertSame('Typed text', $result['values']['description']);
            }
        }
        $this->assertSame([], $saved, 'nothing is written');

        $this->assertSame('success', $save([])['notification']['type'], 'fields that are not sent keep the stored values');
        $save(['hours' => '1.5', 'date' => '2026-12-23']);
        $this->assertSame([['2026-12-22 00:00:00', 1], ['2026-12-23 00:00:00', 1.5]], $saved);
    }

    /**
     * A decimal comma is read as one. Hours that only start with a number, and an Invoiced, Approved
     * or Paid date that can't be read, are asked for again: nothing is written.
     */
    public function test_the_edit_form_reads_decimal_commas_and_refuses_what_it_cannot_read(): void
    {
        $saved = [];
        $service = $this->makeService(timesheetsRepo: $this->make(TimesheetRepository::class, [
            'getTimesheet' => fn (): array => [
                'id' => 50, 'userId' => 1, 'ticketId' => -1, 'projectId' => 2, 'workDate' => '2026-12-22 00:00:00', 'kind' => 'TESTING',
                'hours' => 1, 'description' => 'Stored text', 'invoicedEmpl' => 0, 'invoicedComp' => 0, 'paid' => 0,
                'invoicedEmplDate' => null, 'invoicedCompDate' => null, 'paidDate' => null,
            ],
            'updateTime' => function (array $values) use (&$saved): void {
                $saved[] = $values;
            },
        ]));
        $save = function (array $post) use ($service): array {
            $post += ['description' => 'Typed text'];
            $values = $service->applyEditTimePostUpdates($post, $service->getTimesheetForEdit(50));

            return $service->validateAndUpdateTime(50, $service->processEditTimeInvoiceFields($post, $values));
        };

        foreach (['1:30', '2h', '1,234.5', '1.234,5', '1,2,3', '1 5', '1e3', ',', ['1']] as $hours) {
            $result = $save(['hours' => $hours]);
            $this->assertSame('notifications.time_logged_error_no_hours', $result['notification']['message'], json_encode($hours));
            $this->assertSame('Typed text', $result['values']['description']);
        }
        foreach (['invoicedEmpl', 'invoicedComp', 'paid'] as $field) {
            foreach (['abc', '2026-02-30'] as $date) {
                $result = $save([$field => 'on', $field.'Date' => $date, 'hours' => '3']);
                $this->assertSame(['message' => 'notifications.time_logged_error_no_date', 'type' => 'error'], $result['notification'], $field.' '.$date);
                $this->assertSame(['Typed text', 3.0, 1], [$result['values']['description'], $result['values']['hours'], $result['values'][$field]]);
            }
        }
        $this->assertSame([], $saved, 'nothing is written');

        foreach (['1,5', '1.5', ' 2 ', '2', ',5', '.5'] as $hours) {
            $this->assertSame('success', $save(['hours' => $hours])['notification']['type'], $hours);
        }
        $this->assertSame([1.5, 1.5, 2.0, 2.0, 0.5, 0.5], array_column($saved, 'hours'));

        $save(['invoicedEmpl' => 'on', 'invoicedEmplDate' => '', 'paid' => 'on', 'paidDate' => '2026-12-23']);
        $last = end($saved);
        $this->assertNotSame('', $last['invoicedEmplDate'], 'an empty date means today');
        $this->assertSame('2026-12-23 00:00:00', $last['paidDate']);
    }

    /**
     * A day is the user's own day, in their date format: in New York with m/d/Y, Dec 10 is
     * stored as 05:00 UTC that day (local midnight), never as local noon.
     */
    public function test_patch_time_stores_the_users_day_as_its_midnight(): void
    {
        session(['usersettings.timezone' => 'America/New_York', 'usersettings.date_format' => 'm/d/Y']);
        app()->forgetInstance(\Leantime\Core\Support\DateTimeHelper::class);

        try {
            $saved = [];
            $repo = $this->make(TimesheetRepository::class, [
                'getTimesheet' => fn (): array => ['id' => 50, 'userId' => 1, 'ticketId' => 3, 'invoicedEmpl' => 0, 'paid' => 0],
                'patchTime' => function (int $id, array $fields) use (&$saved): bool {
                    $saved[] = $fields['workDate'];

                    return true;
                },
            ]);
            $ticketRepo = $this->make(TicketRepository::class, ['getTicket' => fn ($id): TicketModel => new TicketModel(['id' => (int) $id, 'projectId' => 1])]);
            $service = $this->makeService(timesheetsRepo: $repo, ticketRepo: $ticketRepo);

            $service->patchTime(50, ['date' => '2026-12-10']);
            $service->patchTime(50, ['date' => '12/10/2026']);
            $this->assertSame(['2026-12-10 05:00:00', '2026-12-10 05:00:00'], $saved);
        } finally {
            session(['usersettings.timezone' => 'UTC', 'usersettings.date_format' => 'Y-m-d']);
            app()->forgetInstance(\Leantime\Core\Support\DateTimeHelper::class);
        }
    }

    /**
     * Moving an entry onto a day (or type of work) that already has one for the same to-do is
     * refused with a message, not a database error.
     */
    public function test_patch_time_refuses_an_edit_that_collides_with_another_entry(): void
    {
        $repo = $this->make(TimesheetRepository::class, [
            'getTimesheet' => fn (): array => ['id' => 50, 'userId' => 1, 'ticketId' => 3, 'invoicedEmpl' => 0, 'paid' => 0],
            'patchTime' => fn (): never => throw new QueryException('mysql', 'update zp_timesheets', [], new \PDOException('Duplicate entry', 23000)),
        ]);
        $ticketRepo = $this->make(TicketRepository::class, ['getTicket' => fn ($id): TicketModel => new TicketModel(['id' => (int) $id, 'projectId' => 1])]);
        $service = $this->makeService(timesheetsRepo: $repo, ticketRepo: $ticketRepo);

        try {
            $service->patchTime(50, ['date' => '2026-12-09']);
            $this->fail('Expected the collision to be refused');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('date', $e->getErrorData());
        }
    }

    /** The edit form can empty a description. A form without the field keeps the stored one. */
    public function test_the_edit_form_takes_the_description_as_it_is_sent(): void
    {
        $stored = ['ticket' => 3, 'description' => 'Stored text'];
        $description = fn (array $post) => $this->makeService()->applyEditTimePostUpdates($post, $stored)['description'];

        $this->assertSame('', $description(['description' => '']), 'emptied');
        $this->assertSame('', $description(['description' => null]), 'emptied, after the middleware turned it into null');
        $this->assertSame('0', $description(['description' => '0']));
        $this->assertSame('New text', $description(['description' => 'New text']));
        $this->assertSame('Stored text', $description([]), 'not sent');
    }

    /**
     * An entry invoiced between the read and the save isn't changed: the update matches nothing,
     * and the refusal says why.
     */
    public function test_patch_time_refuses_an_entry_invoiced_meanwhile(): void
    {
        $reads = 0;
        $repo = $this->make(TimesheetRepository::class, [
            'getTimesheet' => function () use (&$reads) {
                $reads++;

                return ['id' => 50, 'userId' => 1, 'ticketId' => 3, 'invoicedEmpl' => $reads > 1 ? 1 : 0, 'paid' => 0];
            },
            'patchTime' => fn (): bool => false,
        ]);
        $ticketRepo = $this->make(TicketRepository::class, ['getTicket' => fn ($id): TicketModel => new TicketModel(['id' => (int) $id, 'projectId' => 1])]);

        $this->expectException(ValidationException::class);

        $this->makeService(timesheetsRepo: $repo, ticketRepo: $ticketRepo)->patchTime(50, ['hours' => 2]);
    }

    /**
     * markInvoiced() keeps the date of entries already invoiced, reports unknown ids, and needs
     * access to every entry's project.
     */
    public function test_mark_invoiced_keeps_existing_invoice_dates_and_reports_unknown_ids(): void
    {
        $updates = [];
        $repo = $this->make(TimesheetRepository::class, [
            'getEntriesForInvoicing' => fn (array $ids): array => array_values(array_filter([
                ['id' => 7, 'invoicedEmpl' => null, 'paid' => null, 'todoId' => 3, 'projectId' => 1],
                ['id' => 8, 'invoicedEmpl' => 1, 'paid' => 0, 'todoId' => 3, 'projectId' => 1],
                // General work: on no to-do, so in no project.
                ['id' => 9, 'invoicedEmpl' => null, 'paid' => null, 'todoId' => null, 'projectId' => null],
                ['id' => 10, 'invoicedEmpl' => 1, 'paid' => 0, 'todoId' => null, 'projectId' => null],
            ], fn ($row): bool => in_array($row['id'], $ids, true))),
            // Like the repository: marks only entries not marked yet and counts them.
            'markWhereUnmarked' => function (array $ids, string $column) use (&$updates): int {
                $updates[] = [$column, $ids];

                return ['invoicedEmpl' => 1, 'paid' => 2][$column];
            },
        ]);
        $service = $this->makeService(timesheetsRepo: $repo);

        $this->assertSame(['invoiced' => 1, 'paid' => 2, 'alreadyInvoiced' => 1, 'unknown' => [99], 'withoutTodo' => [9]], $service->markInvoiced([9, 7, '8', 99, 7], paid: true));
        $this->assertSame([['invoicedEmpl', [7, 8]], ['paid', [7, 8]]], $updates, 'the counts come from what the update changed');

        $this->assertSame(['invoiced' => 0, 'paid' => 0, 'alreadyInvoiced' => 0, 'unknown' => [], 'withoutTodo' => [9]], $service->markInvoiced([9], paid: true));
        $this->assertSame(['invoiced' => 0, 'paid' => 0, 'alreadyInvoiced' => 1, 'unknown' => [], 'withoutTodo' => []], $service->markInvoiced([10]), 'invoiced before, so nothing is left to mark');
        $this->assertSame([10], $service->markInvoiced([10], paid: true)['withoutTodo'], 'invoiced, but not paid yet');
        $this->assertCount(2, $updates, 'time that isn\'t on a to-do stays as it is');

        foreach ([[], ['seven'], [0]] as $bad) {
            try {
                $service->markInvoiced($bad);
                $this->fail('Expected '.json_encode($bad).' to be refused');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('ids', $e->getErrorData());
            }
        }
    }

    public function test_mark_invoiced_needs_access_to_each_entrys_project(): void
    {
        $repo = $this->make(TimesheetRepository::class, [
            'getEntriesForInvoicing' => fn (): array => [['id' => 7, 'invoicedEmpl' => 0, 'paid' => 0, 'todoId' => 3, 'projectId' => 9]],
            'markWhereUnmarked' => fn (): never => $this->fail('nothing may be marked in a project the caller can\'t open'),
        ]);
        $perms = $this->make(PermissionService::class, [
            'authorize' => function (string $key, ?int $projectId = null): void {
                if ($key === 'tickets.view' && $projectId === 9) {
                    throw new AuthorizationException;
                }
            },
            'currentUserCan' => fn (): bool => true,
        ]);

        $this->expectException(AuthorizationException::class);

        $this->makeService(timesheetsRepo: $repo, perms: $perms)->markInvoiced([7]);
    }

    /**
     * logTime checks the type of work against the same list editTimeEntry does. An unknown type
     * used to be saved as is and shown as General, billable.
     */
    public function test_log_time_refuses_an_unknown_type_of_work(): void
    {
        $saved = [];
        $repo = $this->make(TimesheetRepository::class, [
            'addTime' => function (array $values) use (&$saved): bool {
                $saved[] = $values['kind'];

                return true;
            },
        ]);
        $users = $this->make(UserRepository::class, ['getUser' => fn (): array => ['wage' => 0]]);
        $service = $this->makeService(timesheetsRepo: $repo, userRepo: $users);
        $general = TimesheetRepository::GENERAL_WORK_TICKET_ID;

        try {
            $service->logTime($general, ['date' => '2026-12-22', 'hours' => 1, 'kind' => 'Design']);
            $this->fail('an unknown type is refused');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('The kind is one of: GENERAL_BILLABLE, GENERAL_NOT_BILLABLE', $e->getMessage());
        }
        $this->assertSame([], $saved, 'nothing is saved');

        $this->assertTrue($service->logTime($general, ['date' => '2026-12-22', 'hours' => 1, 'kind' => 'DEVELOPMENT']));
        $this->assertSame(['DEVELOPMENT'], $saved);
    }

    /** upsertTime (the timesheet grid, and JSON-RPC) checks the type of work the same way. */
    public function test_upsert_time_refuses_an_unknown_type_of_work(): void
    {
        $saved = false;
        $repo = $this->make(TimesheetRepository::class, [
            'hasTimeOfKind' => fn (): false => false,
            'upsertTimesheetEntry' => function () use (&$saved): bool {
                $saved = true;

                return true;
            },
        ]);
        $service = $this->makeService(timesheetsRepo: $repo, userRepo: $this->make(UserRepository::class, ['getUser' => fn (): array => ['wage' => 0]]));

        $this->expectException(ValidationException::class);
        try {
            $service->upsertTime(TimesheetRepository::GENERAL_WORK_TICKET_ID, ['date' => '2026-12-22', 'hours' => 1, 'kind' => 'Design']);
        } finally {
            $this->assertFalse($saved, 'nothing is saved');
        }
    }

    /**
     * Entries stored with an unknown type before it was refused stay editable: the week grid
     * sends the type of every row back, so refusing it would fail each save of that week.
     */
    public function test_upsert_time_keeps_the_unknown_type_an_entry_already_has(): void
    {
        $saved = [];
        $repo = $this->make(TimesheetRepository::class, [
            'hasTimeOfKind' => fn (int $userId, int $ticketId, string $kind): bool => $kind === 'Design',
            'upsertTimesheetEntry' => function (array $values) use (&$saved): bool {
                $saved[] = [$values['kind'], $values['hours']];

                return false;
            },
        ]);
        $service = $this->makeService(timesheetsRepo: $repo, userRepo: $this->make(UserRepository::class, ['getUser' => fn (): array => ['wage' => 0]]));

        $this->assertTrue($service->upsertTime(TimesheetRepository::GENERAL_WORK_TICKET_ID, ['date' => '2026-12-22', 'hours' => 2, 'kind' => 'Design']));
        $this->assertSame([['Design', 2]], $saved);
    }

    /** A failed save hands back what the person typed, a successful one what is stored now. */
    public function test_a_failed_edit_keeps_what_the_person_typed(): void
    {
        $failure = new QueryException('mysql', 'update zp_timesheets', [], new \PDOException('Duplicate entry', 23000));
        $stored = [
            'id' => 50, 'userId' => 1, 'ticketId' => -1, 'projectId' => 2, 'workDate' => '2026-12-22 12:00:00', 'kind' => 'TESTING',
            'hours' => 1, 'description' => 'Stored text', 'invoicedEmpl' => 0, 'invoicedComp' => 0, 'paid' => 0,
            'invoicedEmplDate' => null, 'invoicedCompDate' => null, 'paidDate' => null,
        ];
        $service = $this->makeService(timesheetsRepo: $this->make(TimesheetRepository::class, [
            'getTimesheet' => fn (): array => $stored,
            'updateTime' => function () use (&$failure): void {
                if ($failure !== null) {
                    throw $failure;
                }
            },
        ]));
        $typed = ['description' => 'Typed text', 'hours' => 2.5, 'kind' => 'DEVELOPMENT', 'date' => '2026-12-23 00:00:00', 'invoicedEmpl' => 1]
            + $service->getTimesheetForEdit(50);

        $result = $service->validateAndUpdateTime(50, $typed);
        $this->assertSame('error', $result['notification']['type']);
        $this->assertSame($typed, $result['values']);

        $failure = null;
        $result = $service->validateAndUpdateTime(50, $typed);
        $this->assertSame('success', $result['notification']['type']);
        $this->assertSame('Stored text', $result['values']['description']);
    }

    /** addTime (JSON-RPC and the Add Time page) refuses what isn't a type, a label included. */
    public function test_add_time_refuses_an_unknown_type_of_work(): void
    {
        $writes = [];
        $service = $this->generalWorkService(self::EDITOR_KEYS, $writes);
        $time = ['ticket' => TimesheetRepository::GENERAL_WORK_TICKET_ID, 'date' => '2026-12-22', 'hours' => 1];

        foreach (['Consulting', 'label.development', '', null, ['DEVELOPMENT']] as $kind) {
            $this->assertKindRefused(fn () => $service->addTime($time + ['kind' => $kind]));
        }
        $this->assertKindRefused(fn () => $service->addTime($time));
        $this->assertSame([], $writes, 'nothing is saved');

        $service->addTime($time + ['kind' => 'DEVELOPMENT']);
        $this->assertSame(['DEVELOPMENT'], array_column(array_column($writes, 1), 'kind'));
    }

    /** updateTime refuses a new unknown type, but an entry that already has one can be sent back with it. */
    public function test_update_time_refuses_an_unknown_type_the_entry_does_not_have(): void
    {
        $saved = [];
        $service = $this->makeService(timesheetsRepo: $this->make(TimesheetRepository::class, [
            'getTimesheet' => fn (): array => ['id' => 50, 'userId' => 1, 'ticketId' => -1, 'kind' => 'Consulting'],
            'updateTime' => function (array $values) use (&$saved): void {
                $saved[] = $values['kind'];
            },
        ]));
        $time = ['id' => 50, 'ticket' => -1, 'hours' => 2];

        foreach (['Design', 'label.development', null] as $kind) {
            $this->assertKindRefused(fn () => $service->updateTime($time + ['kind' => $kind]));
        }
        $this->assertSame([], $saved, 'nothing is saved');

        $service->updateTime($time + ['kind' => 'Consulting']);
        $service->updateTime($time + ['kind' => 'TESTING']);
        $this->assertSame(['Consulting', 'TESTING'], $saved);
    }

    /** The Add Time page asks for a type instead of failing when it is sent one that isn't in the list. */
    public function test_validate_and_save_time_asks_for_a_type_when_it_is_unknown(): void
    {
        $service = $this->makeService(timesheetsRepo: $this->make(TimesheetRepository::class, [
            'addTime' => fn (): never => $this->fail('an unknown type must not be saved'),
        ]));
        $values = ['ticket' => 3, 'project' => 2, 'date' => '2026-05-29 00:00:00', 'hours' => 1] + $service->getDefaultTimeValues();

        foreach (['Consulting', 'label.development'] as $kind) {
            $this->assertSame('NO_KIND', $service->validateAndSaveTime(['kind' => $kind] + $values));
        }
    }

    /** The edit window starts on the type the lists show, so saving another field doesn't change it. */
    public function test_the_edit_window_starts_on_the_type_the_lists_show(): void
    {
        foreach (['Consulting' => 'GENERAL_BILLABLE', 'label.development' => 'DEVELOPMENT', 'TESTING' => 'TESTING'] as $stored => $shown) {
            $service = $this->makeService(timesheetsRepo: $this->make(TimesheetRepository::class, [
                'getTimesheet' => fn (): array => [
                    'id' => 50, 'userId' => 1, 'ticketId' => 3, 'projectId' => 2, 'workDate' => '2026-12-22 12:00:00', 'kind' => $stored,
                    'hours' => 1, 'description' => '', 'invoicedEmpl' => 0, 'invoicedComp' => 0, 'paid' => 0,
                    'invoicedEmplDate' => null, 'invoicedCompDate' => null, 'paidDate' => null,
                ],
            ]));

            $this->assertSame($shown, $service->getTimesheetForEdit(50)['kind'], $stored);
        }
    }

    /** The edit window says that the person already has an entry of that type, and to change that one. */
    public function test_an_edit_that_collides_with_another_entry_says_so(): void
    {
        $duplicate = new \PDOException("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '1-3-2026-12-22 12:00:00-DEVELOPMENT' for key 'zp_timesheets.Unique'", 23000);

        Log::spy();
        $result = $this->saveEditFailingWith(new UniqueConstraintViolationException('mysql', 'update zp_timesheets', [], $duplicate));

        $this->assertSame(['message' => 'notifications.time_entry_exists', 'type' => 'error'], $result['notification']);
        Log::shouldNotHaveReceived('error');
    }

    /** MySQL gives other broken constraints the same code, 23000: they aren't called a duplicate. */
    public function test_an_edit_that_fails_for_another_reason_keeps_the_general_message(): void
    {
        $missing = new \PDOException("SQLSTATE[23000]: Integrity constraint violation: 1048 Column 'userId' cannot be null", 23000);

        Log::spy();
        $result = $this->saveEditFailingWith(new QueryException('mysql', 'update zp_timesheets', [], $missing));

        $this->assertSame(['message' => 'notifications.could_not_store_time', 'type' => 'error'], $result['notification']);
        Log::shouldHaveReceived('error')->once();
    }

    /** Saves an edit of a "label.development" entry while the database refuses it with this error. */
    private function saveEditFailingWith(QueryException $error): array
    {
        $service = $this->makeService(timesheetsRepo: $this->make(TimesheetRepository::class, [
            'getTimesheet' => fn (): array => [
                'id' => 50, 'userId' => 1, 'ticketId' => -1, 'projectId' => 2, 'workDate' => '2026-12-22 12:00:00', 'kind' => 'label.development',
                'hours' => 1, 'description' => '', 'invoicedEmpl' => 0, 'invoicedComp' => 0, 'paid' => 0,
                'invoicedEmplDate' => null, 'invoicedCompDate' => null, 'paidDate' => null,
            ],
            'updateTime' => fn (): never => throw $error,
        ]));

        return $service->validateAndUpdateTime(50, ['description' => 'Read the draft'] + $service->getTimesheetForEdit(50));
    }

    private function assertKindRefused(callable $call): void
    {
        try {
            $call();
        } catch (ValidationException $e) {
            $this->assertStringContainsString('The kind is one of: GENERAL_BILLABLE', $e->getMessage());

            return;
        }
        $this->fail('an unknown type must be refused');
    }
}

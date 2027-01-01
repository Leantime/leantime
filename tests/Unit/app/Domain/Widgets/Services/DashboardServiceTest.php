<?php

namespace Unit\app\Domain\Widgets\Services;

use GuzzleHttp\Promise\Create;
use Illuminate\Support\Facades\Cache;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Reports\Services\Reports as ReportService;
use Leantime\Domain\Setting\Services\Setting as SettingService;
use Leantime\Domain\Tickets\Models\Tickets as TicketModel;
use Leantime\Domain\Tickets\Services\Tickets as TicketService;
use Leantime\Domain\Users\Services\Users as UserService;
use Leantime\Domain\Widgets\Services\Dashboard;
use Leantime\Domain\Widgets\Services\Widgets;
use Unit\TestCase;

/**
 * Unit tests for the Widgets Dashboard service that backs the Welcome and
 * "My To-Dos" dashboard widgets.
 */
final class DashboardServiceTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    protected function setUp(): void
    {
        parent::setUp();

        // Provide everything dtHelper() needs so getWelcomeWidgetData() can call
        // dtHelper()->userNow() without reaching for the Environment/Language.
        session(['usersettings.timezone' => 'UTC']);
        session(['usersettings.language' => 'en-US']);
        session(['usersettings.date_format' => 'Y-m-d']);
        session(['usersettings.time_format' => 'H:i']);
    }

    private ?string $cacheStoreBefore = null;

    protected function tearDown(): void
    {
        if ($this->cacheStoreBefore !== null) {
            Cache::setDefaultDriver($this->cacheStoreBefore);
        }
        parent::tearDown();
    }

    /**
     * Builds a Dashboard service with the supplied (mocked) collaborators,
     * filling in empty stubs for any not provided.
     */
    private function makeService(array $overrides = []): Dashboard
    {
        $service = new Dashboard(
            $overrides['tickets'] ?? $this->make(TicketService::class),
            $overrides['settings'] ?? $this->make(SettingService::class),
            $overrides['projects'] ?? $this->make(ProjectService::class),
            $overrides['users'] ?? $this->make(UserService::class),
            $overrides['reports'] ?? $this->make(ReportService::class),
            $overrides['widgets'] ?? $this->make(Widgets::class),
        );
        $service->setPermissionService($overrides['perms'] ?? $this->allowingPermissions());

        return $service;
    }

    /** Permission stub that allows everything. */
    private function allowingPermissions(): PermissionService
    {
        return $this->make(PermissionService::class, [
            'currentUserCan' => fn (): bool => true,
            'authorize' => fn (): null => null,
        ]);
    }

    /** Permission stub that denies everything (currentUserCan is false). */
    private function denyingPermissions(): PermissionService
    {
        return $this->make(PermissionService::class, [
            'currentUserCan' => fn (): bool => false,
        ]);
    }

    /** Tickets-service stub whose getTicket() resolves every id to a ticket in project 1. */
    private function ticketsResolvingEveryId(array $extra = []): TicketService
    {
        return $this->make(TicketService::class, $extra + [
            'getTicket' => fn ($id): TicketModel => new TicketModel(['id' => (int) $id, 'projectId' => 1]),
        ]);
    }

    public function test_resolve_quick_add_due_date_keeps_existing_date(): void
    {
        $service = $this->makeService();

        $result = $service->resolveQuickAddDueDate(['dateToFinish' => '2026-01-02', 'group' => 'thisWeek']);

        $this->assertSame('2026-01-02', $result);
    }

    public function test_resolve_quick_add_due_date_this_week_maps_to_next_friday(): void
    {
        $service = $this->makeService();

        $result = $service->resolveQuickAddDueDate(['dateToFinish' => '', 'group' => 'thisWeek']);

        $this->assertSame(dtHelper()->userNow()->next(\Carbon\CarbonInterface::FRIDAY)->format('Y-m-d'), $result);
    }

    public function test_resolve_quick_add_due_date_overdue_maps_to_today(): void
    {
        $service = $this->makeService();

        $result = $service->resolveQuickAddDueDate(['group' => 'overdue']);

        $this->assertSame(dtHelper()->userNow()->format('Y-m-d'), $result);
    }

    /**
     * "Today" is the USER's calendar day, not the process (UTC) day. Kiritimati is UTC+14, so its
     * date differs from UTC's for most of the day; the old date('Y-m-d') returned the UTC date.
     */
    public function test_quick_add_today_is_the_users_calendar_day(): void
    {
        // Process at UTC-12 and user at UTC+14 are 26 hours apart, so their calendar dates ALWAYS
        // differ: the old date('Y-m-d') (process timezone) can never coincidentally pass.
        $originalTimezone = date_default_timezone_get();

        try {
            date_default_timezone_set('Etc/GMT+12');
            session(['usersettings.timezone' => 'Pacific/Kiritimati']);
            app()->forgetInstance(\Leantime\Core\Support\DateTimeHelper::class);

            $result = $this->makeService()->resolveQuickAddDueDate(['group' => 'overdue']);

            $this->assertSame(\Carbon\CarbonImmutable::now('Pacific/Kiritimati')->format('Y-m-d'), $result);
            $this->assertNotSame(date('Y-m-d'), $result, 'the process date must not leak in');
        } finally {
            date_default_timezone_set($originalTimezone);
            session(['usersettings.timezone' => 'UTC']);
            app()->forgetInstance(\Leantime\Core\Support\DateTimeHelper::class);
        }
    }

    public function test_resolve_quick_add_due_date_later_stays_empty(): void
    {
        $service = $this->makeService();

        $this->assertSame('', $service->resolveQuickAddDueDate(['group' => 'later']));
        $this->assertSame('', $service->resolveQuickAddDueDate([]));
    }

    public function test_map_group_to_fields_priority(): void
    {
        $service = $this->makeService();

        $this->assertSame(['priority' => 2], $service->mapGroupToFields('priority', '2'));
        $this->assertSame(['priority' => ''], $service->mapGroupToFields('priority', '999'));
        $this->assertSame([], $service->mapGroupToFields('priority', '7'));
    }

    public function test_map_group_to_fields_project(): void
    {
        $service = $this->makeService();

        $this->assertSame(['projectId' => 5], $service->mapGroupToFields('project', '5'));
        $this->assertSame([], $service->mapGroupToFields('project', '0'));
    }

    public function test_map_group_to_fields_time(): void
    {
        $service = $this->makeService();

        $this->assertSame(
            ['dateToFinish' => date('Y-m-d', strtotime('yesterday'))],
            $service->mapGroupToFields('time', 'overdue')
        );
        $this->assertSame(['dateToFinish' => ''], $service->mapGroupToFields('time', 'later'));
        $this->assertSame([], $service->mapGroupToFields('time', 'bogus'));
    }

    public function test_map_group_to_fields_unknown_group_by_returns_empty(): void
    {
        $service = $this->makeService();

        $this->assertSame([], $service->mapGroupToFields('unknown', 'whatever'));
    }

    public function test_add_todo_resolves_due_date_then_delegates(): void
    {
        $captured = null;
        $tickets = $this->make(TicketService::class, [
            'quickAddTicket' => function ($params) use (&$captured): array {
                $captured = $params;

                return ['status' => 'success'];
            },
        ]);

        $service = $this->makeService(['tickets' => $tickets]);

        $result = $service->addTodo(['quickadd' => '1', 'dateToFinish' => '', 'group' => 'overdue']);

        $this->assertSame(['status' => 'success'], $result);
        $this->assertSame(date('Y-m-d'), $captured['dateToFinish']);
    }

    public function test_toggle_task_collapse_flips_state_and_persists(): void
    {
        $saved = [];
        $settings = $this->make(SettingService::class, [
            'getSetting' => fn (): string => 'open',
            'saveSetting' => function ($key, $value) use (&$saved): bool {
                $saved[$key] = $value;

                return true;
            },
        ]);

        $service = $this->makeService(['settings' => $settings]);
        session(['userdata' => ['id' => 7]]);

        // The user id is pinned to the session (the argument is ignored — RPC IDOR guard).
        $newState = $service->toggleTaskCollapse(999, '42');

        $this->assertSame('closed', $newState);
        $this->assertSame('closed', $saved['user.7.taskCollapsed.42']);
    }

    public function test_save_todo_sorting_normalizes_order_and_persists(): void
    {
        $savedValue = null;
        $settings = $this->make(SettingService::class, [
            'getSetting' => false,
            'saveSetting' => function ($key, $value) use (&$savedValue): bool {
                $savedValue = $value;

                return true;
            },
        ]);
        // No parents: dependencies are cleared via patch, which needs an editable ticket.
        $tickets = $this->ticketsResolvingEveryId([
            'patch' => fn (): bool => true,
            'getToDoWidgetRowOrder' => [],
        ]);

        $service = $this->makeService(['settings' => $settings, 'tickets' => $tickets]);

        $rawItems = [
            json_encode(['id' => 1, 'order' => 0]),
            json_encode(['id' => 2, 'order' => 5]),
        ];

        $result = $service->saveTodoSorting(99, $rawItems, [], 'time');

        $this->assertTrue($result['sorted']);
        $this->assertSame(0, $result['successCount']);
        $this->assertSame(0, $result['errorCount']);

        $persisted = json_decode($savedValue, true);
        $this->assertSame(10, $persisted[0]['order']);
        $this->assertSame(15, $persisted[1]['order']);
    }

    public function test_save_todo_sorting_keeps_the_saved_order_of_to_dos_not_on_the_page(): void
    {
        $savedValue = null;
        $settings = $this->make(SettingService::class, [
            // Saved before: 3, 4, 1, 2 (4 and 3 are not on the page the user sorted).
            'getSetting' => json_encode([
                ['id' => 1, 'order' => 30], ['id' => 2, 'order' => 40], ['id' => 4, 'order' => 20], ['id' => 3, 'order' => 10],
            ]),
            'saveSetting' => function ($key, $value) use (&$savedValue): bool {
                $savedValue = $value;

                return true;
            },
        ]);
        $tickets = $this->ticketsResolvingEveryId(['patch' => fn (): bool => true, 'getToDoWidgetRowOrder' => []]);
        $service = $this->makeService(['settings' => $settings, 'tickets' => $tickets]);

        $service->saveTodoSorting(99, [json_encode(['id' => 2, 'order' => 0]), json_encode(['id' => 1, 'order' => 1])], [], 'time');

        $persisted = json_decode($savedValue, true);
        $this->assertSame([2, 1, 3, 4], array_column($persisted, 'id'));
        $this->assertSame([10, 11, 21, 31], array_column($persisted, 'order'));
    }

    public function test_save_todo_sorting_keeps_never_sorted_to_dos_below_the_sorted_ones(): void
    {
        // Saved before: 1, 2. To-do 3 is saved too but no longer open. 5, 6 and 8 were never
        // sorted and are not on the page; the widget shows 8 (sortindex 0) above 1 and 2, and
        // 6 and 5 (no sortindex, so 10) after 1, in the list order.
        $savedValue = null;
        $settings = $this->make(SettingService::class, [
            'getSetting' => json_encode([['id' => 1, 'order' => 10], ['id' => 2, 'order' => 20], ['id' => 3, 'order' => 15]]),
            'saveSetting' => function ($key, $value) use (&$savedValue): bool {
                $savedValue = $value;

                return true;
            },
        ]);
        $groupByAsked = null;
        $tickets = $this->ticketsResolvingEveryId([
            'patch' => fn (): bool => true,
            'getToDoWidgetRowOrder' => function ($groupBy) use (&$groupByAsked): array {
                $groupByAsked = $groupBy;

                return [
                    ['id' => 1, 'sortindex' => null], ['id' => 6, 'sortindex' => null], ['id' => 2, 'sortindex' => 0],
                    ['id' => 5, 'sortindex' => null], ['id' => 8, 'sortindex' => 0],
                ];
            },
        ]);
        $service = $this->makeService(['settings' => $settings, 'tickets' => $tickets]);

        $service->saveTodoSorting(99, [json_encode(['id' => 2, 'order' => 0]), json_encode(['id' => 1, 'order' => 1])], [], 'priority');

        $persisted = json_decode($savedValue, true);
        $this->assertSame('priority', $groupByAsked);
        $this->assertSame([2, 1, 8, 6, 5, 3], array_column($persisted, 'id'));
        $this->assertSame([10, 11, 21, 31, 41, 51], array_column($persisted, 'order'));
    }

    public function test_first_todo_sorting_save_keeps_the_rest_in_list_order(): void
    {
        // No saved order yet: the widget shows the list order, whatever the sortindex.
        $savedValue = null;
        $settings = $this->make(SettingService::class, [
            'getSetting' => false,
            'saveSetting' => function ($key, $value) use (&$savedValue): bool {
                $savedValue = $value;

                return true;
            },
        ]);
        $tickets = $this->ticketsResolvingEveryId([
            'patch' => fn (): bool => true,
            'getToDoWidgetRowOrder' => [
                ['id' => 1, 'sortindex' => 300], ['id' => 2, 'sortindex' => 0], ['id' => 7, 'sortindex' => 500],
                ['id' => 4, 'sortindex' => null], ['id' => 9, 'sortindex' => 0],
            ],
        ]);
        $service = $this->makeService(['settings' => $settings, 'tickets' => $tickets]);

        $service->saveTodoSorting(99, [json_encode(['id' => 2, 'order' => 0]), json_encode(['id' => 1, 'order' => 1])], [], 'time');

        $persisted = json_decode($savedValue, true);
        $this->assertSame([2, 1, 7, 4, 9], array_column($persisted, 'id'));
    }

    public function test_clearing_the_todo_order_removes_only_the_signed_in_persons_order(): void
    {
        session(['userdata.id' => 7]);
        $deleted = [];
        $settings = $this->make(SettingService::class, [
            'deleteSetting' => function ($key) use (&$deleted): void {
                $deleted[] = $key;
            },
        ]);

        $this->makeService(['settings' => $settings])->clearTodoSorting();

        session()->forget('userdata.id');

        $this->assertSame(['user.7.myTodosSorting'], $deleted);
    }

    public function test_the_widget_knows_whether_the_person_has_their_own_order(): void
    {
        $tickets = $this->make(TicketService::class, ['getToDoWidgetHierarchicalAssignments' => fn (): array => ['tickets' => []]]);
        $ownOrder = function (string|false $saved) use ($tickets): array {
            $settings = $this->make(SettingService::class, ['getSetting' => $saved]);
            $service = $this->makeService(['tickets' => $tickets, 'settings' => $settings]);

            return [
                $service->getToDoWidgetData(99, ['limit' => 50])['hasOwnOrder'],
                $service->getToDoWidgetLoadMoreData(99, ['limit' => 50], 50)['hasOwnOrder'],
            ];
        };

        $this->assertSame([true, true], $ownOrder(json_encode([['id' => 1, 'order' => 10]])));
        $this->assertSame([false, false], $ownOrder(false));
        $this->assertSame([false, false], $ownOrder('[]'));
    }

    public function test_widget_limit_continues_from_the_rows_shown(): void
    {
        // An item is shown whole: 120 rows for a limit of 50. Load more and refresh go on from 120.
        $tickets = $this->make(TicketService::class, [
            'getToDoWidgetHierarchicalAssignments' => fn (): array => ['tickets' => [], 'shownRows' => 120, 'hasMoreTickets' => true],
        ]);
        $settings = $this->make(SettingService::class, ['getSetting' => false]);
        $service = $this->makeService(['tickets' => $tickets, 'settings' => $settings]);

        $this->assertSame(120, $service->getToDoWidgetData(99, ['limit' => 50])['limit']);
        $this->assertSame(120, $service->getToDoWidgetLoadMoreData(99, ['limit' => 50], 50)['limit']);
    }

    public function test_save_todo_sorting_returns_not_sorted_for_non_array_payload(): void
    {
        $service = $this->makeService();

        $result = $service->saveTodoSorting(99, 'not-an-array', [], 'time');

        $this->assertFalse($result['sorted']);
        $this->assertSame(0, $result['successCount']);
        $this->assertSame(0, $result['errorCount']);
    }

    public function test_update_ticket_dependencies_sets_and_clears_parents(): void
    {
        $patches = [];
        $tickets = $this->ticketsResolvingEveryId([
            'patch' => function ($id, $fields) use (&$patches): bool {
                $patches[$id] = $fields;

                return true;
            },
        ]);

        $service = $this->makeService(['tickets' => $tickets]);

        $service->updateTicketDependencies([
            ['id' => 1, 'parentId' => 5, 'parentType' => 'ticket'],
            ['id' => 2, 'parentId' => null, 'parentType' => null],
            ['id' => 3, 'parentId' => 3, 'parentType' => 'ticket'], // self-reference skipped
        ]);

        $this->assertSame(['dependingTicketId' => 5], $patches[1]);
        $this->assertSame(['dependingTicketId' => '', 'milestoneid' => ''], $patches[2]);
        $this->assertArrayNotHasKey(3, $patches);
    }

    /**
     * The item list is caller-supplied (and saveTodoSorting is @api), so a caller who can
     * only VIEW a ticket must not be able to re-parent it: no patch may be issued without
     * EDIT in the ticket's project.
     */
    public function test_update_ticket_dependencies_skips_tickets_the_caller_cannot_edit(): void
    {
        $tickets = $this->ticketsResolvingEveryId([
            'patch' => function (): void {
                $this->fail('patch must not be called for a ticket the caller cannot edit');
            },
        ]);

        $service = $this->makeService(['tickets' => $tickets, 'perms' => $this->denyingPermissions()]);

        $service->updateTicketDependencies([
            ['id' => 1, 'parentId' => 5, 'parentType' => 'ticket'],
            ['id' => 2, 'parentId' => null, 'parentType' => null],
        ]);

        $this->assertTrue(true, 'no patch was issued');
    }

    /**
     * VIEW alone is not enough (a read-only project member can view): the dependency rewrite
     * patches the ticket, so EDIT in the ticket's project is required.
     */
    public function test_update_ticket_dependencies_requires_edit_not_just_view(): void
    {
        $tickets = $this->ticketsResolvingEveryId([
            'patch' => function (): void {
                $this->fail('patch must not be called with VIEW-only rights');
            },
        ]);
        $viewOnly = $this->make(PermissionService::class, [
            'currentUserCan' => fn (string $key): bool => $key === 'tickets.view',
        ]);

        $service = $this->makeService(['tickets' => $tickets, 'perms' => $viewOnly]);

        $service->updateTicketDependencies([
            ['id' => 1, 'parentId' => 5, 'parentType' => 'ticket'],
        ]);

        $this->assertTrue(true, 'no patch was issued');
    }

    /**
     * The parent id is caller-supplied as well: an editable ticket must not be pointed at a
     * ticket in a project the caller cannot view (the dependency join would expose its headline).
     */
    public function test_update_ticket_dependencies_skips_parents_the_caller_cannot_view(): void
    {
        $patches = [];
        // Ticket 1 lives in project 1 (accessible); ticket 5 lives in project 9 (not accessible).
        $tickets = $this->make(TicketService::class, [
            'getTicket' => fn ($id): TicketModel => new TicketModel(['id' => (int) $id, 'projectId' => (int) $id === 5 ? 9 : 1]),
            'patch' => function ($id, $fields) use (&$patches): bool {
                $patches[$id] = $fields;

                return true;
            },
        ]);
        $perms = $this->make(PermissionService::class, [
            'currentUserCan' => fn (string $key, ?int $projectId = null): bool => $projectId === 1,
        ]);

        $service = $this->makeService(['tickets' => $tickets, 'perms' => $perms]);

        $service->updateTicketDependencies([
            ['id' => 1, 'parentId' => 5, 'parentType' => 'ticket'],   // parent in a foreign project
            ['id' => 2, 'parentId' => 1, 'parentType' => 'ticket'],   // parent accessible
        ]);

        $this->assertArrayNotHasKey(1, $patches);
        $this->assertSame(['dependingTicketId' => 1], $patches[2]);
    }

    public function test_get_welcome_widget_data_aggregates_counts(): void
    {
        session(['userdata' => ['id' => 4]]);
        session(['usersettings.timezone' => 'UTC']);

        $tickets = $this->make(TicketService::class, [
            'simpleTicketCounter' => fn (): int => 12,
            'getRecentlyCompletedTicketsByUser' => fn (): array => [['id' => 1], ['id' => 2]],
            'goalsRelatedToWork' => fn (): array => [['id' => 9]],
            // Three time boxes, plus a date-only plan (id 4), which "Time boxed tasks completed"
            // never counts: a plan for the day isn't scored.
            'getScheduledTasks' => fn (): array => [
                'totalTasks' => [
                    ['id' => 1, 'editFrom' => '2026-11-24 09:00:00', 'editTo' => '2026-11-24 10:00:00'],
                    ['id' => 2, 'editFrom' => '2026-11-24 13:00:00', 'editTo' => '2026-11-24 14:30:00'],
                    ['id' => 3, 'editFrom' => '2026-11-24 16:00:00', 'editTo' => null],
                    ['id' => 4, 'editFrom' => '2026-11-24 00:00:00', 'editTo' => null],
                ],
                'doneTasks' => [
                    ['id' => 1, 'editFrom' => '2026-11-24 09:00:00', 'editTo' => '2026-11-24 10:00:00'],
                    ['id' => 4, 'editFrom' => '2026-11-24 00:00:00', 'editTo' => null],
                ],
            ],
        ]);
        $projects = $this->make(ProjectService::class, [
            'getProjectsAssignedToUser' => fn (): array => [['id' => 1], ['id' => 2]],
        ]);
        $users = $this->make(UserService::class, [
            'getUser' => fn (): array => ['id' => 4, 'username' => 'tester'],
        ]);
        $widgets = $this->make(Widgets::class, [
            'getNewWidgets' => fn (): array => ['todos' => true],
        ]);

        $service = $this->makeService([
            'tickets' => $tickets,
            'projects' => $projects,
            'users' => $users,
            'widgets' => $widgets,
        ]);

        $data = $service->getWelcomeWidgetData(4);

        $this->assertSame(12, $data['totalTickets']);
        $this->assertSame(2, $data['closedTicketsCount']);
        $this->assertSame(1, $data['ticketsInGoals']);
        $this->assertSame(3, $data['totalTodayCount']);
        $this->assertSame(1, $data['doneTodayCount']);
        $this->assertSame(2, $data['projectCount']);
        $this->assertTrue($data['showSettingsIndicator']);
        $this->assertSame(['id' => 4, 'username' => 'tester'], $data['currentUser']);
    }

    public function test_get_welcome_widget_data_handles_non_array_results(): void
    {
        session(['userdata' => ['id' => 4]]);
        session(['usersettings.timezone' => 'UTC']);

        $tickets = $this->make(TicketService::class, [
            'simpleTicketCounter' => fn (): int => 0,
            'getRecentlyCompletedTicketsByUser' => fn (): array => [],
            'goalsRelatedToWork' => fn (): bool => false,
            'getScheduledTasks' => fn (): array => [],
        ]);
        $projects = $this->make(ProjectService::class, [
            'getProjectsAssignedToUser' => fn (): array => [],
        ]);
        $users = $this->make(UserService::class, [
            'getUser' => fn (): array => ['id' => 4],
        ]);
        $widgets = $this->make(Widgets::class, [
            'getNewWidgets' => fn (): array => [],
        ]);

        $service = $this->makeService([
            'tickets' => $tickets,
            'projects' => $projects,
            'users' => $users,
            'widgets' => $widgets,
        ]);

        $data = $service->getWelcomeWidgetData(4);

        $this->assertSame(0, $data['closedTicketsCount']);
        $this->assertSame(0, $data['ticketsInGoals']);
        $this->assertSame(0, $data['totalTodayCount']);
        $this->assertSame(0, $data['doneTodayCount']);
        $this->assertSame([], $data['allProjects']);
        $this->assertSame(0, $data['projectCount']);
        $this->assertFalse($data['showSettingsIndicator']);
    }

    /**
     * An offline server waited for this request on every load of the welcome widget.
     */
    public function test_a_failed_request_is_skipped_for_some_hours(): void
    {
        $this->useCacheOfSite('site-a');
        $tries = 0;
        $answer = Create::rejectionFor(new \RuntimeException('no connection'));
        $service = $this->serviceCountingRequests($tries, $answer);

        $service->sendAnonymousTelemetry();
        $service->sendAnonymousTelemetry();
        $this->assertSame(1, $tries, 'the second load does not wait again');

        $answer = Create::promiseFor(null);
        $this->travel(7)->hours();
        $service->sendAnonymousTelemetry();
        $service->sendAnonymousTelemetry();
        $this->assertSame(3, $tries, 'tried again later, and an answer does not pause it');
        $this->travelBack();
    }

    public function test_a_failed_request_on_one_site_does_not_affect_another_site_on_the_server(): void
    {
        $tries = 0;
        $answer = Create::rejectionFor(new \RuntimeException('an error of site a'));
        $service = $this->serviceCountingRequests($tries, $answer);

        $this->useCacheOfSite('site-a');
        $service->sendAnonymousTelemetry();
        $this->useCacheOfSite('site-b');
        $service->sendAnonymousTelemetry();

        $this->assertSame(2, $tries);
    }

    /** Each site has a cache store of its own and it is the default one (CacheServiceProvider). */
    private function useCacheOfSite(string $site): void
    {
        $this->cacheStoreBefore ??= Cache::getDefaultDriver();
        config(['cache.stores.'.$site => ['driver' => 'array', 'serialize' => false]]);
        Cache::setDefaultDriver($site);
    }

    private function serviceCountingRequests(int &$tries, mixed &$answer): Dashboard
    {
        return $this->makeService(['reports' => $this->make(ReportService::class, [
            'sendAnonymousTelemetry' => function () use (&$tries, &$answer) {
                $tries++;

                return $answer;
            },
        ])]);
    }
}

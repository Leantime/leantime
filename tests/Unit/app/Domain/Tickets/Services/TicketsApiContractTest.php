<?php

namespace Unit\app\Domain\Tickets\Services;

use Carbon\CarbonImmutable;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Configuration\Environment as EnvironmentCore;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Core\Language as LanguageCore;
use Leantime\Core\Support\CarbonMacros;
use Leantime\Core\Support\DateTimeHelper;
use Leantime\Domain\Clients\Services\Clients as ClientService;
use Leantime\Domain\Comments\Services\Comments as CommentService;
use Leantime\Domain\Goalcanvas\Services\Goalcanvas;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Setting\Repositories\Setting as SettingRepository;
use Leantime\Domain\Sprints\Services\Sprints as SprintService;
use Leantime\Domain\Tickets\Models\Tickets as TicketModel;
use Leantime\Domain\Tickets\Permissions\TicketsPermissions;
use Leantime\Domain\Tickets\Repositories\TicketHistory;
use Leantime\Domain\Tickets\Repositories\Tickets as TicketRepository;
use Leantime\Domain\Tickets\Services\Tickets as TicketsService;
use Leantime\Domain\Timesheets\Repositories\Timesheets as TimesheetRepository;
use Leantime\Domain\Timesheets\Services\Timesheets as TimesheetService;
use Unit\TestCase;

/**
 * Contract tests for the ticket write/read paths used by JSON-RPC and MCP clients.
 */
final class TicketsApiContractTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    protected function setUp(): void
    {
        parent::setUp();

        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }

        session(['usersettings.timezone' => 'UTC']);
        session(['usersettings.language' => 'en-US']);
        session(['usersettings.date_format' => 'Y-m-d']);
        session(['usersettings.time_format' => 'H:i']);

        app()->instance(EnvironmentCore::class, $this->make(EnvironmentCore::class, [
            'defaultTimezone' => 'UTC',
            'language' => 'en-US',
        ]));

        CarbonImmutable::mixin(new CarbonMacros('UTC', 'en-US', 'Y-m-d', 'H:i'));

        session(['userdata' => ['id' => 1, 'role' => 'admin', 'name' => 'Admin']]);
    }

    /**
     * Service with stubbed repository methods and a permission engine that allows everything.
     *
     * @param  array<string, mixed>  $ticketRepoStubs
     */
    private function service(array $ticketRepoStubs, ?PermissionService $permissions = null, array $sprintsByProject = []): TicketsService
    {
        $service = new TicketsService(
            language: $this->make(LanguageCore::class, ['__' => fn ($key) => $key]),
            ticketRepository: $this->make(TicketRepository::class, $ticketRepoStubs + ['getStateLabels' => fn (): array => $this->seedLabels(), 'hasStoredStateLabels' => fn (): bool => false]),
            timesheetsRepo: $this->make(TimesheetRepository::class),
            settingsRepo: $this->make(SettingRepository::class),
            projectService: $this->make(ProjectService::class, [
                'canHoldTodos' => true,
                'isUserAssignedToProject' => fn (): bool => true,
                'notifyProjectUsers' => fn (): null => null,
            ]),
            timesheetService: $this->make(TimesheetService::class, ['isClocked' => fn (): bool => false]),
            sprintService: $this->make(SprintService::class, [
                'getAllSprints' => fn ($projectId = null) => $sprintsByProject[(int) $projectId] ?? [],
            ]),
            ticketHistoryRepo: $this->make(TicketHistory::class),
            goalcanvasService: $this->make(Goalcanvas::class),
            dateTimeHelper: $this->make(DateTimeHelper::class, ['userNow' => fn () => CarbonImmutable::now('UTC')]),
            commentService: $this->make(CommentService::class),
            clientService: $this->make(ClientService::class),
            projectModules: $this->allModulesOn(),
        );

        $service->setPermissionService($permissions ?? $this->make(PermissionService::class, [
            'currentUserCan' => fn (): bool => true,
            'authorize' => fn (): null => null,
        ]));

        return $service;
    }

    /** A stored subtask with every field populated. */
    private function storedSubtask(): TicketModel
    {
        return $this->make(TicketModel::class, [
            'id' => 977,
            'projectId' => 9,
            'headline' => 'Stored headline',
            'type' => 'subtask',
            'description' => 'Stored description',
            'status' => 3,
            'priority' => '2',
            'tags' => 'alpha,beta',
            'dateToFinish' => '2026-07-30 23:59:59',
            'editFrom' => '2026-07-28 08:00:00',
            'editTo' => '2026-07-29 17:00:00',
            'dependingTicketId' => 974,
            'milestoneid' => 12,
            'editorId' => '4',
            'sprint' => 3,
            'storypoints' => 5,
            'planHours' => 8,
            'hourRemaining' => 4,
            'acceptanceCriteria' => 'Stored criteria',
            'collaborators' => [6, 7],
        ]);
    }

    public function test_quick_add_persists_tags_priority_and_effort(): void
    {
        $created = [];
        $service = $this->service([
            'addTicket' => function ($values) use (&$created): int {
                $created[] = $values;

                return 101;
            },
        ]);

        $service->quickAddTicket(['headline' => 'Agent task', 'projectId' => 9, 'tags' => 'agent, review', 'priority' => 2, 'storypoints' => 0.5]);
        $service->quickAddTicket(['headline' => 'Default task', 'projectId' => 9]);

        $this->assertSame('agent,review', $created[0]['tags']);
        $this->assertSame(2, $created[0]['priority']);
        $this->assertSame(0.5, $created[0]['storypoints']);
        $this->assertSame('', $created[1]['tags']);
    }

    // ---------------------------------------------------------------------
    // #3701 / #3702(b): partial updates preserve omitted fields and parent links
    // ---------------------------------------------------------------------

    public function test_update_ticket_with_only_status_preserves_every_other_field(): void
    {
        $written = null;
        $service = $this->service([
            'getTicket' => fn (): TicketModel => $this->storedSubtask(),
            'updateTicket' => function ($values) use (&$written): bool {
                $written = $values;

                return true;
            },
        ]);

        $result = $service->updateTicket(['id' => 977, 'status' => 4]);

        $this->assertTrue($result);
        $this->assertSame(4, $written['status']);
        $this->assertSame(974, $written['dependingTicketId'], 'a status-only update must not orphan the subtask');
        $this->assertSame('subtask', $written['type']);
        $this->assertSame(9, $written['projectId']);
        $this->assertSame('Stored description', $written['description']);
        $this->assertSame('2', $written['priority']);
        $this->assertSame('alpha,beta', $written['tags']);
        $this->assertSame('2026-07-30 23:59:59', $written['dateToFinish'], 'stored dates are kept verbatim, not re-parsed');
        $this->assertSame('2026-07-28 08:00:00', $written['editFrom']);
        $this->assertSame(12, $written['milestoneid']);
        $this->assertSame('4', $written['editorId']);
        $this->assertSame([6, 7], $written['collaborators']);
        $this->assertSame('Stored criteria', $written['acceptanceCriteria']);
    }

    public function test_update_ticket_still_clears_a_field_that_is_sent_empty(): void
    {
        $written = null;
        $service = $this->service([
            'getTicket' => fn (): TicketModel => $this->storedSubtask(),
            'updateTicket' => function ($values) use (&$written): bool {
                $written = $values;

                return true;
            },
        ]);

        $service->updateTicket(['id' => 977, 'description' => '', 'dependingTicketId' => '', 'collaborators' => []]);

        $this->assertSame('', $written['description']);
        $this->assertSame('', $written['dependingTicketId']);
        $this->assertSame([], $written['collaborators']);
        $this->assertSame('alpha,beta', $written['tags']);
    }

    public function test_update_ticket_keeps_the_tickets_own_project_instead_of_the_session_project(): void
    {
        session(['currentProject' => 55]);

        $written = null;
        $service = $this->service([
            'getTicket' => fn (): TicketModel => $this->storedSubtask(),
            'updateTicket' => function ($values) use (&$written): bool {
                $written = $values;

                return true;
            },
        ]);

        $service->updateTicket(['id' => 977, 'headline' => 'Renamed']);

        $this->assertSame(9, $written['projectId']);
        $this->assertSame('Renamed', $written['headline']);
    }

    public function test_upsert_subtask_update_preserves_fields_the_caller_did_not_send(): void
    {
        $written = null;
        $service = $this->service([
            'getTicket' => fn ($id) => (int) $id === 974
                ? $this->make(TicketModel::class, ['id' => 974, 'projectId' => 9, 'milestoneid' => 12])
                : $this->storedSubtask(),
            'getStateLabels' => fn (): array => [3 => ['name' => 'status.new', 'statusType' => 'NEW'], 4 => ['name' => 'status.in_progress', 'statusType' => 'INPROGRESS']],
            'updateTicket' => function ($values) use (&$written): bool {
                $written = $values;

                return true;
            },
        ]);

        $this->assertTrue($service->upsertSubtask(['subtaskId' => 977, 'status' => 4], ['id' => 974]));

        $this->assertSame(4, $written['status']);
        $this->assertSame('Stored headline', $written['headline']);
        $this->assertSame('Stored description', $written['description']);
        $this->assertSame('alpha,beta', $written['tags']);
        $this->assertSame(974, $written['dependingTicketId']);
        $this->assertSame('subtask', $written['type']);
    }

    // ---------------------------------------------------------------------
    // #3702: one status contract for create/update
    // ---------------------------------------------------------------------

    /** Seed-style labels: 3 New, 4 In Progress, 0 Done, plus a custom label. */
    private function seedLabels(): array
    {
        return [
            3 => ['name' => 'status.new', 'statusType' => 'NEW', 'sortKey' => 1],
            4 => ['name' => 'status.in_progress', 'statusType' => 'INPROGRESS', 'sortKey' => 3],
            7 => ['name' => 'Needs Review', 'statusType' => 'INPROGRESS', 'sortKey' => 4],
            0 => ['name' => 'status.done', 'statusType' => 'DONE', 'sortKey' => 5],
        ];
    }

    /**
     * @return array{0: TicketsService, 1: \Closure(): ?array}
     */
    private function creatingService(): array
    {
        $created = null;
        $service = $this->service([
            'getStateLabels' => fn (): array => $this->seedLabels(),
            'getTicket' => fn ($id) => (int) $id === 974 ? $this->make(TicketModel::class, ['id' => 974, 'projectId' => 9]) : false,
            'addTicket' => function ($values) use (&$created): int {
                $created = $values;

                return 101;
            },
        ]);

        return [$service, function () use (&$created) {
            return $created;
        }];
    }

    public function test_add_ticket_resolves_a_status_name_instead_of_casting_it_to_done(): void
    {
        [$service, $created] = $this->creatingService();

        $this->assertSame(101, $service->addTicket(['headline' => 'Sub', 'projectId' => 9, 'status' => 'New', 'dependingTicketId' => 974, 'type' => 'subtask']));
        $this->assertSame(3, $created()['status']);
    }

    public function test_add_ticket_accepts_status_types_custom_labels_and_numeric_strings(): void
    {
        [$service, $created] = $this->creatingService();

        $service->addTicket(['headline' => 'A', 'projectId' => 9, 'status' => 'inprogress']);
        $this->assertSame(4, $created()['status']);

        $service->addTicket(['headline' => 'B', 'projectId' => 9, 'status' => 'needs review']);
        $this->assertSame(7, $created()['status']);

        $service->addTicket(['headline' => 'C', 'projectId' => 9, 'status' => '0']);
        $this->assertSame(0, $created()['status']);
    }

    public function test_add_ticket_defaults_to_the_projects_new_status(): void
    {
        [$service, $created] = $this->creatingService();

        $service->addTicket(['headline' => 'Sub', 'projectId' => 9, 'status' => '']);
        $this->assertSame(3, $created()['status']);
    }

    public function test_add_ticket_rejects_an_unknown_status_string(): void
    {
        [$service] = $this->creatingService();

        try {
            $service->addTicket(['headline' => 'Sub', 'projectId' => 9, 'status' => 'Bogus']);
            $this->fail('an unknown status must be rejected, not stored as 0 (Done)');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('status', $e->getErrorData());
            $this->assertStringContainsString('Bogus', $e->getClientMessage());
        }
    }

    public function test_add_ticket_rejects_a_parent_the_caller_cannot_see(): void
    {
        [$service] = $this->creatingService();

        $this->expectException(ValidationException::class);

        $service->addTicket(['headline' => 'Sub', 'projectId' => 9, 'dependingTicketId' => 5555]);
    }

    public function test_patch_resolves_status_names_and_drops_an_empty_status(): void
    {
        $patched = [];
        $service = $this->service([
            'getStateLabels' => fn (): array => $this->seedLabels(),
            'getTicket' => fn (): TicketModel => $this->storedSubtask(),
            'patchTicket' => function ($id, $params) use (&$patched): bool {
                $patched[] = $params;

                return true;
            },
        ]);

        $service->patch(977, ['status' => 'In Progress']);
        $service->patch(977, ['status' => '', 'headline' => 'x']);

        $this->assertSame(['status' => 4], $patched[0]);
        $this->assertSame(['headline' => 'x'], $patched[1]);
    }

    public function test_update_ticket_with_an_empty_status_keeps_the_stored_status(): void
    {
        $written = null;
        $service = $this->service([
            'getStateLabels' => fn (): array => $this->seedLabels(),
            'getTicket' => fn (): TicketModel => $this->storedSubtask(),
            'updateTicket' => function ($values) use (&$written): bool {
                $written = $values;

                return true;
            },
        ]);

        $service->updateTicket(['id' => 977, 'status' => '']);

        $this->assertSame(3, $written['status']);
    }

    public function test_get_all_subtasks_is_empty_for_a_parent_the_caller_cannot_see(): void
    {
        $service = $this->service([
            'getTicket' => fn (): bool => false,
            'getAllSubtasks' => function (): never {
                throw new \RuntimeException('must not list children of an invisible parent');
            },
        ]);

        $this->assertSame([], $service->getAllSubtasks(974));
    }

    // ---------------------------------------------------------------------
    // #3704: no silent no-op patches
    // ---------------------------------------------------------------------

    public function test_patch_ticket_with_only_unknown_fields_is_a_validation_error(): void
    {
        $service = $this->service([
            'getTicket' => fn (): TicketModel => $this->storedSubtask(),
            'patchTicket' => function (): never {
                throw new \RuntimeException('nothing should be written');
            },
        ]);

        try {
            $service->patchTicket(977, ['stauts' => 4]);
            $this->fail('a patch that applies no field must not report a silent false');
        } catch (ValidationException $e) {
            $this->assertSame(['stauts'], $e->getErrorData()['ignoredFields']);
            $this->assertStringContainsString('stauts', $e->getClientMessage());
        }
    }

    public function test_patch_ticket_strict_mode_rejects_any_unknown_field(): void
    {
        $service = $this->service([
            'getTicket' => fn (): TicketModel => $this->storedSubtask(),
            'patchTicket' => function (): never {
                throw new \RuntimeException('strict mode must not write a partially unknown patch');
            },
        ]);

        $this->expectException(ValidationException::class);

        $service->patchTicket(977, ['headline' => 'x', 'colour' => 'red'], strict: true);
    }

    public function test_patch_ticket_applies_known_fields_and_reports_ignored_ones(): void
    {
        $patched = null;
        $service = $this->service([
            'getTicket' => fn (): TicketModel => $this->storedSubtask(),
            'patchTicket' => function ($id, $params) use (&$patched): bool {
                $patched = $params;

                return true;
            },
        ]);

        $values = ['headline' => 'x', 'milestoneId' => 5, 'timeToFinish' => '10:00', 'colour' => 'red'];

        $this->assertSame(['colour'], $service->getIgnoredPatchFields($values));
        $this->assertTrue($service->patchTicket(977, ['headline' => 'x', 'colour' => 'red']));
        $this->assertSame('x', $patched['headline']);
    }

    public function test_patch_ticket_on_a_missing_ticket_is_not_found(): void
    {
        $service = $this->service(['getTicket' => fn (): bool => false]);

        $this->expectException(\Leantime\Core\Exceptions\NotFoundException::class);

        $service->patchTicket(404, ['headline' => 'x']);
    }

    // ---------------------------------------------------------------------
    // #3700: server-side modifiedAfter / statusType filters
    // ---------------------------------------------------------------------

    public function test_get_all_normalizes_the_watcher_filters(): void
    {
        $criteria = null;
        $service = $this->service([
            'getAllBySearchCriteria' => function ($searchCriteria) use (&$criteria): array {
                $criteria = $searchCriteria;

                return [];
            },
        ]);

        $service->getAll(['modifiedAfter' => '2026-07-27T02:00:00+02:00', 'statusType' => 'inprogress, not done'], 10);

        $this->assertSame('2026-07-27 00:00:00', $criteria['modifiedAfter'], 'ISO input is converted to a UTC database datetime');
        $this->assertSame('INPROGRESS,NOT_DONE', $criteria['statusType']);
    }

    /**
     * overdue uses the app's rule (DueDate::isOverdue): due before the start of the person's
     * today, in UTC, and not done.
     */
    public function test_get_all_overdue_is_due_before_the_start_of_the_persons_day(): void
    {
        $criteria = null;
        $service = $this->service([
            'getAllBySearchCriteria' => function ($searchCriteria) use (&$criteria): array {
                $criteria = $searchCriteria;

                return [];
            },
        ]);

        session(['usersettings.timezone' => 'America/Los_Angeles']);
        app()->forgetInstance(DateTimeHelper::class);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-23 10:00:00', 'America/Los_Angeles'));

        try {
            $service->getAll(['overdue' => true]);
            $this->assertSame('2026-12-23 08:00:00', $criteria['dueBefore'], 'midnight in Los Angeles, as UTC');
            $this->assertSame('NOT_DONE', $criteria['statusType'], 'a done to-do is never overdue');
            $this->assertArrayNotHasKey('overdue', $criteria);

            $service->getAll(['overdue' => 'true', 'statusType' => 'INPROGRESS', 'dueBefore' => '2026-12-01T00:00:00Z']);
            $this->assertSame('2026-12-01 00:00:00', $criteria['dueBefore'], 'an earlier dueBefore wins');
            $this->assertSame('INPROGRESS', $criteria['statusType']);

            $service->getAll(['overdue' => true, 'dueBefore' => '2027-01-11T00:00:00Z']);
            $this->assertSame('2026-12-23 08:00:00', $criteria['dueBefore'], 'a later dueBefore can\'t widen overdue');

            $service->getAll(['overdue' => false, 'dueBefore' => '2027-01-11T12:00:00-05:00']);
            $this->assertSame('2027-01-11 17:00:00', $criteria['dueBefore'], 'dueBefore alone is converted to UTC');
            $this->assertArrayNotHasKey('statusType', $criteria);
        } finally {
            CarbonImmutable::setTestNow();
            session(['usersettings.timezone' => 'UTC']);
            app()->forgetInstance(DateTimeHelper::class);
        }
    }

    public function test_get_all_refuses_overdue_with_done_and_unreadable_values(): void
    {
        $service = $this->service(['getAllBySearchCriteria' => fn (): array => []]);

        foreach ([
            ['overdue' => true, 'statusType' => 'DONE'],
            ['overdue' => true, 'status' => 'all', 'statusType' => 'new,done'],
            ['overdue' => 'sometimes'],
            ['dueBefore' => 'next-ish'],
            ['dueBefore' => '2026-02-30T00:00:00Z'],
            ['dueBefore' => '2026-12-23T25:00:00Z'],
        ] as $criteria) {
            try {
                $service->getAll($criteria);
                $this->fail('refused: '.json_encode($criteria));
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_get_all_rejects_an_unparseable_modified_after(): void
    {
        $service = $this->service(['getAllBySearchCriteria' => fn (): array => []]);

        $this->expectException(ValidationException::class);

        $service->getAll(['modifiedAfter' => 'yesterday-ish']);
    }

    public function test_get_all_rejects_an_unknown_status_type(): void
    {
        $service = $this->service(['getAllBySearchCriteria' => fn (): array => []]);

        $this->expectException(ValidationException::class);

        $service->getAll(['statusType' => 'WAITING']);
    }

    // ---------------------------------------------------------------------
    // #3703: compact status summary
    // ---------------------------------------------------------------------

    public function test_status_summary_counts_per_project_type_and_lists_active_tickets(): void
    {
        $activeCall = null;
        $service = $this->service([
            'countTicketsByProjectAndStatus' => fn (): array => [
                ['projectId' => 9, 'status' => 4, 'count' => 2],
                ['projectId' => 9, 'status' => 0, 'count' => 1],
                // In project 8 status 4 is a DONE status.
                ['projectId' => 8, 'status' => 4, 'count' => 1],
            ],
            'getActiveTicketSummaries' => function (...$args) use (&$activeCall): array {
                $activeCall = $args;

                return [
                    'rows' => [
                        ['id' => 2, 'headline' => 'B', 'type' => 'subtask', 'projectId' => 9, 'projectName' => 'P', 'status' => 4, 'editorId' => '', 'dependingTicketId' => 1, 'milestoneid' => null, 'dateToFinish' => null, 'lastModified' => '2026-07-28 10:00:00', 'commentCount' => 0],
                        ['id' => 1, 'headline' => 'A', 'type' => '', 'projectId' => 9, 'projectName' => 'P', 'status' => 4, 'editorId' => '2', 'dependingTicketId' => 0, 'milestoneid' => null, 'dateToFinish' => null, 'lastModified' => '2026-07-27 10:00:00', 'commentCount' => 3],
                    ],
                    'total' => 5,
                ];
            },
            'getStateLabels' => fn ($projectId): array => (int) $projectId === 8
                ? [3 => ['name' => 'Open', 'statusType' => 'NEW'], 4 => ['name' => 'Shipped', 'statusType' => 'DONE']]
                : $this->seedLabels(),
        ]);

        $summary = $service->getStatusSummary(modifiedAfter: '2026-07-01T00:00:00Z', includeSubtasks: false, activeLimit: 2);

        // Filtering, ordering and the limit are pushed down to the repository queries.
        $this->assertSame([null, '2026-07-01 00:00:00', false, 'INPROGRESS', 2], $activeCall);
        $this->assertSame(4, $summary['total']);
        $this->assertSame(['NEW' => 0, 'INPROGRESS' => 2, 'DONE' => 2], $summary['countsByType']);
        $this->assertSame('DONE', $summary['countsByStatus'][2]['statusType']);
        $this->assertSame([2, 1], array_column($summary['active'], 'id'));
        $this->assertSame(1, $summary['active'][0]['dependingTicketId'], 'the subtask carries its parent link');
        $this->assertNull($summary['active'][0]['editorId'], 'an unassigned ticket has a null editorId');
        $this->assertSame('task', $summary['active'][1]['type']);
        $this->assertSame(3, $summary['active'][1]['commentCount']);
        $this->assertSame(5, $summary['activeTotal']);
        $this->assertTrue($summary['activeTruncated']);
    }

    public function test_status_summary_tells_not_counted_from_removed_statuses_and_archived_is_done(): void
    {
        $service = $this->service([
            'countTicketsByProjectAndStatus' => fn (): array => [
                ['projectId' => 9, 'status' => 0, 'count' => 1],
                ['projectId' => 9, 'status' => 7, 'count' => 2], // "Not counted", saved without a name
                ['projectId' => 9, 'status' => 12, 'count' => 3], // removed from the project
                ['projectId' => 9, 'status' => -1, 'count' => 4],
                ['projectId' => 9, 'status' => null, 'count' => 5],
            ],
            'getActiveTicketSummaries' => fn (): array => ['rows' => [], 'total' => 0],
            'getStateLabels' => fn (): array => [
                0 => ['name' => 'Done', 'statusType' => 'DONE'],
                7 => ['name' => '', 'statusType' => 'NONE'],
                -1 => ['name' => 'Archived', 'statusType' => 'INPROGRESS'],
            ],
        ]);

        $summary = $service->getStatusSummary();

        $this->assertSame([15, 2], [$summary['total'], $summary['notCounted']]);
        $this->assertSame(['NEW' => 0, 'INPROGRESS' => 0, 'DONE' => 5, 'NONE' => 10], $summary['countsByType'], 'no status is neither done nor status 0');
    }

    /**
     * getNextWork orders open to-dos from data that already exists: in-progress milestones first,
     * then in-progress to-dos, then priority, effort and due date. Done to-dos, to-dos that start
     * later are left out, the tag filter goes to the repository; blocked ones go last.
     */
    public function test_next_work_follows_the_focus_order(): void
    {
        $row = fn (int $id, array $fields = []): array => $fields + [
            'id' => $id, 'headline' => "T{$id}", 'projectId' => 9, 'projectName' => 'Site', 'status' => 3,
            'type' => 'task', 'milestoneid' => 0, 'milestoneHeadline' => null, 'priority' => '', 'storypoints' => '',
            'dateToFinish' => null, 'editFrom' => null, 'tags' => 'claude-docs',
        ];
        $searches = [];
        $service = $this->service([
            'getAllBySearchCriteria' => function ($searchCriteria) use (&$searches, $row): array {
                $searches[] = $searchCriteria;

                return ($searchCriteria['type'] ?? '') === 'milestone'
                    ? [$row(50, ['type' => 'milestone', 'status' => 4])]
                    : [
                        $row(1, ['priority' => '1']),
                        $row(2, ['status' => 4]),
                        $row(3, ['milestoneid' => 50, 'milestoneHeadline' => 'Launch', 'priority' => '3']),
                        $row(4, ['status' => 1, 'priority' => '1']),
                        $row(5, ['editFrom' => '2099-01-01 09:00:00']),
                        $row(6, ['status' => 0]),
                        $row(8, ['priority' => '1', 'storypoints' => '2']),
                        $row(9, ['priority' => '1', 'storypoints' => '2', 'dateToFinish' => '2026-12-20 00:00:00']),
                    ];
            },
            'getStateLabels' => fn (): array => $this->seedLabels() + [1 => ['name' => 'status.blocked', 'statusType' => 'INPROGRESS', 'sortKey' => 2]],
        ]);

        $next = $service->getNextWork(projectId: 9, tag: 'Claude-Docs', limit: 5);

        $this->assertSame([3, 2, 9, 8, 1], array_column($next['items'], 'id'));
        $this->assertSame(6, $next['total'], 'done and later to-dos are left out; the blocked one is counted');
        $this->assertSame('Claude-Docs', $searches[1]['tags'], 'the repository matches tags, ignoring case');
        $this->assertArrayNotHasKey('tags', $searches[0], 'milestones in progress are read whatever their tags');
        $this->assertSame('claude-docs', $next['items'][0]['tags']);
        $this->assertSame('In a milestone that is in progress', $next['items'][0]['reason']);
        $this->assertSame(['id' => 50, 'headline' => 'Launch', 'inProgress' => true], $next['items'][0]['milestone']);
        $this->assertSame(9, $searches[1]['currentProject']);
        $this->assertSame('milestone', $searches[1]['excludeType']);

        $all = $service->getNextWork(projectId: 9, tag: 'claude-docs', limit: 10);
        $this->assertSame(4, end($all['items'])['id'], 'blocked comes last');
        $this->assertTrue(end($all['items'])['blocked']);
    }

    /**
     * Review follow-ups: every candidate is read (no cap), the assignee filter means the assignee,
     * a translated default "Blocked" still goes last, and within a focused milestone priority
     * decides, not whether a to-do is already in progress.
     */
    public function test_next_work_groups_assignee_and_translated_blocked(): void
    {
        $row = fn (int $id, array $fields = []): array => $fields + [
            'id' => $id, 'headline' => "T{$id}", 'projectId' => 9, 'projectName' => 'Site', 'status' => 3, 'type' => 'task',
            'milestoneid' => 50, 'milestoneHeadline' => 'Launch', 'priority' => '', 'storypoints' => '', 'dateToFinish' => null,
            'editFrom' => null, 'tags' => '', 'editorId' => '7',
        ];
        $limits = [];
        $service = $this->service([
            'getAllBySearchCriteria' => function ($searchCriteria, $sort = 'standard', $limit = null) use (&$limits, $row): array {
                $limits[] = $limit;

                return ($searchCriteria['type'] ?? '') === 'milestone'
                    ? [$row(50, ['type' => 'milestone', 'status' => 4])]
                    : [
                        $row(1, ['status' => 4, 'priority' => '5']),
                        $row(2, ['priority' => '1']),
                        $row(3, ['status' => 1, 'priority' => '1']),
                        $row(4, ['priority' => '1', 'editorId' => '8']),
                    ];
            },
            // Default labels come back translated, like the repository does for default statuses.
            'getStateLabels' => fn (): array => $this->seedLabels() + [1 => ['name' => 'Blocked', 'statusType' => 'INPROGRESS', 'sortKey' => 2]],
        ]);
        $translated = new \ReflectionProperty($service, 'language');
        $translated->setValue($service, $this->make(LanguageCore::class, ['__' => fn ($key) => $key === 'status.blocked' ? 'Blocked' : $key]));

        $next = $service->getNextWork(projectId: 9, userId: 7);

        $this->assertSame([null, null], $limits, 'no cap before filtering and ordering');
        $this->assertSame([2, 1, 3], array_column($next['items'], 'id'), 'Critical new before Lowest in progress in the same milestone; blocked last; #4 is assigned to someone else');
        $this->assertTrue($next['items'][2]['blocked']);
    }

    /**
     * "Blocked" doesn't depend on the language the labels were cached in: with the default
     * statuses it's the default Blocked status by id; with a project's own statuses it's the one
     * named Blocked.
     */
    public function test_next_work_finds_blocked_whatever_language_the_labels_were_cached_in(): void
    {
        $row = fn (int $id, int $projectId, int $status): array => [
            'id' => $id, 'headline' => "T{$id}", 'projectId' => $projectId, 'projectName' => "P{$projectId}", 'status' => $status, 'type' => 'task',
            'milestoneid' => 0, 'milestoneHeadline' => '', 'priority' => '', 'storypoints' => '', 'dateToFinish' => null,
            'editFrom' => null, 'tags' => '', 'editorId' => '7',
        ];
        $service = $this->service([
            'getAllBySearchCriteria' => fn ($searchCriteria): array => ($searchCriteria['type'] ?? '') === 'milestone'
                ? []
                : [$row(1, 11, 1), $row(2, 11, 3), $row(3, 12, 1), $row(4, 12, 8)],
            // Project 11: default statuses, cached by someone reading in German.
            // Project 12: its own statuses, where 1 is no longer Blocked and 8 is.
            'getStateLabels' => fn ($projectId): array => $projectId === 11
                ? $this->seedLabels() + [1 => ['name' => 'Blockiert', 'statusType' => 'INPROGRESS', 'sortKey' => 2]]
                : $this->seedLabels() + [1 => ['name' => 'Waiting on vendor', 'statusType' => 'INPROGRESS', 'sortKey' => 2], 8 => ['name' => 'status.blocked', 'statusType' => 'INPROGRESS', 'sortKey' => 5]],
            'hasStoredStateLabels' => fn (int $projectId): bool => $projectId === 12,
        ]);

        $blocked = array_column($service->getNextWork()['items'], 'blocked', 'id');

        $this->assertSame([1 => true, 2 => false, 3 => false, 4 => true], array_replace([1 => null, 2 => null, 3 => null, 4 => null], $blocked));
    }

    /**
     * Due dates come back as TicketFormatter shows them: the stored UTC date in the caller's
     * timezone, so a web end-of-day due date keeps its day west of UTC.
     */
    public function test_next_work_due_dates_are_in_the_callers_timezone(): void
    {
        CarbonImmutable::mixin(new CarbonMacros('America/Los_Angeles', 'en-US', 'm/d/Y', 'h:i A'));

        $row = fn (int $id, ?string $due): array => [
            'id' => $id, 'headline' => "T{$id}", 'projectId' => 9, 'projectName' => 'Site', 'status' => 3, 'type' => 'task',
            'milestoneid' => 0, 'milestoneHeadline' => '', 'priority' => '', 'storypoints' => '', 'dateToFinish' => $due,
            'editFrom' => null, 'tags' => '', 'editorId' => '7',
        ];
        $service = $this->service([
            'getAllBySearchCriteria' => fn ($searchCriteria): array => ($searchCriteria['type'] ?? '') === 'milestone'
                ? []
                : [$row(1, '2026-12-21 07:59:59'), $row(2, '2026-12-20 17:00:00'), $row(3, null)],
        ]);

        try {
            $due = array_column($service->getNextWork(projectId: 9)['items'], 'dueDate', 'id');
        } finally {
            CarbonImmutable::mixin(new CarbonMacros('UTC', 'en-US', 'Y-m-d', 'H:i'));
        }

        $this->assertSame('2026-12-20T23:59:59-08:00', $due[1], 'the end of Dec 20 in Los Angeles stays Dec 20');
        $this->assertSame('2026-12-20T09:00:00-08:00', $due[2]);
        $this->assertNull($due[3]);
    }

    /**
     * Without a projectId, a project where the caller's role lacks tickets.view is left out of
     * the items and the total, like a call that names that project is refused.
     */
    public function test_next_work_without_a_project_skips_projects_the_caller_cannot_view(): void
    {
        $row = fn (int $id, int $projectId): array => [
            'id' => $id, 'headline' => "T{$id}", 'projectId' => $projectId, 'projectName' => "P{$projectId}", 'status' => 3, 'type' => 'task',
            'milestoneid' => 0, 'milestoneHeadline' => '', 'priority' => '', 'storypoints' => '', 'dateToFinish' => null,
            'editFrom' => null, 'tags' => '', 'editorId' => '7',
        ];
        $checked = [];
        $permissions = $this->make(PermissionService::class, [
            'currentUserCan' => function ($permission, $projectId = null) use (&$checked): bool {
                $checked[] = [$permission, $projectId];

                return $projectId !== 12;
            },
        ]);
        $service = $this->service([
            'getAllBySearchCriteria' => fn ($searchCriteria): array => ($searchCriteria['type'] ?? '') === 'milestone'
                ? []
                : [$row(1, 11), $row(2, 12), $row(3, 11)],
            'getStateLabels' => fn (): array => $this->seedLabels(),
        ], $permissions);

        $next = $service->getNextWork();

        $this->assertSame([1, 3], array_column($next['items'], 'id'));
        $this->assertSame(2, $next['total']);
        $this->assertContains([TicketsPermissions::VIEW, 12], $checked);
    }

    public function test_status_summary_authorizes_an_explicit_project(): void
    {
        $denying = $this->make(PermissionService::class, [
            'currentUserCan' => fn (): bool => false,
            'authorize' => function (): never {
                throw new \Leantime\Core\Exceptions\AuthorizationException;
            },
        ]);
        $service = $this->service([
            'countTicketsByProjectAndStatus' => function (): never {
                throw new \RuntimeException('must not query a project the caller cannot view');
            },
        ], $denying);

        $this->expectException(\Leantime\Core\Exceptions\AuthorizationException::class);

        $service->getStatusSummary(projectId: 7);
    }

    public function test_numeric_status_ids_must_exist_in_the_project(): void
    {
        [$service, $created] = $this->creatingService();

        $service->addTicket(['headline' => 'A', 'projectId' => 9, 'status' => 4.0]);
        $this->assertSame(4, $created()['status']);

        // Non-integer values are rejected even on create (unknown whole ids fall back, see below).
        foreach ([3.9, '3.9', true] as $invalidStatus) {
            try {
                $service->addTicket(['headline' => 'A', 'projectId' => 9, 'status' => $invalidStatus]);
                $this->fail('status '.var_export($invalidStatus, true).' must be rejected');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('status', $e->getErrorData());
            }
        }
    }

    public function test_create_paths_fall_back_to_new_for_an_unknown_numeric_status_id(): void
    {
        // A project with a custom status set that has no status 3 (CSV/connector imports send 3).
        $customLabels = [
            10 => ['name' => 'Inbox', 'statusType' => 'NEW', 'sortKey' => 1],
            11 => ['name' => 'Doing', 'statusType' => 'INPROGRESS', 'sortKey' => 2],
            12 => ['name' => 'Shipped', 'statusType' => 'DONE', 'sortKey' => 3],
        ];
        $created = [];
        $service = $this->service([
            'getStateLabels' => fn (): array => $customLabels,
            'getTicket' => fn (): bool => false,
            'addTicket' => function ($values) use (&$created): int {
                $created[] = $values['status'];

                return 101;
            },
        ]);

        \Illuminate\Support\Facades\Log::spy();

        $this->assertSame(101, $service->addTicket(['headline' => 'Imported', 'projectId' => 9, 'status' => 3]));
        $this->assertSame(101, $service->quickAddTicket(['headline' => 'Imported', 'projectId' => 9, 'status' => '3']));
        $this->assertSame([10, 10], $created, 'unknown ids on create use the project NEW status');

        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->twice();

        // Names and non-integer values are still caller errors on create.
        $this->expectException(ValidationException::class);
        $service->addTicket(['headline' => 'Imported', 'projectId' => 9, 'status' => 'Nonexistent']);
    }

    public function test_update_paths_reject_an_unknown_numeric_status_id(): void
    {
        $service = $this->service([
            'getTicket' => fn (): TicketModel => $this->storedSubtask(),
            'updateTicket' => function (): never {
                throw new \RuntimeException('must not write a status the project does not define');
            },
            'patchTicket' => function (): never {
                throw new \RuntimeException('must not write a status the project does not define');
            },
        ]);

        foreach ([fn (): array|bool => $service->updateTicket(['id' => 977, 'status' => 99]), fn (): bool => $service->patch(977, ['status' => 99])] as $call) {
            try {
                $call();
                $this->fail('an explicit change to a non-existent status must fail');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('status', $e->getErrorData());
            }
        }
    }

    // ---------------------------------------------------------------------
    // Review follow-ups: moves and parent links on update
    // ---------------------------------------------------------------------

    public function test_update_ticket_requires_edit_on_the_target_project_when_moving(): void
    {
        $editOnlyInProject9 = $this->make(PermissionService::class, [
            'currentUserCan' => fn (string $key, ?int $projectId = null): bool => $projectId === 9,
            'authorize' => fn (): null => null,
        ]);
        $service = $this->service([
            'getTicket' => fn (): TicketModel => $this->storedSubtask(),
            'updateTicket' => function (): never {
                throw new \RuntimeException('must not move a ticket into a project without edit rights');
            },
        ], $editOnlyInProject9);

        $result = $service->updateTicket(['id' => 977, 'projectId' => 12]);

        $this->assertSame('error', $result['type']);
    }

    public function test_update_and_patch_reject_a_new_parent_the_caller_cannot_see(): void
    {
        $service = $this->service([
            'getTicket' => fn ($id): TicketModel|bool => (int) $id === 977 ? $this->storedSubtask() : false,
            'updateTicket' => function (): never {
                throw new \RuntimeException('must not link under an invisible parent');
            },
            'patchTicket' => function (): never {
                throw new \RuntimeException('must not link under an invisible parent');
            },
        ]);

        foreach ([fn (): array|bool => $service->updateTicket(['id' => 977, 'dependingTicketId' => 5555]), fn (): bool => $service->patch(977, ['dependingTicketId' => 5555])] as $call) {
            try {
                $call();
                $this->fail('a new parent must be visible to the caller');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('dependingTicketId', $e->getErrorData());
            }
        }
    }

    public function test_update_keeps_an_unchanged_parent_without_rechecking_it(): void
    {
        $written = null;
        $service = $this->service([
            // The stored parent (974) is not visible, but it is not being changed.
            'getTicket' => fn ($id): TicketModel|bool => (int) $id === 977 ? $this->storedSubtask() : false,
            'updateTicket' => function ($values) use (&$written): bool {
                $written = $values;

                return true;
            },
        ]);

        $this->assertTrue($service->updateTicket(['id' => 977, 'dependingTicketId' => 974, 'headline' => 'x']));
        $this->assertSame(974, $written['dependingTicketId']);
    }

    public function test_moving_without_a_status_maps_it_by_type_to_the_target_project(): void
    {
        $written = null;
        $targetLabels = [
            20 => ['name' => 'Inbox', 'statusType' => 'NEW', 'sortKey' => 1],
            21 => ['name' => 'Doing', 'statusType' => 'INPROGRESS', 'sortKey' => 2],
            22 => ['name' => 'Shipped', 'statusType' => 'DONE', 'sortKey' => 3],
        ];
        $stored = $this->storedSubtask();
        $stored->status = 4; // In Progress in project 9
        $stored->dependingTicketId = 0;

        $service = $this->service([
            'getStateLabels' => fn ($projectId): array => (int) $projectId === 12 ? $targetLabels : $this->seedLabels(),
            'getTicket' => fn (): TicketModel => $stored,
            'updateTicket' => function ($values) use (&$written): bool {
                $written = $values;

                return true;
            },
        ]);

        $this->assertTrue($service->updateTicket(['id' => 977, 'projectId' => 12]));
        $this->assertSame(12, (int) $written['projectId']);
        $this->assertSame(21, $written['status'], 'In Progress maps to the target project In Progress status');
    }

    public function test_update_ticket_preserves_the_creation_date(): void
    {
        $written = null;
        $stored = $this->storedSubtask();
        $stored->date = '2026-01-02 03:04:05';

        $service = $this->service([
            'getTicket' => fn (): TicketModel => $stored,
            'updateTicket' => function ($values) use (&$written): bool {
                $written = $values;

                return true;
            },
        ]);

        $service->updateTicket(['id' => 977, 'headline' => 'x', 'date' => '10/03/2026']);

        $this->assertSame('2026-01-02 03:04:05', $written['date']);
    }

    public function test_a_parent_from_another_project_is_rejected(): void
    {
        $service = $this->service([
            'getStateLabels' => fn (): array => $this->seedLabels(),
            // Ticket 500 is visible to the caller but lives in project 12.
            'getTicket' => fn ($id) => match ((int) $id) {
                977 => $this->storedSubtask(),
                500 => $this->make(TicketModel::class, ['id' => 500, 'projectId' => 12, 'headline' => 'Foreign']),
                default => false,
            },
            'addTicket' => function (): never {
                throw new \RuntimeException('must not create a subtask under a foreign-project parent');
            },
            'patchTicket' => function (): never {
                throw new \RuntimeException('must not re-parent under a foreign-project parent');
            },
        ]);

        $calls = [
            fn (): array|int|bool => $service->addTicket(['headline' => 'Sub', 'projectId' => 9, 'dependingTicketId' => 500]),
            fn (): bool => $service->patch(977, ['dependingTicketId' => 500]),
        ];

        foreach ($calls as $call) {
            try {
                $call();
                $this->fail('a parent must be in the same project as the child');
            } catch (ValidationException $e) {
                $this->assertStringContainsString('another project', $e->getClientMessage());
            }
        }
    }

    public function test_moving_a_subtask_detaches_a_parent_that_stays_in_the_old_project(): void
    {
        $written = null;
        $patched = null;
        $service = $this->service([
            'getStateLabels' => fn (): array => $this->seedLabels(),
            // The subtask (977) and its parent (974) are both in project 9.
            'getTicket' => fn ($id) => (int) $id === 974
                ? $this->make(TicketModel::class, ['id' => 974, 'projectId' => 9])
                : $this->storedSubtask(),
            'updateTicket' => function ($values) use (&$written): bool {
                $written = $values;

                return true;
            },
            'patchTicket' => function ($id, $params) use (&$patched): bool {
                $patched = $params;

                return true;
            },
        ]);

        \Illuminate\Support\Facades\Log::spy();

        $this->assertTrue($service->updateTicket(['id' => 977, 'projectId' => 12]));
        $this->assertSame('', $written['dependingTicketId'], 'the move succeeds and the foreign parent is detached');

        $this->assertTrue($service->patch(977, ['projectId' => 12]));
        $this->assertSame('', $patched['dependingTicketId']);

        \Illuminate\Support\Facades\Log::shouldHaveReceived('info')->with(\Mockery::pattern('/cleared dependingTicketId 974/'))->twice();
    }

    public function test_an_edit_without_a_move_keeps_the_parent(): void
    {
        $written = null;
        $service = $this->service([
            'getTicket' => fn (): TicketModel => $this->storedSubtask(),
            'updateTicket' => function ($values) use (&$written): bool {
                $written = $values;

                return true;
            },
        ]);

        $service->updateTicket(['id' => 977, 'projectId' => 9, 'headline' => 'x']);

        $this->assertSame(974, $written['dependingTicketId']);
    }

    public function test_a_move_clears_milestone_and_sprint_of_the_old_project(): void
    {
        $written = null;
        $service = $this->service([
            // Parent 974 and milestone 12 are in project 9; the ticket moves to 12.
            'getTicket' => fn ($id) => match ((int) $id) {
                974 => $this->make(TicketModel::class, ['id' => 974, 'projectId' => 9]),
                12 => $this->make(TicketModel::class, ['id' => 12, 'projectId' => 9, 'type' => 'milestone']),
                default => $this->storedSubtask(),
            },
            'updateTicket' => function ($values) use (&$written): bool {
                $written = $values;

                return true;
            },
        ], null, [12 => [$this->make(\Leantime\Domain\Sprints\Models\Sprints::class, ['id' => 40])]]);

        \Illuminate\Support\Facades\Log::spy();

        // The edit form re-posts the stored sprint/milestone unchanged: those are cleared, not rejected.
        $this->assertTrue($service->updateTicket(['id' => 977, 'projectId' => 12, 'sprint' => 3, 'milestoneid' => 12]));
        $this->assertSame('', $written['milestoneid']);
        $this->assertSame('', $written['sprint']);
        $this->assertSame('', $written['dependingTicketId']);

        \Illuminate\Support\Facades\Log::shouldHaveReceived('info')->times(3);
    }

    public function test_a_move_keeps_links_that_are_valid_in_the_target_and_accepts_a_target_sprint(): void
    {
        $patched = null;
        $service = $this->service([
            'getTicket' => fn ($id) => match ((int) $id) {
                974 => $this->make(TicketModel::class, ['id' => 974, 'projectId' => 12]),
                12 => $this->make(TicketModel::class, ['id' => 12, 'projectId' => 12, 'type' => 'milestone']),
                default => $this->storedSubtask(),
            },
            'patchTicket' => function ($id, $params) use (&$patched): bool {
                $patched = $params;

                return true;
            },
        ], null, [12 => [$this->make(\Leantime\Domain\Sprints\Models\Sprints::class, ['id' => 40])]]);

        $this->assertTrue($service->patch(977, ['projectId' => 12, 'sprint' => 40]));
        $this->assertSame(40, $patched['sprint']);
        $this->assertArrayNotHasKey('milestoneid', $patched, 'a milestone already in the target project is kept');
        $this->assertArrayNotHasKey('dependingTicketId', $patched);
    }

    public function test_a_move_rejects_an_explicit_milestone_or_sprint_from_another_project(): void
    {
        $service = $this->service([
            'getTicket' => fn ($id) => match ((int) $id) {
                55 => $this->make(TicketModel::class, ['id' => 55, 'projectId' => 9, 'type' => 'milestone']),
                default => $this->storedSubtask(),
            },
            'patchTicket' => function (): never {
                throw new \RuntimeException('must not move with links from another project');
            },
        ], null, [12 => [$this->make(\Leantime\Domain\Sprints\Models\Sprints::class, ['id' => 40])]]);

        foreach ([['milestoneid' => 55], ['sprint' => 41]] as $link) {
            try {
                $service->patch(977, ['projectId' => 12] + $link);
                $this->fail('an explicit link from another project must be rejected on a move');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey(array_key_first($link), $e->getErrorData());
            }
        }
    }

    /**
     * The milestone column is milestoneid, while addTask and bulkAddTasks call the field
     * "milestone". Edits and new to-dos take milestone, milestoneId and milestoneid alike.
     */
    public function test_milestone_field_names_all_reach_milestoneid(): void
    {
        $patched = [];
        $added = [];
        $service = $this->service([
            'getTicket' => fn (): TicketModel => $this->storedSubtask(),
            'patchTicket' => function ($id, $params) use (&$patched): true {
                $patched[] = $params;

                return true;
            },
            'addTicket' => function ($values) use (&$added): int {
                $added[] = $values['milestoneid'];

                return 101;
            },
        ]);

        $this->assertSame([], $service->getIgnoredPatchFields(['milestone' => 786]));
        $this->assertSame(['milestone'], $service->getIgnoredPatchFields(['milestone' => 786, 'milestoneId' => 12]), 'milestoneid named too: it wins');

        $service->patchTicket(977, ['Milestone' => 786]);
        $service->patchTicket(977, ['milestoneId' => 12]);
        $this->assertSame(786, $patched[0]['milestoneid'] ?? null);
        $this->assertArrayNotHasKey('Milestone', $patched[0]);
        $this->assertSame(12, $patched[1]['milestoneId'] ?? $patched[1]['milestoneid'] ?? null);

        $service->addTicket(['headline' => 'A', 'projectId' => 9, 'milestone' => 786]);
        $service->addTicket(['headline' => 'B', 'projectId' => 9, 'milestoneId' => 12]);
        $service->quickAddTicket(['headline' => 'C', 'projectId' => 9, 'milestoneId' => 5]);
        $service->quickAddTicket(['headline' => 'D', 'projectId' => 9, 'milestone' => null, 'milestoneid' => 6]);
        $service->quickAddTicket(['headline' => 'E', 'projectId' => 9]);
        $this->assertSame([786, 12, 5, 6, ''], $added);
    }
}

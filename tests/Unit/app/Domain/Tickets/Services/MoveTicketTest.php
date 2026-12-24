<?php

namespace Unit\app\Domain\Tickets\Services;

use Carbon\CarbonImmutable;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Configuration\Environment as EnvironmentCore;
use Leantime\Core\Exceptions\AuthorizationException;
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
use Leantime\Domain\Tickets\Repositories\TicketHistory;
use Leantime\Domain\Tickets\Repositories\Tickets as TicketRepository;
use Leantime\Domain\Tickets\Services\Tickets as TicketsService;
use Leantime\Domain\Timesheets\Repositories\Timesheets as TimesheetRepository;
use Leantime\Domain\Timesheets\Services\Timesheets as TimesheetService;
use Unit\TestCase;

/**
 * Moving a To-Do to another project takes its subtasks with it, so the To-Do is not split across
 * two projects.
 */
final class MoveTicketTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /** Stored ticket rows by id; the stubbed repository reads and writes them. */
    private array $tickets = [];

    /** Projects the caller may not edit. */
    private array $refusedProjects = [];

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
        session(['userdata' => ['id' => 1, 'role' => 'admin', 'name' => 'Admin']]);

        app()->instance(EnvironmentCore::class, $this->make(EnvironmentCore::class, [
            'defaultTimezone' => 'UTC',
            'language' => 'en-US',
        ]));

        CarbonImmutable::mixin(new CarbonMacros('UTC', 'en-US', 'Y-m-d', 'H:i'));

        // Project 1: milestone 20 and sprint 5. To-Do 14 has the subtasks 15 and 16, and 15 has
        // the subtask 18. To-Do 17 is unrelated.
        $ticket = fn (int $id, string $type, int $parent): array => [
            'id' => $id,
            'projectId' => 1,
            'type' => $type,
            'headline' => "Ticket {$id}",
            'status' => 3,
            'dependingTicketId' => $parent,
            'milestoneid' => $type === 'milestone' ? 0 : 20,
            'sprint' => $type === 'milestone' ? 0 : 5,
        ];

        $this->tickets = [
            20 => $ticket(20, 'milestone', 0),
            14 => $ticket(14, 'task', 0),
            15 => $ticket(15, 'subtask', 14),
            16 => $ticket(16, 'subtask', 14),
            17 => $ticket(17, 'task', 0),
            18 => $ticket(18, 'subtask', 15),
        ];
    }

    private function service(): TicketsService
    {
        $ticketRepository = $this->make(TicketRepository::class, [
            'getTicket' => fn ($id) => isset($this->tickets[(int) $id])
                ? $this->make(TicketModel::class, $this->tickets[(int) $id])
                : false,
            'getSubtasksByParent' => fn (int $parentId): array => array_values(array_filter(
                $this->tickets,
                fn (array $row): bool => (int) $row['dependingTicketId'] === $parentId,
            )),
            'patchTicket' => function ($id, array $params): bool {
                $this->tickets[(int) $id] = array_merge($this->tickets[(int) $id], $params);

                return true;
            },
            'getStateLabels' => fn (): array => [
                3 => ['name' => 'status.new', 'statusType' => 'NEW', 'sortKey' => 1],
                0 => ['name' => 'status.done', 'statusType' => 'DONE', 'sortKey' => 5],
                -1 => ['name' => 'status.archived', 'statusType' => 'DONE', 'sortKey' => 6],
            ],
            'hasStoredStateLabels' => fn (): bool => false,
        ]);

        $service = new TicketsService(
            language: $this->make(LanguageCore::class, ['__' => fn ($key) => $key]),
            ticketRepository: $ticketRepository,
            timesheetsRepo: $this->make(TimesheetRepository::class),
            settingsRepo: $this->make(SettingRepository::class),
            projectService: $this->make(ProjectService::class, [
                'isUserAssignedToProject' => fn (): bool => true,
                'notifyProjectUsers' => fn (): null => null,
                // Only once Projects::canHoldTodos() exists (#4273).
                ...(method_exists(ProjectService::class, 'canHoldTodos') ? ['canHoldTodos' => fn (): bool => true] : []),
            ]),
            timesheetService: $this->make(TimesheetService::class, ['isClocked' => fn (): bool => false]),
            sprintService: $this->make(SprintService::class, [
                'getAllSprints' => fn ($projectId = null): array => (int) $projectId === 1 ? [(object) ['id' => 5]] : [],
            ]),
            ticketHistoryRepo: $this->make(TicketHistory::class),
            goalcanvasService: $this->make(Goalcanvas::class),
            dateTimeHelper: $this->make(DateTimeHelper::class, ['userNow' => fn () => CarbonImmutable::now('UTC')]),
            commentService: $this->make(CommentService::class),
            clientService: $this->make(ClientService::class),
            projectModules: $this->allModulesOn(),
        );

        $service->setPermissionService($this->make(PermissionService::class, [
            'currentUserCan' => fn (): bool => true,
            'authorize' => function (string $permission, ?int $projectId = null): void {
                if (in_array($projectId, $this->refusedProjects, true)) {
                    throw new AuthorizationException;
                }
            },
        ]));

        return $service;
    }

    public function test_moving_a_todo_moves_its_subtasks_and_keeps_them_under_it(): void
    {
        $this->assertTrue($this->service()->moveTicket(14, 2));

        $this->assertSame(2, (int) $this->tickets[14]['projectId']);

        foreach ([15 => 14, 16 => 14, 18 => 15] as $subtaskId => $parentId) {
            $subtask = $this->tickets[$subtaskId];
            $this->assertSame(2, (int) $subtask['projectId'], "Subtask {$subtaskId} stays in the old project.");
            $this->assertSame($parentId, (int) $subtask['dependingTicketId'], "Subtask {$subtaskId} lost its parent.");
            // The milestone and sprint belong to the old project, as they do for the To-Do itself.
            $this->assertEmpty($subtask['milestoneid']);
            $this->assertEmpty($subtask['sprint']);
        }
    }

    public function test_moving_a_todo_leaves_other_todos_in_the_project(): void
    {
        $this->service()->moveTicket(14, 2);

        $this->assertSame(1, (int) $this->tickets[17]['projectId']);
        $this->assertSame(1, (int) $this->tickets[20]['projectId']);
    }

    public function test_nothing_moves_when_a_subtask_may_not_be_edited(): void
    {
        $this->tickets[18]['projectId'] = 3;
        $this->refusedProjects = [3];
        $before = $this->tickets;

        try {
            $this->service()->moveTicket(14, 2);
            $this->fail('Moving a subtask out of a project the caller cannot edit must be refused.');
        } catch (AuthorizationException) {
            $this->assertSame($before, $this->tickets);
        }
    }

    public function test_an_archived_subtask_stays_archived(): void
    {
        $this->tickets[15]['status'] = -1;
        $this->tickets[16]['status'] = 0;

        $this->assertTrue($this->service()->moveTicket(14, 2));

        $this->assertSame(2, (int) $this->tickets[15]['projectId']);
        $this->assertSame(-1, (int) $this->tickets[15]['status']);
        $this->assertSame(0, (int) $this->tickets[16]['status']);
    }
}

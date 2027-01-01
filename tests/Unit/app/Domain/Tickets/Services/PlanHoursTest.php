<?php

namespace Unit\app\Domain\Tickets\Services;

use Carbon\CarbonImmutable;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Configuration\Environment as EnvironmentCore;
use Leantime\Core\Events\EventDispatcher;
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
use Leantime\Domain\Tickets\Repositories\TicketHistory;
use Leantime\Domain\Tickets\Repositories\Tickets as TicketRepository;
use Leantime\Domain\Tickets\Services\Tickets as TicketsService;
use Leantime\Domain\Timesheets\Repositories\Timesheets as TimesheetRepository;
use Leantime\Domain\Timesheets\Services\Timesheets as TimesheetService;
use Leantime\Domain\Users\Repositories\Users as UserRepository;
use Unit\TestCase;

/**
 * Planned hours keep fractions of an hour: 0.25 is 15 minutes. The column is a float, but quick
 * add (used by addTask, createSubtasksForTask, JSON-RPC and the web quick add) used to cast to int.
 */
final class PlanHoursTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private const TEAM = [1, 2];

    private const STRINGS = [
        'notifications.assignee_not_on_project_team' => "%1\$s can't see the %2\$s project because they aren't on its team. Add them to the team first, or pick someone who is on it.",
        'notifications.collaborator_not_on_project_team' => "%1\$s can't see the %2\$s project because they aren't on its team. Add them to the team first, or leave them off.",
        'notifications.ticket_user_not_found' => 'There is no user with ID %s.',
        'notifications.ticket_user_id_invalid' => "'%s' is not a user ID. Use a user's ID number, or 0 for no one.",
    ];

    /** @var array<int, array<string, mixed>> Every patchTicket() write that reached the repository. */
    private array $patches = [];

    /** @var array<int, array<string, mixed>> Every addTicket() write that reached the repository. */
    private array $adds = [];

    /** @var array<int, array<string, mixed>> Every updateTicket() write that reached the repository. */
    private array $updates = [];

    /** @var array<int, array<int, mixed>> The collaborator lists patch() wrote. */
    private array $collaboratorWrites = [];

    private array $dispatcherSnapshot = [];

    private const DISPATCHER_PROPS = [
        'eventRegistry',
        'filterRegistry',
        'available_hooks',
        'patternMatchCache',
        'compiledPatternCache',
        'eventRegistryVersion',
        'filterRegistryVersion',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        session(['usersettings.timezone' => 'UTC']);
        session(['usersettings.language' => 'en-US']);
        session(['usersettings.date_format' => 'Y-m-d']);
        session(['usersettings.time_format' => 'H:i']);
        session(['userdata' => ['id' => 1, 'role' => 'editor', 'name' => 'Caller']]);
        session(['currentProject' => 7]);

        app()->instance(EnvironmentCore::class, $this->make(EnvironmentCore::class, [
            'defaultTimezone' => 'UTC',
            'language' => 'en-US',
        ]));
        app()->instance(LanguageCore::class, $this->language());
        app()->instance(UserRepository::class, $this->make(UserRepository::class, [
            'getUser' => fn ($id): array|false => match ((int) $id) {
                1 => ['id' => 1, 'firstname' => 'Gloria', 'lastname' => 'F'],
                2 => ['id' => 2, 'firstname' => 'Ana', 'lastname' => 'B'],
                64 => ['id' => 64, 'firstname' => 'Marcel', 'lastname' => 'H'],
                default => false,
            },
        ]));

        CarbonImmutable::mixin(new CarbonMacros('UTC', 'en-US', 'Y-m-d', 'H:i'));

        $reflection = new \ReflectionClass(EventDispatcher::class);
        foreach (self::DISPATCHER_PROPS as $prop) {
            $this->dispatcherSnapshot[$prop] = $reflection->getProperty($prop)->getValue();
        }

        $this->patches = [];
        $this->adds = [];
        $this->updates = [];
        $this->collaboratorWrites = [];
    }

    protected function tearDown(): void
    {
        $reflection = new \ReflectionClass(EventDispatcher::class);
        foreach ($this->dispatcherSnapshot as $prop => $value) {
            $reflection->getProperty($prop)->setValue(null, $value);
        }

        parent::tearDown();
    }

    public function test_quick_add_keeps_fractions_of_an_hour(): void
    {
        $service = $this->buildService();

        $service->quickAddTicket(['headline' => 'Short call', 'projectId' => 7, 'planHours' => 0.25]);
        $service->quickAddTicket(['headline' => 'Review', 'projectId' => 7, 'planHours' => '0.5']);
        $service->quickAddTicket(['headline' => 'Workshop', 'projectId' => 7, 'planHours' => 2]);
        $service->quickAddTicket(['headline' => 'No plan', 'projectId' => 7]);

        $this->assertSame(0.25, $this->adds[0]['planHours'], '15 minutes is no longer saved as 0');
        $this->assertSame(0.5, $this->adds[1]['planHours']);
        $this->assertSame(2.0, $this->adds[2]['planHours']);
        $this->assertSame('', $this->adds[3]['planHours'], 'not given stays not set');
    }

    public function test_quick_add_refuses_planned_hours_that_are_not_a_number_of_hours(): void
    {
        foreach (['half an hour', -1, '1e309', '1e39', 100000.5, NAN] as $value) {
            try {
                $this->buildService()->quickAddTicket(['headline' => 'Call', 'projectId' => 7, 'planHours' => $value]);
                $this->fail('Expected planHours '.var_export($value, true).' to be refused.');
            } catch (ValidationException $e) {
                $this->assertStringContainsString('planHours must be a number of hours', $e->getMessage());
            }
        }

        $this->assertSame([], $this->adds, 'nothing is written');
    }

    private function language(): LanguageCore
    {
        return $this->make(LanguageCore::class, ['__' => fn ($key) => self::STRINGS[$key] ?? $key]);
    }

    /**
     * A service whose tickets all live in project 7; writes always succeed.
     *
     * @param  array<int, int>  $storedCollaborators
     */
    private function buildService(int $storedAssignee = 1, array $storedCollaborators = []): TicketsService
    {
        $ticketRepository = $this->make(TicketRepository::class, [
            'getTicket' => fn ($id) => $this->make(TicketModel::class, [
                'id' => (int) $id,
                'projectId' => 7,
                'headline' => 'T'.$id,
                'type' => 'task',
                'status' => 3,
                'editorId' => $storedAssignee,
                'collaborators' => $storedCollaborators,
                'dependingTicketId' => 0,
            ]),
            'patchTicket' => function ($id, $values): bool {
                $this->patches[] = $values;

                return true;
            },
            'addTicket' => function ($values): int {
                $this->adds[] = $values;

                return 77;
            },
            'updateTicket' => function ($values): bool {
                $this->updates[] = $values;

                return true;
            },
            'removeCollaborators' => fn (): bool => true,
            'addCollaborators' => function ($id, $collaborators): bool {
                $this->collaboratorWrites[] = $collaborators;

                return true;
            },
            'getStateLabels' => fn (): array => [
                0 => ['name' => 'Done', 'statusType' => 'DONE'],
                3 => ['name' => 'New', 'statusType' => 'NEW'],
            ],
        ]);

        $service = new TicketsService(
            language: $this->language(),
            ticketRepository: $ticketRepository,
            timesheetsRepo: $this->make(TimesheetRepository::class),
            settingsRepo: $this->make(SettingRepository::class),
            projectService: $this->make(ProjectService::class, [
                'canHoldTodos' => true,
                'isUserAssignedToProject' => fn ($userId, $projectId): bool => (int) $projectId === 7 && in_array((int) $userId, self::TEAM, true),
                'getProject' => fn ($id): array => ['id' => (int) $id, 'name' => 'Customer Service'],
                'getProjectRole' => fn (): string => '',
                'notifyProjectUsers' => fn (): null => null,
            ]),
            timesheetService: $this->make(TimesheetService::class, ['isClocked' => fn (): bool => false]),
            sprintService: $this->make(SprintService::class),
            ticketHistoryRepo: $this->make(TicketHistory::class),
            goalcanvasService: $this->make(Goalcanvas::class),
            dateTimeHelper: $this->make(DateTimeHelper::class, ['userNow' => fn () => CarbonImmutable::now('UTC')]),
            commentService: $this->make(CommentService::class),
            clientService: $this->make(ClientService::class),
            projectModules: $this->allModulesOn(),
        );
        $service->setPermissionService($this->make(PermissionService::class, [
            'currentUserCan' => fn (): bool => true,
            'authorize' => fn (): null => null,
        ]));

        return $service;
    }
}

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
use Leantime\Domain\Projects\Repositories\Projects as ProjectRepository;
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
 * To-dos, subtasks and milestones live in projects only (#4015). Strategies and programs group
 * projects and can show their to-dos, but never own any.
 *
 * Project 7 is a project, 8 a strategy, 9 a program; 10 has no type (older projects), 11 an
 * empty type. Ticket 5 is in project 7; ticket 6 was saved in strategy 8 before this check.
 */
final class TodosOnlyInProjectsTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private const MESSAGE = 'To-dos and milestones can only be in a project, not in a strategy or program. Pick a project.';

    private const PROJECTS = [
        7 => ['id' => 7, 'name' => 'Website', 'type' => 'project'],
        8 => ['id' => 8, 'name' => 'Growth', 'type' => 'strategy'],
        9 => ['id' => 9, 'name' => 'Outreach', 'type' => 'program'],
        10 => ['id' => 10, 'name' => 'Legacy', 'type' => null],
        11 => ['id' => 11, 'name' => 'Imported', 'type' => ''],
    ];

    /** @var array<int, array<string, mixed>> Every write that reached the ticket repository. */
    private array $writes = [];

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

        CarbonImmutable::mixin(new CarbonMacros('UTC', 'en-US', 'Y-m-d', 'H:i'));

        $reflection = new \ReflectionClass(EventDispatcher::class);
        foreach (self::DISPATCHER_PROPS as $prop) {
            $this->dispatcherSnapshot[$prop] = $reflection->getProperty($prop)->getValue();
        }

        $this->writes = [];
    }

    protected function tearDown(): void
    {
        $reflection = new \ReflectionClass(EventDispatcher::class);
        foreach ($this->dispatcherSnapshot as $prop => $value) {
            $reflection->getProperty($prop)->setValue(null, $value);
        }

        parent::tearDown();
    }

    public function test_quick_add_in_a_strategy_or_program_is_refused_and_nothing_is_written(): void
    {
        foreach ([8, 9] as $projectId) {
            $this->assertRefused(fn (): array|bool|int => $this->buildService()->quickAddTicket(['headline' => 'Call donors', 'projectId' => $projectId]));
        }

        $this->assertSame([], $this->writes);
    }

    public function test_quick_add_without_a_project_uses_the_open_one_and_is_refused_in_a_strategy(): void
    {
        session(['currentProject' => 8]);

        $this->assertRefused(fn (): array|bool|int => $this->buildService()->quickAddTicket(['headline' => 'Call donors']));
        $this->assertSame([], $this->writes);
    }

    public function test_add_ticket_and_milestone_in_a_strategy_or_program_are_refused(): void
    {
        $service = $this->buildService();

        $this->assertRefused(fn (): array|int|bool => $service->addTicket(['headline' => 'Call donors', 'projectId' => 8]));
        $this->assertRefused(fn (): array|bool|int => $service->quickAddMilestone(['headline' => 'Launch', 'projectId' => 9]));
        $this->assertSame([], $this->writes);
    }

    public function test_projects_of_every_type_spelling_still_take_to_dos(): void
    {
        $service = $this->buildService();

        foreach ([7, 10, 11] as $projectId) {
            $this->assertSame(77, $service->quickAddTicket(['headline' => 'Call donors', 'projectId' => $projectId]));
        }
        $this->assertSame(77, $service->quickAddMilestone(['headline' => 'Launch', 'projectId' => 7]));
        $this->assertCount(4, $this->writes);
    }

    public function test_a_subtask_of_a_to_do_left_in_a_strategy_is_refused(): void
    {
        $service = $this->buildService();

        $this->assertRefused(fn (): int|false => $service->addSubtask(6, ['headline' => 'Draft the email']));
        // The ticket modal and the My ToDos widget add subtasks through upsertSubtask().
        $this->assertRefused(fn (): bool => $service->upsertSubtask(['headline' => 'Draft the email'], 6));
        $this->assertSame([], $this->writes);
    }

    public function test_moving_a_to_do_into_a_strategy_or_program_is_refused(): void
    {
        $service = $this->buildService();

        $this->assertRefused(fn (): bool => $service->patch(5, ['projectId' => 8]));
        $this->assertRefused(fn (): bool => $service->moveTicket(5, 9));
        $this->assertRefused(fn (): array|bool => $service->updateTicket(['id' => 5, 'headline' => 'T5', 'projectId' => 9]));
        $this->assertSame([], $this->writes);
    }

    public function test_a_to_do_already_in_a_strategy_still_saves_and_can_move_out(): void
    {
        $service = $this->buildService();

        // Editing it without moving it isn't refused: it was there before this check.
        $this->assertTrue($service->patch(6, ['headline' => 'Renamed']));
        $this->assertTrue($service->updateTicket(['id' => 6, 'headline' => 'Renamed again', 'projectId' => 8]));

        // Moving it to a project is how people get it out.
        $this->assertTrue($service->patch(6, ['projectId' => 7]));
        $this->assertCount(3, $this->writes);
    }

    public function test_project_pickers_leave_out_strategies_and_programs_but_keep_the_current_one(): void
    {
        $projectService = $this->projectService();
        $rows = array_values(self::PROJECTS);

        $this->assertSame([7, 10, 11], array_column($projectService->todoProjects($rows), 'id'));
        $this->assertSame([7, 8, 10, 11], array_column($projectService->todoProjects($rows, 8), 'id'));
        $this->assertSame([], $projectService->todoProjects(false));
    }

    public function test_can_hold_todos_answers_per_project_type(): void
    {
        $projectService = $this->projectService();

        $this->assertTrue($projectService->canHoldTodos(7));
        $this->assertFalse($projectService->canHoldTodos(8));
        $this->assertFalse($projectService->canHoldTodos(9));
        $this->assertTrue($projectService->canHoldTodos(10));
        $this->assertTrue($projectService->canHoldTodos(11));
        // Unknown projects are left to the caller's own not-found and access checks.
        $this->assertTrue($projectService->canHoldTodos(404));
    }

    public function test_a_saved_my_todos_filter_for_a_strategy_falls_back_to_all_projects(): void
    {
        // The widget no longer lists strategies or programs; a filter saved for one would keep
        // hiding the person's other to-dos with no tab to switch it off.
        $filter = new \ReflectionMethod(TicketsService::class, 'toDoWidgetProjectFilter');
        $service = $this->buildService();
        $listed = [self::PROJECTS[7], self::PROJECTS[10]];

        session(['userHomeProjectFilter' => '8']);
        $this->assertSame('', $filter->invoke($service, [], $listed));
        $this->assertSame('', session('userHomeProjectFilter'));

        session(['userHomeProjectFilter' => '7']);
        $this->assertSame('7', $filter->invoke($service, [], $listed));
        $this->assertSame('10', $filter->invoke($service, ['projectFilter' => '10'], $listed));
        $this->assertSame('10', session('userHomeProjectFilter'));
        $this->assertSame('', $filter->invoke($service, ['projectFilter' => 'all'], $listed));
    }

    /**
     * Runs $write and checks it was refused with the to-do project message on projectId.
     */
    private function assertRefused(callable $write): void
    {
        try {
            $write();
            $this->fail('Expected the write to be refused.');
        } catch (ValidationException $e) {
            $this->assertSame(self::MESSAGE, $e->getClientMessage());
            $this->assertSame(['projectId' => [self::MESSAGE]], $e->getErrorData());
        }
    }

    private function language(): LanguageCore
    {
        return $this->make(LanguageCore::class, [
            '__' => fn ($key) => $key === 'notifications.todos_only_in_projects' ? self::MESSAGE : $key,
        ]);
    }

    /**
     * The real project service, reading project types from a stubbed repository.
     */
    private function projectService(): ProjectService
    {
        return $this->make(ProjectService::class, [
            'projectRepository' => $this->make(ProjectRepository::class, [
                'getProject' => fn ($id) => self::PROJECTS[(int) $id] ?? false,
            ]),
            'isUserAssignedToProject' => fn (): bool => true,
            'getProject' => fn ($id) => self::PROJECTS[(int) $id] ?? false,
            'getProjectRole' => fn (): string => '',
            'notifyProjectUsers' => fn (): null => null,
        ]);
    }

    private function buildService(): TicketsService
    {
        $ticketRepository = $this->make(TicketRepository::class, [
            'getTicket' => fn ($id) => in_array((int) $id, [5, 6], true) ? $this->make(TicketModel::class, [
                'id' => (int) $id,
                'projectId' => (int) $id === 6 ? 8 : 7,
                'headline' => 'T'.$id,
                'type' => 'task',
                'status' => 3,
                'editorId' => 1,
                'collaborators' => [],
                'dependingTicketId' => 0,
                'milestoneid' => 0,
                'sprint' => 0,
            ]) : false,
            'getSubtasksByParent' => fn (): array => [],
            'patchTicket' => function ($id, $values): bool {
                $this->writes[] = $values;

                return true;
            },
            'addTicket' => function ($values): int {
                $this->writes[] = $values;

                return 77;
            },
            'updateTicket' => function ($values): bool {
                $this->writes[] = $values;

                return true;
            },
            'removeCollaborators' => fn (): bool => true,
            'addCollaborators' => fn (): bool => true,
            'getStateLabels' => fn (): array => [
                0 => ['name' => 'Done', 'statusType' => 'DONE'],
                3 => ['name' => 'New', 'statusType' => 'NEW'],
            ],
        ]);

        $service = new TicketsService(
            language: $this->language(),
            ticketRepository: $ticketRepository,
            timesheetsRepo: $this->make(TimesheetRepository::class, ['hasTimeOnTicket' => fn (): bool => false]),
            settingsRepo: $this->make(SettingRepository::class),
            projectService: $this->projectService(),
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

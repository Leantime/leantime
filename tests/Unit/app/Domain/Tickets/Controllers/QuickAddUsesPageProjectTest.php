<?php

namespace Unit\app\Domain\Tickets\Controllers;

use Carbon\CarbonImmutable;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Configuration\Environment as EnvironmentCore;
use Leantime\Core\Events\EventDispatcher;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\Language as LanguageCore;
use Leantime\Core\Support\CarbonMacros;
use Leantime\Core\Support\DateTimeHelper;
use Leantime\Core\UI\Template;
use Leantime\Domain\Clients\Services\Clients as ClientService;
use Leantime\Domain\Comments\Services\Comments as CommentService;
use Leantime\Domain\Goalcanvas\Services\Goalcanvas;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Setting\Repositories\Setting as SettingRepository;
use Leantime\Domain\Sprints\Services\Sprints as SprintService;
use Leantime\Domain\Tickets\Controllers\ShowKanban;
use Leantime\Domain\Tickets\Controllers\ShowList;
use Leantime\Domain\Tickets\Repositories\TicketHistory;
use Leantime\Domain\Tickets\Repositories\Tickets as TicketRepository;
use Leantime\Domain\Tickets\Services\KanbanViewSettings;
use Leantime\Domain\Tickets\Services\Tickets as TicketsService;
use Leantime\Domain\Timesheets\Repositories\Timesheets as TimesheetRepository;
use Leantime\Domain\Timesheets\Services\Timesheets as TimesheetService;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Unit\TestCase;

/**
 * Quick add on the board and the list saves to the project of the page it was typed on, even when
 * another tab has switched the session to a different project since. The page sends its project
 * with the form; create rights are checked on that project, a status the project doesn't have
 * becomes the project's "new" status, and a form without the field (a page loaded before this
 * change) still saves to the session's project. The session's project is never changed.
 */
class QuickAddUsesPageProjectTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /** The project tab A shows. */
    private const PAGE_PROJECT = 5;

    /** The project tab B switched the session to. */
    private const SESSION_PROJECT = 4;

    /** Each project's statuses. Status 7 exists only in the session's project. */
    private const STATUSES = [
        self::PAGE_PROJECT => [
            3 => ['name' => 'New', 'statusType' => 'NEW'],
            4 => ['name' => 'In Progress', 'statusType' => 'INPROGRESS'],
            0 => ['name' => 'Done', 'statusType' => 'DONE'],
        ],
        self::SESSION_PROJECT => [
            6 => ['name' => 'To Do', 'statusType' => 'NEW'],
            7 => ['name' => 'Review', 'statusType' => 'INPROGRESS'],
            0 => ['name' => 'Done', 'statusType' => 'DONE'],
        ],
    ];

    private const DISPATCHER_PROPS = [
        'eventRegistry',
        'filterRegistry',
        'available_hooks',
        'patternMatchCache',
        'compiledPatternCache',
        'eventRegistryVersion',
        'filterRegistryVersion',
    ];

    /** @var array<int, array<string, mixed>> Every addTicket() write that reached the repository. */
    private array $adds = [];

    /** @var array<int, array{0: string, 1: int|null}> Every permission check, as [permission, project]. */
    private array $checks = [];

    private array $dispatcherSnapshot = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }
        if (! defined('CURRENT_URL')) {
            define('CURRENT_URL', 'http://localhost/tickets/showKanban');
        }

        session(['usersettings.timezone' => 'UTC']);
        session(['usersettings.language' => 'en-US']);
        session(['usersettings.date_format' => 'Y-m-d']);
        session(['usersettings.time_format' => 'H:i']);
        session(['userdata' => ['id' => 2, 'role' => 'editor', 'name' => 'Riley']]);
        session(['currentProject' => self::SESSION_PROJECT]);

        app()->instance(EnvironmentCore::class, $this->make(EnvironmentCore::class, [
            'defaultTimezone' => 'UTC',
            'language' => 'en-US',
        ]));
        app()->instance(LanguageCore::class, $this->language());
        app()->instance('request', IncomingRequest::create('/tickets/showKanban', 'POST'));

        CarbonImmutable::mixin(new CarbonMacros('UTC', 'en-US', 'Y-m-d', 'H:i'));

        $reflection = new \ReflectionClass(EventDispatcher::class);
        foreach (self::DISPATCHER_PROPS as $prop) {
            $this->dispatcherSnapshot[$prop] = $reflection->getProperty($prop)->getValue();
        }

        $this->adds = [];
        $this->checks = [];
        $_POST = [];
    }

    protected function tearDown(): void
    {
        $_POST = [];

        $reflection = new \ReflectionClass(EventDispatcher::class);
        foreach ($this->dispatcherSnapshot as $prop => $value) {
            $reflection->getProperty($prop)->setValue(null, $value);
        }

        parent::tearDown();
    }

    // Board (kanban) quick add

    public function test_board_quick_add_saves_to_the_project_on_the_page_with_its_column(): void
    {
        $response = $this->postKanban(['projectId' => (string) self::PAGE_PROJECT, 'status' => '4']);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertCount(1, $this->adds);
        $this->assertSame(self::PAGE_PROJECT, $this->adds[0]['projectId']);
        $this->assertSame(4, $this->adds[0]['status']);
        $this->assertContains(['tickets.create', self::PAGE_PROJECT], $this->checks);
        $this->assertSame(self::SESSION_PROJECT, session('currentProject'), 'Quick add must not switch the session project.');
    }

    public function test_board_quick_add_is_refused_without_create_rights_on_the_page_project(): void
    {
        try {
            $this->postKanban(['projectId' => (string) self::PAGE_PROJECT, 'status' => '4'], allowedProjects: [self::SESSION_PROJECT]);
            $this->fail('Expected the quick add to be refused.');
        } catch (AuthorizationException) {
        }

        $this->assertSame([], $this->adds, 'Nothing may be written, not even to the session project.');
        $this->assertSame(self::SESSION_PROJECT, session('currentProject'));
    }

    public function test_board_quick_add_maps_a_status_the_page_project_does_not_have_to_its_new_status(): void
    {
        // Status 7 only exists in the session's project. It is never stored on a to-do in the
        // page's project (it would sit in no column); the to-do goes to that project's New column.
        $this->postKanban(['projectId' => (string) self::PAGE_PROJECT, 'status' => '7']);

        $this->assertCount(1, $this->adds);
        $this->assertSame(self::PAGE_PROJECT, $this->adds[0]['projectId']);
        $this->assertSame(3, $this->adds[0]['status']);
    }

    public function test_board_quick_add_without_the_field_saves_to_the_session_project_as_before(): void
    {
        $this->postKanban(['status' => '7']);

        $this->assertCount(1, $this->adds);
        $this->assertSame(self::SESSION_PROJECT, $this->adds[0]['projectId']);
        $this->assertSame(7, $this->adds[0]['status']);
    }

    public function test_board_quick_add_with_an_unusable_project_value_falls_back_to_the_session_project(): void
    {
        foreach (['', '0', '-5', 'abc', '5abc', ['5']] as $value) {
            $this->adds = [];
            $this->postKanban(['projectId' => $value, 'status' => '7']);

            $this->assertCount(1, $this->adds, 'Value: '.var_export($value, true));
            $this->assertSame(self::SESSION_PROJECT, $this->adds[0]['projectId'], 'Value: '.var_export($value, true));
        }
    }

    // List quick add

    public function test_list_quick_add_saves_to_the_project_on_the_page(): void
    {
        $response = $this->postList(['projectId' => (string) self::PAGE_PROJECT]);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertCount(1, $this->adds);
        $this->assertSame(self::PAGE_PROJECT, $this->adds[0]['projectId']);
        $this->assertSame(3, $this->adds[0]['status'], "The page project's New status, not the session project's.");
        $this->assertContains(['tickets.create', self::PAGE_PROJECT], $this->checks);
        $this->assertSame(self::SESSION_PROJECT, session('currentProject'), 'Quick add must not switch the session project.');
    }

    public function test_list_quick_add_is_refused_without_create_rights_on_the_page_project(): void
    {
        try {
            $this->postList(['projectId' => (string) self::PAGE_PROJECT], allowedProjects: [self::SESSION_PROJECT]);
            $this->fail('Expected the quick add to be refused.');
        } catch (AuthorizationException) {
        }

        $this->assertSame([], $this->adds);
    }

    public function test_list_quick_add_without_the_field_saves_to_the_session_project_as_before(): void
    {
        $this->postList([]);

        $this->assertCount(1, $this->adds);
        $this->assertSame(self::SESSION_PROJECT, $this->adds[0]['projectId']);
        $this->assertSame(6, $this->adds[0]['status']);
    }

    // Helpers

    /**
     * @param  array<string, mixed>  $fields
     * @param  array<int, int>  $allowedProjects
     */
    private function postKanban(array $fields, array $allowedProjects = [self::PAGE_PROJECT, self::SESSION_PROJECT]): mixed
    {
        $_POST = array_merge(['quickadd' => '1', 'headline' => 'Order the new menu boards', 'milestone' => '', 'sprint' => ''], $fields);

        $controller = $this->controller(ShowKanban::class, [
            'ticketService' => $this->ticketService($allowedProjects),
            'kanbanViewSettings' => $this->make(KanbanViewSettings::class),
        ]);

        return $controller->post([]);
    }

    /**
     * @param  array<string, mixed>  $fields
     * @param  array<int, int>  $allowedProjects
     */
    private function postList(array $fields, array $allowedProjects = [self::PAGE_PROJECT, self::SESSION_PROJECT]): mixed
    {
        $_POST = array_merge(['quickadd' => '1', 'headline' => 'Order the new menu boards', 'milestone' => '', 'sprint' => ''], $fields);

        $controller = $this->controller(ShowList::class, [
            'ticketService' => $this->ticketService($allowedProjects),
        ]);

        return $controller->post([]);
    }

    /**
     * @param  array<string, object>  $services
     */
    private function controller(string $class, array $services): object
    {
        $controller = (new \ReflectionClass($class))->newInstanceWithoutConstructor();

        $properties = [
            'incomingRequest' => app('request'),
            'tpl' => $this->createMock(Template::class),
            'language' => $this->language(),
        ];
        foreach ($properties as $name => $value) {
            (new \ReflectionProperty($controller, $name))->setValue($controller, $value);
        }

        app()->call([$controller, 'init'], $services);

        return $controller;
    }

    /**
     * The real tickets service, with a stubbed repository and a permission engine that grants
     * creating to-dos only in $allowedProjects.
     *
     * @param  array<int, int>  $allowedProjects
     */
    private function ticketService(array $allowedProjects): TicketsService
    {
        $service = new TicketsService(
            language: $this->language(),
            ticketRepository: $this->make(TicketRepository::class, [
                'addTicket' => function ($values) {
                    $this->adds[] = $values;

                    return 901;
                },
                'getStateLabels' => fn ($projectId) => self::STATUSES[(int) $projectId] ?? [],
            ]),
            timesheetsRepo: $this->make(TimesheetRepository::class),
            settingsRepo: $this->make(SettingRepository::class),
            projectService: $this->make(ProjectService::class, [
                'isUserAssignedToProject' => fn () => true,
                'notifyProjectUsers' => fn () => null,
            ]),
            timesheetService: $this->make(TimesheetService::class),
            sprintService: $this->make(SprintService::class),
            ticketHistoryRepo: $this->make(TicketHistory::class),
            goalcanvasService: $this->make(Goalcanvas::class),
            dateTimeHelper: $this->make(DateTimeHelper::class, ['userNow' => fn () => CarbonImmutable::now('UTC')]),
            commentService: $this->make(CommentService::class),
            clientService: $this->make(ClientService::class),
            projectModules: $this->allModulesOn(),
        );

        $decide = function (string $key, ?int $projectId = null) use ($allowedProjects): bool {
            $this->checks[] = [$key, $projectId];

            return in_array($projectId, $allowedProjects, true);
        };
        $service->setPermissionService($this->make(PermissionService::class, [
            'currentUserCan' => $decide,
            'authorize' => function (string $key, ?int $projectId = null) use ($decide): void {
                if (! $decide($key, $projectId)) {
                    throw new AuthorizationException;
                }
            },
        ]));

        return $service;
    }

    private function language(): LanguageCore
    {
        return $this->make(LanguageCore::class, ['__' => fn ($key) => $key === 'notification.task_created' ? 'To-do %s created' : $key]);
    }
}

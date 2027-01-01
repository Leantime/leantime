<?php

namespace Unit\app\Domain\Tickets\Controllers;

use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\Language;
use Leantime\Core\UI\Template;
use Leantime\Domain\Comments\Services\Comments as CommentService;
use Leantime\Domain\Files\Services\Files as FileService;
use Leantime\Domain\Notifications\Models\Notification as NotificationModel;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Sprints\Services\Sprints as SprintService;
use Leantime\Domain\Tickets\Controllers\DelMilestone;
use Leantime\Domain\Tickets\Controllers\DelTicket;
use Leantime\Domain\Tickets\Controllers\EditMilestone;
use Leantime\Domain\Tickets\Controllers\MoveTicket;
use Leantime\Domain\Tickets\Controllers\ShowTicket;
use Leantime\Domain\Tickets\Hxcontrollers\Subtasks;
use Leantime\Domain\Tickets\Models\Tickets as TicketModel;
use Leantime\Domain\Tickets\Repositories\Tickets as TicketRepository;
use Leantime\Domain\Tickets\Services\Tickets as TicketService;
use Leantime\Domain\Timesheets\Services\Timesheets as TimesheetService;
use Leantime\Domain\Users\Services\Users as UserService;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * Opening a to-do or milestone in a window (the modal, loaded in the background) keeps the
 * current project of the page behind it; opening it as a page (a direct link) switches to the
 * item's project. Everything the window shows about its project (statuses, milestones, sprints,
 * possible parents, people) comes from the item's own project, never from the session.
 */
final class WindowsKeepCurrentProjectTest extends TestCase
{
    private const SESSION_PROJECT = 5;

    private const ITEM_PROJECT = 4;

    /** @var array<string, mixed> */
    private array $assigned = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }

        session([
            'currentProject' => self::SESSION_PROJECT,
            'userdata.id' => 2,
        ]);

        $this->assigned = [];
    }

    /**
     * A request as the modal sends it (jQuery adds X-Requested-With), as htmx sends it (the board
     * preloads a to-do on hover), or as a page load.
     */
    private function request(bool|string $window): IncomingRequest
    {
        $request = IncomingRequest::create('/tickets/showTicket/137', 'GET');
        if ($window === 'htmx') {
            $request->headers->set('HX-Request', 'true');
        } elseif ($window) {
            $request->headers->set('X-Requested-With', 'XMLHttpRequest');
        }
        app()->instance('request', $request);

        return $request;
    }

    private function template(): Template&MockObject
    {
        $tpl = $this->createMock(Template::class);
        $tpl->method('assign')->willReturnCallback(function (string $name, mixed $value): void {
            $this->assigned[$name] = $value;
        });
        $tpl->method('displayPartial')->willReturn(new Response('window'));

        return $tpl;
    }

    /**
     * @param  array<string, object>  $services
     */
    private function controller(string $class, bool|string $window, array $services): object
    {
        $controller = (new \ReflectionClass($class))->newInstanceWithoutConstructor();

        foreach (['incomingRequest' => $this->request($window), 'tpl' => $this->template(), 'language' => $this->createMock(Language::class)] as $name => $value) {
            $property = new \ReflectionProperty($controller, $name);
            $property->setValue($controller, $value);
        }

        app()->call([$controller, 'init'], $services);

        return $controller;
    }

    private function ticket(string $type = 'task'): TicketModel
    {
        $ticket = new TicketModel;
        $ticket->id = 137;
        $ticket->projectId = self::ITEM_PROJECT;
        $ticket->type = $type;
        $ticket->headline = 'Write the new About page copy';

        return $ticket;
    }

    private function ticketService(TicketModel $ticket): TicketService&MockObject
    {
        $tickets = $this->createMock(TicketService::class);
        $tickets->method('getTicket')->willReturn($ticket);
        $tickets->method('getMilestone')->willReturn($ticket);
        $tickets->method('getParentChoices')->willReturn(['choices' => [], 'more' => false]);

        return $tickets;
    }

    /**
     * @return array<string, object>
     */
    private function showTicketServices(TicketService $tickets, ProjectService $projects, ?SprintService $sprints = null): array
    {
        $comments = $this->createMock(CommentService::class);
        $comments->method('getComments')->willReturn([]);
        $files = $this->createMock(FileService::class);
        $files->method('getFilesByModule')->willReturn([]);

        return [
            'projectService' => $projects,
            'ticketService' => $tickets,
            'sprintService' => $sprints ?? $this->createMock(SprintService::class),
            'fileService' => $files,
            'commentService' => $comments,
            'timesheetService' => $this->createMock(TimesheetService::class),
            'userService' => $this->createMock(UserService::class),
        ];
    }

    public function test_a_todo_opened_in_a_window_keeps_the_current_project(): void
    {
        $tickets = $this->ticketService($this->ticket());
        $projects = $this->createMock(ProjectService::class);
        $projects->expects($this->never())->method('changeCurrentSessionProject');

        $response = $this->controller(ShowTicket::class, true, $this->showTicketServices($tickets, $projects))->get(['id' => 137]);

        $this->assertNotInstanceOf(RedirectResponse::class, $response);
        $this->assertSame(self::SESSION_PROJECT, session('currentProject'));
    }

    public function test_a_todo_window_reads_the_todos_own_project(): void
    {
        $ticket = $this->ticket();
        $tickets = $this->ticketService($ticket);
        $tickets->expects($this->once())->method('getStatusLabels')->with(self::ITEM_PROJECT)->willReturn([3 => ['name' => 'Draft']]);
        $tickets->expects($this->once())->method('getParentChoices')->with($ticket, self::ITEM_PROJECT)->willReturn(['choices' => [], 'more' => false]);
        $tickets->expects($this->once())->method('getAllMilestones')
            ->with($this->callback(function (array $search): bool {
                $this->assertSame(self::ITEM_PROJECT, $search['currentProject']);

                return true;
            }))
            ->willReturn([]);

        $sprints = $this->createMock(SprintService::class);
        $sprints->expects($this->once())->method('getAllSprints')->with(self::ITEM_PROJECT)->willReturn([]);

        $projects = $this->createMock(ProjectService::class);
        $projects->expects($this->once())->method('getUsersWithAccessToProject')->with(self::ITEM_PROJECT)->willReturn([]);

        $this->controller(ShowTicket::class, true, $this->showTicketServices($tickets, $projects, $sprints))->get(['id' => 137]);

        $this->assertSame([3 => ['name' => 'Draft']], $this->assigned['statusLabels']);
    }

    public function test_a_todo_opened_as_a_page_switches_to_its_project(): void
    {
        $tickets = $this->ticketService($this->ticket());
        $projects = $this->createMock(ProjectService::class);
        $projects->expects($this->once())->method('changeCurrentSessionProject')->with(self::ITEM_PROJECT)->willReturn(true);

        $response = $this->controller(ShowTicket::class, false, $this->showTicketServices($tickets, $projects))->get(['id' => 137]);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringEndsWith('/tickets/showTicket/137', $response->getTargetUrl());
    }

    /**
     * @return array<string, array{0: bool, 1: string, 2: string}>
     */
    public static function waysToOpenATodo(): array
    {
        return [
            'a window' => [true, 'get', 'displayPartial'],
            'a page' => [false, 'get', 'display'],
            'saving in a window' => [true, 'post', 'displayPartial'],
        ];
    }

    /**
     * @dataProvider waysToOpenATodo
     */
    public function test_a_todo_the_person_cannot_see_says_no_access(bool $window, string $method, string $display): void
    {
        // getTicket() returns false unless the person may see the to-do's project.
        $tickets = $this->createMock(TicketService::class);
        $tickets->method('getTicket')->willReturn(false);
        $tickets->expects($this->never())->method('getStatusLabels');
        $tickets->expects($this->never())->method('updateTicket');
        $projects = $this->createMock(ProjectService::class);
        $projects->expects($this->never())->method('changeCurrentSessionProject');

        $tpl = $this->createMock(Template::class);
        $tpl->expects($this->once())->method($display)->with('errors.error403')
            ->willReturnCallback(fn (string $template, mixed ...$options): Response => new Response($template, (int) max(array_filter($options, 'is_int'))));

        $controller = $this->controller(ShowTicket::class, $window, $this->showTicketServices($tickets, $projects));
        (new \ReflectionProperty($controller, 'tpl'))->setValue($controller, $tpl);
        $_GET['id'] = 137;

        try {
            $this->assertSame(403, $controller->{$method}(['id' => 137, 'saveTicket' => '1'])->getStatusCode());
        } finally {
            unset($_GET['id']);
        }
    }

    public function test_a_milestone_window_keeps_the_current_project_and_reads_its_own_project(): void
    {
        $tickets = $this->ticketService($this->ticket('milestone'));
        $tickets->expects($this->once())->method('getStatusLabels')->with(self::ITEM_PROJECT)->willReturn([]);
        $tickets->expects($this->once())->method('getAllMilestones')
            ->with($this->callback(function (array $search): bool {
                $this->assertSame(self::ITEM_PROJECT, $search['currentProject']);

                return true;
            }))
            ->willReturn([]);

        $projects = $this->createMock(ProjectService::class);
        $projects->expects($this->never())->method('changeCurrentSessionProject');
        $projects->expects($this->once())->method('getUsersWithAccessToProject')->with(self::ITEM_PROJECT)->willReturn([]);

        $comments = $this->createMock(CommentService::class);
        $comments->method('getComments')->willReturn([]);

        $response = $this->controller(EditMilestone::class, true, [
            'ticketService' => $tickets,
            'commentsService' => $comments,
            'projectService' => $projects,
        ])->get(['id' => 137]);

        $this->assertNotInstanceOf(RedirectResponse::class, $response);
        $this->assertSame(self::SESSION_PROJECT, session('currentProject'));
    }

    public function test_a_new_milestone_starts_in_the_current_project(): void
    {
        $tickets = $this->createMock(TicketService::class);
        $tickets->method('getNewMilestone')->willReturn(new TicketModel);
        $tickets->expects($this->once())->method('getStatusLabels')->with(self::SESSION_PROJECT)->willReturn([]);

        $projects = $this->createMock(ProjectService::class);
        $projects->expects($this->once())->method('getUsersWithAccessToProject')->with(self::SESSION_PROJECT)->willReturn([]);

        $this->controller(EditMilestone::class, true, [
            'ticketService' => $tickets,
            'commentsService' => $this->createMock(CommentService::class),
            'projectService' => $projects,
        ])->get([]);
    }

    public function test_a_milestone_opened_as_a_page_switches_to_its_project(): void
    {
        $tickets = $this->ticketService($this->ticket('milestone'));
        $projects = $this->createMock(ProjectService::class);
        $projects->expects($this->once())->method('changeCurrentSessionProject')->with(self::ITEM_PROJECT)->willReturn(true);

        $response = $this->controller(EditMilestone::class, false, [
            'ticketService' => $tickets,
            'commentsService' => $this->createMock(CommentService::class),
            'projectService' => $projects,
        ])->get(['id' => 137]);

        $this->assertInstanceOf(RedirectResponse::class, $response);
    }

    public function test_subtasks_in_a_window_use_the_parent_todos_statuses(): void
    {
        $tickets = $this->ticketService($this->ticket());
        $tickets->method('getAllSubtasks')->willReturn([]);
        $tickets->expects($this->once())->method('getStatusLabels')->with(self::ITEM_PROJECT)->willReturn([3 => ['name' => 'Draft']]);

        $controller = $this->controller(Subtasks::class, true, ['ticketService' => $tickets]);

        $_GET = ['id' => 137];
        try {
            $controller->get();
        } finally {
            $_GET = [];
        }

        $this->assertSame([3 => ['name' => 'Draft']], $this->assigned['statusLabels']);
    }

    public function test_a_todo_preloaded_by_htmx_keeps_the_current_project(): void
    {
        $tickets = $this->ticketService($this->ticket());
        $projects = $this->createMock(ProjectService::class);
        $projects->expects($this->never())->method('changeCurrentSessionProject');

        $response = $this->controller(ShowTicket::class, 'htmx', $this->showTicketServices($tickets, $projects))->get(['id' => 137]);

        $this->assertNotInstanceOf(RedirectResponse::class, $response);
    }

    /** The person may edit and delete in the item's project only, not in the current one. */
    private function allowOnlyInItemProject(): void
    {
        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('currentUserCan')->willReturnCallback(
            fn (string $permission, ?int $projectId = null): bool => $projectId === self::ITEM_PROJECT
        );
        app()->instance(PermissionService::class, $permissions);
    }

    /** The person may edit and delete in the current project only, not in the item's. */
    private function allowOnlyInSessionProject(): void
    {
        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('currentUserCan')->willReturnCallback(
            fn (string $permission, ?int $projectId = null): bool => $projectId === null || $projectId === self::SESSION_PROJECT
        );
        app()->instance(PermissionService::class, $permissions);
    }

    /**
     * @return array<string, array{0: class-string, 1: string}>
     */
    public static function itemActionWindows(): array
    {
        return [
            'move to-do' => [MoveTicket::class, 'tickets.moveTicket'],
            'delete to-do' => [DelTicket::class, 'tickets.delTicket'],
            'delete milestone' => [DelMilestone::class, 'tickets.delMilestone'],
        ];
    }

    /**
     * @dataProvider itemActionWindows
     */
    public function test_move_and_delete_windows_check_the_items_own_project(string $class, string $view): void
    {
        $this->allowOnlyInItemProject();

        $tickets = $this->ticketService($this->ticket());
        $services = ['ticketService' => $tickets] + ($class === MoveTicket::class ? ['projectService' => $this->createMock(ProjectService::class)] : []);

        $tpl = $this->createMock(Template::class);
        $tpl->expects($this->once())->method('displayPartial')->with($view)->willReturn(new Response('window'));

        $controller = $this->controller($class, true, $services);
        (new \ReflectionProperty($controller, 'tpl'))->setValue($controller, $tpl);

        $_GET = ['id' => 137];
        try {
            $controller->get(['id' => 137]);
        } finally {
            $_GET = [];
        }
    }

    /**
     * @dataProvider itemActionWindows
     */
    public function test_move_and_delete_windows_refuse_without_rights_in_the_items_project(string $class): void
    {
        $this->allowOnlyInSessionProject();

        $tickets = $this->ticketService($this->ticket());
        $services = ['ticketService' => $tickets] + ($class === MoveTicket::class ? ['projectService' => $this->createMock(ProjectService::class)] : []);

        $controller = $this->controller($class, true, $services);

        $this->expectException(AuthorizationException::class);

        $_GET = ['id' => 137];
        try {
            $controller->get(['id' => 137]);
        } finally {
            $_GET = [];
        }
    }

    public function test_saving_a_milestone_notifies_the_milestones_own_project(): void
    {
        $saved = $this->ticket('milestone');
        $repository = $this->createMock(TicketRepository::class);
        $repository->method('getTicket')->willReturn($saved);

        $notified = null;
        $projects = $this->createMock(ProjectService::class);
        $projects->method('notifyProjectUsers')->willReturnCallback(function (NotificationModel $notification) use (&$notified): void {
            $notified = $notification;
        });

        $service = $this->getMockBuilder(TicketService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['quickUpdateMilestone'])
            ->getMock();
        $service->method('quickUpdateMilestone')->willReturn(true);

        foreach (['ticketRepository' => $repository, 'projectService' => $projects, 'language' => $this->createMock(Language::class)] as $name => $value) {
            (new \ReflectionProperty(TicketService::class, $name))->setValue($service, $value);
        }

        $this->assertTrue($service->updateMilestoneFromDialog(['id' => 137, 'headline' => 'Launch new homepage']));
        $this->assertNotNull($notified);
        $this->assertSame(self::ITEM_PROJECT, $notified->projectId);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: int}>
     */
    public static function newMilestones(): array
    {
        return [
            'another project picked in the window' => [['headline' => 'Launch', 'projectId' => (string) self::ITEM_PROJECT], self::ITEM_PROJECT],
            'no project sent' => [['headline' => 'Launch'], self::SESSION_PROJECT],
        ];
    }

    /**
     * @dataProvider newMilestones
     *
     * @param  array<string, mixed>  $form
     */
    public function test_a_new_milestone_notifies_the_project_it_was_added_to(array $form, int $expectedProject): void
    {
        session(['currentProject' => self::SESSION_PROJECT]);
        $notified = null;
        $projects = $this->createMock(ProjectService::class);
        $projects->method('notifyProjectUsers')->willReturnCallback(function (NotificationModel $notification) use (&$notified): void {
            $notified = $notification;
        });

        $service = $this->getMockBuilder(TicketService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['quickAddMilestone'])
            ->getMock();
        $service->method('quickAddMilestone')->willReturn(138);

        foreach (['projectService' => $projects, 'language' => $this->createMock(Language::class)] as $name => $value) {
            (new \ReflectionProperty(TicketService::class, $name))->setValue($service, $value);
        }

        $this->assertSame(138, $service->createMilestoneFromDialog($form));
        $this->assertSame($expectedProject, $notified?->projectId);
    }

    public function test_a_new_milestone_is_checked_and_saved_in_the_same_project(): void
    {
        $checked = null;
        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('authorize')->willReturnCallback(function (string $permission, ?int $projectId = null) use (&$checked): void {
            $checked = $projectId;
        });

        $savedIn = null;
        $repository = $this->createMock(TicketRepository::class);
        $repository->method('addTicket')->willReturnCallback(function (array $values) use (&$savedIn): int {
            $savedIn = $values['projectId'];

            return 138;
        });

        $service = $this->getMockBuilder(TicketService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['prepareTicketDates', 'getTicket'])
            ->getMock();
        $service->method('prepareTicketDates')->willReturnArgument(0);
        $service->setPermissionService($permissions);
        (new \ReflectionProperty(TicketService::class, 'ticketRepository'))->setValue($service, $repository);
        // Where Projects::canHoldTodos() exists (#4273), quickAddMilestone() asks it first; the
        // stub says yes, so this test passes with or without that check.
        $projects = $this->createMock(ProjectService::class);
        if (method_exists(ProjectService::class, 'canHoldTodos')) {
            $projects->method('canHoldTodos')->willReturn(true);
        }
        (new \ReflectionProperty(TicketService::class, 'projectService'))->setValue($service, $projects);

        $service->quickAddMilestone(['headline' => 'Launch', 'projectId' => '4.5', 'editorId' => '']);

        $this->assertSame(4, $checked);
        $this->assertSame($checked, $savedIn);
    }

    public function test_a_milestone_that_cannot_be_read_back_notifies_nobody(): void
    {
        $repository = $this->createMock(TicketRepository::class);
        $repository->method('getTicket')->willReturn(false);

        $projects = $this->createMock(ProjectService::class);
        $projects->expects($this->never())->method('notifyProjectUsers');

        $service = $this->getMockBuilder(TicketService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['quickUpdateMilestone'])
            ->getMock();
        $service->method('quickUpdateMilestone')->willReturn(true);

        foreach (['ticketRepository' => $repository, 'projectService' => $projects, 'language' => $this->createMock(Language::class)] as $name => $value) {
            (new \ReflectionProperty(TicketService::class, $name))->setValue($service, $value);
        }

        $this->assertTrue($service->updateMilestoneFromDialog(['id' => 137, 'headline' => 'Launch new homepage']));
    }
}

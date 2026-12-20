<?php

namespace Unit\app\Domain\Tickets\Controllers;

use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\Language;
use Leantime\Core\UI\Template;
use Leantime\Domain\Comments\Services\Comments as CommentService;
use Leantime\Domain\Files\Services\Files as FileService;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Sprints\Services\Sprints as SprintService;
use Leantime\Domain\Tickets\Controllers\EditMilestone;
use Leantime\Domain\Tickets\Controllers\ShowTicket;
use Leantime\Domain\Tickets\Hxcontrollers\Subtasks;
use Leantime\Domain\Tickets\Models\Tickets as TicketModel;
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
class WindowsKeepCurrentProjectTest extends TestCase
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

    /** A request as the modal sends it (jQuery adds the header) or as a page load. */
    private function request(bool $window): IncomingRequest
    {
        $request = IncomingRequest::create('/tickets/showTicket/137', 'GET');
        if ($window) {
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
    private function controller(string $class, bool $window, array $services): object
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
        $tickets->expects($this->once())->method('getAllPossibleParents')->with($ticket, (string) self::ITEM_PROJECT)->willReturn([]);
        $tickets->expects($this->once())->method('getAllMilestones')
            ->with($this->callback(fn (array $search): bool => $search['currentProject'] === self::ITEM_PROJECT))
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

    public function test_a_todo_the_person_cannot_see_is_not_shown_in_a_window(): void
    {
        // getTicket() returns false unless the person may see the to-do's project.
        $tickets = $this->createMock(TicketService::class);
        $tickets->method('getTicket')->willReturn(false);
        $tickets->expects($this->never())->method('getStatusLabels');

        $tpl = $this->createMock(Template::class);
        $tpl->expects($this->once())->method('display')->with('errors.error500')->willReturn(new Response('', 500));

        $controller = $this->controller(ShowTicket::class, true, $this->showTicketServices($tickets, $this->createMock(ProjectService::class)));
        (new \ReflectionProperty($controller, 'tpl'))->setValue($controller, $tpl);

        $this->assertSame(500, $controller->get(['id' => 137])->getStatusCode());
    }

    public function test_a_milestone_window_keeps_the_current_project_and_reads_its_own_project(): void
    {
        $tickets = $this->ticketService($this->ticket('milestone'));
        $tickets->expects($this->once())->method('getStatusLabels')->with(self::ITEM_PROJECT)->willReturn([]);
        $tickets->expects($this->once())->method('getAllMilestones')
            ->with($this->callback(fn (array $search): bool => $search['currentProject'] === self::ITEM_PROJECT))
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
}

<?php

namespace Leantime\Domain\Tickets\Controllers;

use Illuminate\Contracts\Container\BindingResolutionException;
use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\Controller;
use Leantime\Core\Controller\Frontcontroller as FrontcontrollerCore;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Tickets\Permissions\TicketsPermissions;
use Leantime\Domain\Tickets\Services\Tickets as TicketService;
use Symfony\Component\HttpFoundation\Response;

class MoveTicket extends Controller
{
    private TicketService $ticketService;

    private ProjectService $projectService;

    public function init(
        TicketService $ticketService,
        ProjectService $projectService
    ): void {
        $this->ticketService = $ticketService;
        $this->projectService = $projectService;
    }

    /**
     * @throws BindingResolutionException
     */
    #[RequiresPermission(TicketsPermissions::EDIT, entityScoped: true)]
    public function get($params): Response
    {
        $ticketId = $params['id'] ?? '';

        $ticket = $this->ticketService->getTicket($ticketId);

        if (! $ticket) {
            return $this->tpl->displayPartial('errors.error404', responseCode: 404);
        }

        // The to-do's own project decides, not the current one: this window can open on top of
        // another project's page.
        $this->authorizeFor($ticket->projectId);

        $projects = $this->projectService->todoProjects($this->projectService->getProjectsAssignedToUser(session('userdata.id')));

        $this->tpl->assign('ticket', $ticket);
        $this->tpl->assign('projects', $projects);

        return $this->tpl->displayPartial('tickets.moveTicket');
    }

    /**
     * @throws BindingResolutionException
     */
    #[RequiresPermission(TicketsPermissions::EDIT, entityScoped: true)]
    public function post($params): Response
    {
        $ticket = $this->ticketService->getTicket((int) ($_GET['id'] ?? 0));

        if (! $ticket) {
            return $this->tpl->displayPartial('errors.error404', responseCode: 404);
        }

        // moveTicket() also checks both projects before it writes.
        $this->authorizeFor($ticket->projectId);

        if (! empty($ticketId = (int) $_GET['id']) && ! empty($projectId = (int) $params['projectId'])) {
            if ($this->ticketService->moveTicket($ticketId, $projectId)) {
                $this->tpl->setNotification($this->language->__('text.ticket_moved'), 'success');
            } else {
                $this->tpl->setNotification($this->language->__('text.move_problem'), 'error');
            }
        }

        return FrontcontrollerCore::redirect(BASE_URL.'/tickets/moveTicket/'.$ticketId.'?closeModal=true');
    }

    /** Editing in the to-do's own project. */
    private function authorizeFor(mixed $projectId): void
    {
        if (! can(TicketsPermissions::EDIT, (int) $projectId)) {
            throw new AuthorizationException;
        }
    }
}

<?php

namespace Leantime\Domain\Tickets\Controllers;

use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\Controller;
use Leantime\Core\Controller\Frontcontroller;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Domain\Tickets\Permissions\TicketsPermissions;
use Leantime\Domain\Tickets\Services\Tickets as TicketService;
use Symfony\Component\HttpFoundation\Response;

class DelTicket extends Controller
{
    private TicketService $ticketService;

    public function init(TicketService $ticketService): void
    {
        $this->ticketService = $ticketService;
    }

    /**
     * @throws \Exception
     */
    #[RequiresPermission(TicketsPermissions::DELETE, entityScoped: true)]
    public function get(): Response
    {
        if (! isset($_GET['id'])) {
            return $this->tpl->display('errors.error404', responseCode: 404);
        }

        $id = (int) $_GET['id'];

        $ticket = $this->ticketService->getTicket($id);
        if (! $ticket) {
            return $this->tpl->displayPartial('errors.error404', responseCode: 404);
        }
        $this->authorizeFor($ticket->projectId);

        try {
            $this->ticketService->canDelete($id);
        } catch (\Exception $e) {
            $this->tpl->assign('error', $e->getMessage());

            return $this->tpl->displayPartial('tickets.delTicket');
        }

        $this->tpl->assign('error', '');
        $this->tpl->assign('ticket', $this->ticketService->getTicket($id));
        $this->tpl->assign('subtaskCount', $this->ticketService->countSubtasks($id));

        return $this->tpl->displayPartial('tickets.delTicket');
    }

    /**
     * @throws \Exception
     */
    #[RequiresPermission(TicketsPermissions::DELETE, entityScoped: true)]
    public function post($params): Response
    {
        if (! isset($params['del'])) {
            return $this->tpl->display('errors.error403', responseCode: 403);
        }

        if (! isset($_GET['id'])) {
            return $this->tpl->display('errors.error404', responseCode: 404);
        }

        $id = (int) $_GET['id'];

        $ticket = $this->ticketService->getTicket($id);
        if (! $ticket) {
            return $this->tpl->displayPartial('errors.error404', responseCode: 404);
        }
        $this->authorizeFor($ticket->projectId);

        $result = $this->ticketService->delete($id, ! empty($params['deleteSubtasks']));

        if ($result === true) {
            $this->tpl->setNotification($this->language->__('notification.todo_deleted'), 'success');
            $redirect = session('lastPage') ?? BASE_URL.'/';

            return Frontcontroller::redirect($redirect);
        }

        $this->tpl->setNotification($this->language->__($result['msg']), 'error');
        $this->tpl->assign('ticket', $this->ticketService->getTicket($id));
        $this->tpl->assign('subtaskCount', $this->ticketService->countSubtasks($id));

        return $this->tpl->displayPartial('tickets.delTicket');
    }

    /** Deleting in the item's own project, not the current one: this window can open on top of another project's page. */
    private function authorizeFor(mixed $projectId): void
    {
        if (! can(TicketsPermissions::DELETE, (int) $projectId)) {
            throw new AuthorizationException;
        }
    }
}

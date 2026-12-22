<?php

namespace Leantime\Domain\Tickets\Controllers;

use Illuminate\Contracts\Container\BindingResolutionException;
use Leantime\Core\Controller\Controller;
use Leantime\Core\Controller\Frontcontroller;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Domain\Tickets\Services\Tickets as TicketService;
use Symfony\Component\HttpFoundation\Response;

class ShowList extends Controller
{
    private TicketService $ticketService;

    public function init(
        TicketService $ticketService
    ): void {
        $this->ticketService = $ticketService;

        session(['lastPage' => CURRENT_URL]);
        session(['lastTicketView' => 'list']);
        session(['lastFilterdTicketListView' => CURRENT_URL]);
    }

    /**
     * @throws \Exception
     */
    public function get($params): Response
    {
        $template_assignments = $this->ticketService->getTicketTemplateAssignments($params);
        array_map([$this->tpl, 'assign'], array_keys($template_assignments), array_values($template_assignments));

        return $this->tpl->display('tickets.showList');
    }

    /**
     * @throws BindingResolutionException
     */
    public function post(array $params): Response
    {
        // QuickAdd
        if (isset($_POST['quickadd'])) {
            $formParams = [
                'headline' => $_POST['headline'] ?? '',
                'milestone' => $_POST['milestone'] ?? '',
                'sprint' => $_POST['sprint'] ?? '',
                'projectId' => $this->ticketService->quickAddProjectId($_POST['projectId'] ?? null),
                'editorId' => session('userdata.id'),
            ];

            try {
                $result = $this->ticketService->quickAddTicket($formParams);
            } catch (ValidationException $e) {
                // E.g. the open project is a strategy or program (#4015).
                $result = ['status' => 'error', 'message' => $e->getClientMessage()];
            }

            if (is_array($result)) {
                $this->tpl->setNotification($result['message'], $result['status']);
            }

            // Back to this list for the project the form was for, even if another tab switched projects.
            return Frontcontroller::redirect($this->ticketService->quickAddReturnUrl(CURRENT_URL, $formParams['projectId'], $formParams['sprint']));
        }

        return Frontcontroller::redirect(CURRENT_URL);
    }
}

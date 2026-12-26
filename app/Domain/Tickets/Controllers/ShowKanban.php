<?php

namespace Leantime\Domain\Tickets\Controllers;

use Illuminate\Contracts\Container\BindingResolutionException;
use Leantime\Core\Controller\Controller;
use Leantime\Core\Controller\Frontcontroller;
use Leantime\Domain\Tickets\Services\KanbanViewSettings;
use Leantime\Domain\Tickets\Services\Tickets as TicketService;
use Symfony\Component\HttpFoundation\Response;

class ShowKanban extends Controller
{
    private TicketService $ticketService;

    private KanbanViewSettings $kanbanViewSettings;

    public function init(
        TicketService $ticketService,
        KanbanViewSettings $kanbanViewSettings
    ): void {
        $this->ticketService = $ticketService;
        $this->kanbanViewSettings = $kanbanViewSettings;

        session(['lastPage' => CURRENT_URL]);
        session(['lastTicketView' => 'kanban']);
        session(['lastFilterdTicketKanbanView' => CURRENT_URL]);
    }

    /**
     * @throws \Exception
     */
    public function get(array $params): Response
    {
        // Status groupBy is redundant on Kanban (status already shown as columns)
        // Auto-reset to "all" (no grouping) for cleaner default view
        if (isset($params['groupBy']) && $params['groupBy'] === 'status') {
            $params['groupBy'] = 'all';
        }

        // The user's card fields (#1859) and card sort (#1536) for this board.
        $kanbanViewProjectId = (int) session('currentProject');
        $kanbanView = $this->kanbanViewSettings->getForCurrentUser($kanbanViewProjectId);

        $template_assignments = $this->ticketService->getTicketTemplateAssignments($params, $kanbanView['sort']);
        $allKanbanColumns = $this->ticketService->getKanbanColumns();

        // NEW: Calculate status breakdown for swimlane visualizations
        $statusBreakdown = $this->ticketService->getStatusBreakdownBySwimlane(
            $template_assignments['allTickets'],
            $allKanbanColumns
        );

        array_map([$this->tpl, 'assign'], array_keys($template_assignments), array_values($template_assignments));
        $this->tpl->assign('allKanbanColumns', $allKanbanColumns);
        $this->tpl->assign('statusBreakdown', $statusBreakdown);
        $this->tpl->assign('kanbanView', $kanbanView);
        $this->tpl->assign('kanbanViewProjectId', $kanbanViewProjectId);
        // Columns start with their first cards and get the rest here as the person scrolls. A refresh
        // after a dialog says how many cards each column had, so nobody loses their place.
        $this->tpl->assign('moreCardsUrl', BASE_URL.'/hx/tickets/kanbanCards/more'.$template_assignments['searchParams']);
        $cardsShownBefore = json_decode((string) $this->incomingRequest->headers->get('X-Kanban-Cards'), true);
        $this->tpl->assign('cardsShownBefore', is_array($cardsShownBefore) ? $cardsShownBefore : []);

        return $this->tpl->display('tickets.showKanban');
    }

    /**
     * @throws BindingResolutionException
     */
    public function post(array $params): Response
    {
        // QuickAdd
        if (isset($_POST['quickadd']) && $_POST['quickadd'] == 1) {
            $formParams = [
                'headline' => $_POST['headline'] ?? '',
                'status' => $_POST['status'] ?? '',
                'milestone' => TicketService::milestoneFromQuickAddFilter($_POST['milestone'] ?? ''),
                'sprint' => $_POST['sprint'] ?? '',
                'projectId' => $this->ticketService->quickAddProjectId($_POST['projectId'] ?? null),
                'editorId' => session('userdata.id'),
            ];

            $swimlaneValue = $_POST['swimlane'] ?? null;
            $groupBy = $_POST['groupBy'] ?? null;
            $stayOpen = isset($_POST['stay_open']) && $_POST['stay_open'] === '1';

            $result = $this->ticketService->quickAddTicketFromKanban($formParams, $swimlaneValue, $groupBy, $stayOpen);

            if ($result['success'] === false) {
                // Notifications render as HTML; the message can contain user and project names.
                $this->tpl->setNotification(htmlspecialchars($result['message'], ENT_QUOTES, 'UTF-8'), 'error');
            } else {
                $this->tpl->setNotification(sprintf($this->language->__('notification.task_created'), htmlspecialchars($result['headline'])), 'success');
            }

            // Back to this board for the project the form was for, even if another tab switched projects.
            $returnUrl = $this->ticketService->quickAddReturnUrl(CURRENT_URL, $formParams['projectId'], $formParams['sprint']);

            return Frontcontroller::redirect($returnUrl.'#status-'.$result['status']);
        }

        return Frontcontroller::redirect(CURRENT_URL);
    }
}

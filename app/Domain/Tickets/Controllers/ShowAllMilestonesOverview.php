<?php

namespace Leantime\Domain\Tickets\Controllers;

use Leantime\Core\Controller\Controller;
use Leantime\Domain\Clients\Services\Clients as ClientService;
use Leantime\Domain\Tickets\Services\Tickets as TicketService;
use Leantime\Domain\Users\Services\Users as UserService;
use Symfony\Component\HttpFoundation\Response;

class ShowAllMilestonesOverview extends Controller
{
    private TicketService $ticketService;

    private UserService $userService;

    private ClientService $clientService;

    public function init(
        TicketService $ticketService,
        UserService $userService,
        ClientService $clientService
    ): void {
        $this->ticketService = $ticketService;
        $this->userService = $userService;
        $this->clientService = $clientService;

        session(['lastPage' => CURRENT_URL]);
    }

    /**
     * @throws \Exception
     */
    public function get($params): Response
    {
        $clientId = 0;
        $currentClientName = '';
        if (isset($_GET['client']) && $_GET['client'] != '') {
            $clientId = (int) $_GET['client'];
            $currentClientName = $this->ticketService->getClientNameById($clientId);
        }

        $searchCriteria = $this->ticketService->getMilestonesOverviewSearchCriteria($params);

        $milestones = $this->ticketService->getAllMilestonesOverview(false, 'duedate', false, $clientId, $searchCriteria);
        $this->tpl->assign('allTickets', $milestones);
        $this->tpl->assign('milestoneHours', $this->ticketService->getLoggedHoursOfMilestones($milestones ?: []));
        $this->tpl->assign('allTicketStates', $this->ticketService->getStatusLabels());
        $this->tpl->assign('efforts', $this->ticketService->getEffortLabels());
        $this->tpl->assign('priorities', $this->ticketService->getPriorityLabels());

        $this->tpl->assign('ticketTypeIcons', $this->ticketService->getTypeIcons());

        $this->tpl->assign('searchCriteria', $searchCriteria);
        // Only count what the person picked, not this view's defaults (e.g. status=not_done).
        $this->tpl->assign('numOfFilters', $this->ticketService->countSetFilters(
            $searchCriteria,
            $this->ticketService->getMilestonesOverviewSearchCriteria([])
        ));

        $allClients = $this->clientService->getUserClients(session('userdata.id'));

        $this->tpl->assign('clients', $allClients);
        $this->tpl->assign('currentClientName', $currentClientName);
        $this->tpl->assign('currentClient', $clientId);

        $this->tpl->assign('users', $this->userService->getAll());
        $this->tpl->assign('milestones', $this->ticketService->getAllMilestones([
            'sprint' => '',
            'type' => 'milestone',
            'currentProject' => session('currentProject'),
        ]));
        $this->tpl->assign('types', $this->ticketService->getTicketTypes());

        // The shared ticket filter + "New" button expect these option lists.
        $this->tpl->assign('groupByOptions', $this->ticketService->getGroupByFieldOptions());
        $this->tpl->assign('sortOptions', $this->ticketService->getSortByFieldOptions());
        $this->tpl->assign('newField', $this->ticketService->getNewFieldOptions());

        return $this->tpl->display('tickets.showAllMilestonesOverview');
    }
}

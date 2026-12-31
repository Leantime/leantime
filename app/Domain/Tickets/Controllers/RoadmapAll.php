<?php

namespace Leantime\Domain\Tickets\Controllers;

use Leantime\Core\Controller\Controller;
use Leantime\Domain\Clients\Services\Clients as ClientService;
use Leantime\Domain\Tickets\Services\Tickets as TicketService;

class RoadmapAll extends Controller
{
    private TicketService $ticketService;

    private ClientService $clientService;

    /**
     * init - initialize private variables
     */
    public function init(
        ClientService $clientService,
        TicketService $ticketService
    ): void {
        $this->clientService = $clientService;
        $this->ticketService = $ticketService;
    }

    /**
     * get - handle get requests
     */
    public function get($params)
    {
        $allClients = $this->clientService->getUserClients(session('userdata.id'));

        // Only a client of the person's own projects can be picked. Any other number shows all clients.
        $clientId = (int) ($_GET['client'] ?? 0);
        if (! isset($allClients[$clientId])) {
            $clientId = 0;
        }

        $allProjectMilestones = $this->ticketService->getAllMilestonesOverview(false, 'date', false, $clientId);

        $this->tpl->assign('currentClientName', $allClients[$clientId]['name'] ?? '');
        $this->tpl->assign('currentClient', $clientId);

        $this->tpl->assign('milestones', $allProjectMilestones);
        $this->tpl->assign('clients', $allClients);

        return $this->tpl->display('tickets.roadmapAll');
    }

    /**
     * post - handle post requests
     */
    public function post($params)
    {
        $allProjectMilestones = $this->ticketService->getAllMilestonesOverview();

        $this->tpl->assign('milestones', $allProjectMilestones);

        return $this->tpl->display('tickets.roadmapAll');
    }
}

<?php

declare(strict_types=1);

namespace Leantime\Domain\Tickets\Hxcontrollers;

use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\HtmxController;
use Leantime\Domain\Tickets\Models\Tickets as TicketModel;
use Leantime\Domain\Tickets\Permissions\TicketsPermissions;
use Leantime\Domain\Tickets\Services\Tickets;

/**
 * Searches the "Related to" list of a to-do, for projects with more to-dos than the list starts with.
 */
class ParentChoices extends HtmxController
{
    protected static string $view = 'tickets::partials.parentChoices';

    private Tickets $ticketService;

    public function init(Tickets $ticketService): void
    {
        $this->ticketService = $ticketService;
    }

    /**
     * The <option>s matching "term". The service checks the project.
     */
    #[RequiresPermission(TicketsPermissions::VIEW, entityScoped: true)]
    public function get(): void
    {
        $query = $this->incomingRequest->query;

        $ticket = new TicketModel;
        $ticket->id = $query->getInt('ticketId');

        $found = $this->ticketService->getParentChoices($ticket, $query->getInt('projectId'), $query->getString('term'));

        $this->tpl->assign('choices', $found['choices']);
        $this->tpl->assign('more', $found['more']);
    }
}

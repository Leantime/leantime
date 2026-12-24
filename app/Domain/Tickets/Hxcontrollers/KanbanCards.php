<?php

declare(strict_types=1);

namespace Leantime\Domain\Tickets\Hxcontrollers;

use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\HtmxController;
use Leantime\Domain\Tickets\Permissions\TicketsPermissions;
use Leantime\Domain\Tickets\Services\KanbanViewSettings;
use Leantime\Domain\Tickets\Services\Tickets;
use Leantime\Domain\Tickets\Support\KanbanCells;

/**
 * The next cards of a to-do board column (the board itself renders the first ones).
 */
class KanbanCards extends HtmxController
{
    protected static string $view = 'tickets::partials.kanbanCards';

    private Tickets $ticketService;

    private KanbanViewSettings $kanbanViewSettings;

    public function init(Tickets $ticketService, KanbanViewSettings $kanbanViewSettings): void
    {
        $this->ticketService = $ticketService;
        $this->kanbanViewSettings = $kanbanViewSettings;
    }

    /**
     * Renders the next cards of one column, and the button for the ones after them.
     *
     * The URL carries the board's filters and grouping. The form says which board (another tab may
     * have switched the session's project), which column, and which cards the page already has:
     * leaving those out, instead of counting from a position, never skips or repeats a to-do that
     * was moved since the page loaded.
     */
    #[RequiresPermission(TicketsPermissions::VIEW, entityScoped: true)]
    public function more(): void
    {
        $projectId = (int) $this->incomingRequest->request->get('projectId');
        $columnKey = (string) $this->incomingRequest->request->get('column');
        $laneKey = (string) $this->incomingRequest->request->get('lane');
        $onPage = array_flip(explode(',', (string) $this->incomingRequest->request->get('onPage')));

        // The router adds act.
        $boardQuery = array_diff_key($this->incomingRequest->query->all(), ['act' => true]);
        $kanbanView = $this->kanbanViewSettings->getForCurrentUser($projectId);
        $board = $this->ticketService->getKanbanCardAssignments(
            ['sprint' => (string) $this->incomingRequest->request->get('sprint')] + $boardQuery,
            $projectId,
            $kanbanView['sort']
        );

        $lane = array_filter($board['allTickets'], fn (array $group): bool => (string) ($group['value'] ?? $group['id']) === $laneKey);
        $cells = KanbanCells::fromLanes($lane, [$columnKey]);
        $notOnPage = array_values(array_filter(
            $cells === [] ? [] : reset($cells)[$columnKey],
            fn (array $ticket): bool => ! isset($onPage[$ticket['id']])
        ));

        array_map([$this->tpl, 'assign'], array_keys($board), array_values($board));
        $this->tpl->assign('cards', array_slice($notOnPage, 0, KanbanCells::NEXT_CARDS));
        $this->tpl->assign('moreCards', max(0, count($notOnPage) - KanbanCells::NEXT_CARDS));
        $this->tpl->assign('laneKey', $laneKey);
        $this->tpl->assign('columnKey', $columnKey);
        $this->tpl->assign('kanbanView', $kanbanView);
        $this->tpl->assign('kanbanViewProjectId', $projectId);
        $this->tpl->assign('moreCardsUrl', BASE_URL.'/hx/tickets/kanbanCards/more?'.http_build_query($boardQuery));
    }
}

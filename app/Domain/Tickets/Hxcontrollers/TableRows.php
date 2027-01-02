<?php

declare(strict_types=1);

namespace Leantime\Domain\Tickets\Hxcontrollers;

use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\HtmxController;
use Leantime\Core\Support\Format;
use Leantime\Domain\Tickets\Permissions\TicketsPermissions;
use Leantime\Domain\Tickets\Services\Tickets;
use Symfony\Component\HttpFoundation\Response;

/**
 * Complete rows of the to-do table for the ones that were plain when the page loaded
 * (partials/tableRows.blade.php), and the descriptions for its export.
 */
class TableRows extends HtmxController
{
    protected static string $view = 'tickets::partials.tableRowsLater';

    /** How many rows are complete when the table loads: one page of it. */
    public const FIRST_ROWS = 100;

    /** The most to-dos one request returns. */
    private const MAX_ROWS = 200;

    private Tickets $ticketService;

    public function init(Tickets $ticketService): void
    {
        $this->ticketService = $ticketService;
    }

    /**
     * The complete rows of the posted to-dos (ids=1,2,3), as far as the person may see them.
     */
    #[RequiresPermission(TicketsPermissions::VIEW, entityScoped: true)]
    public function rows(): void
    {
        $rows = $this->ticketService->getTableRowAssignments($this->postedIds());

        array_map([$this->tpl, 'assign'], array_keys($rows), array_values($rows));
    }

    /**
     * Their descriptions as the export shows them: {"1": "…"}.
     */
    #[RequiresPermission(TicketsPermissions::VIEW, entityScoped: true)]
    public function descriptions(): Response
    {
        $descriptions = [];
        foreach ($this->ticketService->getTableRowAssignments($this->postedIds())['rows'] as $ticket) {
            $descriptions[$ticket['id']] = Format::spreadsheetSafe(Format::plainText($ticket['description'] ?? ''));
        }

        return $this->tpl->displayJson((object) $descriptions);
    }

    /**
     * @return array<int, int>
     */
    private function postedIds(): array
    {
        $ids = array_filter(array_map(intval(...), explode(',', (string) $this->incomingRequest->request->get('ids'))));

        return array_slice(array_values(array_unique($ids)), 0, self::MAX_ROWS);
    }
}

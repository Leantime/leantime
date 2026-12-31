<?php

namespace Leantime\Domain\Search\Providers;

use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Domain\Search\Contracts\SearchProvider;
use Leantime\Domain\Search\Models\SearchQuery;
use Leantime\Domain\Search\Models\SearchResult;
use Leantime\Domain\Search\Models\SearchTarget;
use Leantime\Domain\Search\Repositories\Search as SearchRepository;
use Leantime\Domain\Search\Support\Highlighter;
use Leantime\Domain\Tickets\Permissions\TicketsPermissions;
use Leantime\Domain\Tickets\Repositories\Tickets as TicketRepository;

/**
 * Tasks, subtasks and milestones from zp_tickets.
 */
class TicketsProvider implements SearchProvider
{
    public function __construct(
        private readonly SearchRepository $searchRepository,
        private readonly PermissionService $permissions,
        private readonly TicketRepository $ticketRepository,
    ) {}

    public function key(): string
    {
        return 'tickets';
    }

    public function label(): string
    {
        return __('search.type.tickets');
    }

    public function icon(): string
    {
        return 'fa-solid fa-list-check';
    }

    /**
     * The domain's view capability, checked against the user's global role: search spans every
     * accessible project, so a per-project custom role cannot be applied per hit.
     */
    public function available(): bool
    {
        return $this->permissions->currentUserCan(TicketsPermissions::VIEW, null, true);
    }

    /**
     * @return SearchResult[]
     */
    public function search(SearchQuery $query): array
    {
        $results = [];
        $statusLabels = [];

        foreach ($this->searchRepository->searchTickets($query) as $row) {
            $type = (string) ($row['type'] ?? '');
            $projectId = (int) $row['projectId'];
            // Each project names its own statuses and says which of them mean done.
            $statusLabels[$projectId] ??= $this->ticketRepository->getStateLabels($projectId);
            $done = ($statusLabels[$projectId][(int) $row['status']]['statusType'] ?? '') === 'DONE';

            $results[] = new SearchResult(
                type: $this->key(),
                id: (int) $row['id'],
                title: (string) $row['headline'],
                snippet: Highlighter::snippet($row['description'] ?? null, $query->tokens),
                icon: $this->iconForType($type, $done),
                badge: $this->badgeForType($type),
                projectId: $projectId,
                projectName: (string) ($row['projectName'] ?? ''),
                modified: $row['modified'] ?? null,
                modalPath: $this->modalPathForType($type, (int) $row['id']),
                done: $done,
            );
        }

        return $results;
    }

    public function resolveTarget(int $id): ?SearchTarget
    {
        $ticket = $this->searchRepository->getTicketTarget($id);

        if ($ticket === null) {
            return null;
        }

        $landingPage = $ticket['type'] === 'milestone' ? '/tickets/roadmap' : '/dashboard/home';

        return new SearchTarget(
            url: $landingPage.'#'.$this->modalPathForType($ticket['type'], $id),
            projectId: $ticket['projectId'],
        );
    }

    private function modalPathForType(string $type, int $id): string
    {
        return $type === 'milestone' ? '/tickets/editMilestone/'.$id : '/tickets/showTicket/'.$id;
    }

    private function iconForType(string $type, bool $done): string
    {
        return match ($type) {
            'milestone' => 'fa-solid fa-flag',
            'subtask' => 'fa-solid fa-diagram-next',
            'bug' => 'fa-solid fa-bug',
            default => $done ? 'fa-solid fa-circle-check' : 'fa-regular fa-circle',
        };
    }

    private function badgeForType(string $type): string
    {
        return match ($type) {
            'milestone' => __('search.badge.milestone'),
            'subtask' => __('search.badge.subtask'),
            default => '',
        };
    }
}

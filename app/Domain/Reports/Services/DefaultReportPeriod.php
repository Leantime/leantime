<?php

declare(strict_types=1);

namespace Leantime\Domain\Reports\Services;

use Leantime\Core\Domains\BaseService;
use Leantime\Core\Modules\ProjectModules;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Reports\Models\ReportPeriod;
use Leantime\Domain\Reports\Permissions\ReportsPermissions;
use Leantime\Domain\Reports\Repositories\ReportActivity;
use Leantime\Domain\Tickets\Repositories\Tickets as TicketRepository;

/**
 * Which period a strategy or program report opens on when nobody picked one: the last quarter, or
 * this quarter when nothing was recorded in the last one. Then a grant that has just started
 * doesn't open on a page of zeros.
 */
class DefaultReportPeriod extends BaseService
{
    public function __construct(
        private readonly ReportActivity $activity,
        private readonly ProjectService $projectService,
        private readonly TicketRepository $ticketRepository,
        private ProjectModules $projectModules,
    ) {}

    /**
     * Looks at the project and everything under it whose reports the person may see: the rest
     * isn't in their report either.
     */
    public function forProjectTree(int $projectId): ReportPeriod
    {
        $lastQuarter = ReportPeriod::lastQuarter();
        $projectIds = array_values(array_intersect(
            $this->activity->getProjectTree($projectId),
            $this->projectService->getAccessibleProjectIds(null, 'all')
        ));
        // The permission check reads each project's module switches: load them in one query.
        $this->projectModules->preload($projectIds);
        $projectIds = array_values(array_filter($projectIds, fn (int $id): bool => $this->can(ReportsPermissions::VIEW, $id)));

        return $projectIds === [] || $this->hasActivity($projectIds, $lastQuarter)
            ? $lastQuarter
            : ReportPeriod::thisQuarterSoFar();
    }

    /**
     * Whether the period has a status update, hours, or finished work in any of the projects.
     *
     * @param  int[]  $projectIds
     */
    private function hasActivity(array $projectIds, ReportPeriod $period): bool
    {
        $from = $period->fromDbString();
        $to = $period->toDbString();

        if ($this->activity->hasStatusUpdates($projectIds, $from, $to) || $this->activity->hasLoggedHours($projectIds, $from, $to)) {
            return true;
        }

        foreach ($this->activity->getStatusesReached($projectIds, $from, $to) as $projectId => $statuses) {
            $labels = $this->ticketRepository->getStateLabels($projectId);
            foreach ($statuses as $status) {
                // Archiving isn't finishing.
                if ($status !== -1 && ($labels[$status]['statusType'] ?? '') === 'DONE') {
                    return true;
                }
            }
        }

        return false;
    }
}

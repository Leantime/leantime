<?php

declare(strict_types=1);

namespace Leantime\Domain\Reports\Repositories;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Leantime\Core\Db\DatabaseHelper;
use Leantime\Core\Db\Db as DbCore;
use Leantime\Domain\Comments\Enums\CommentKind;

/**
 * Small yes-or-no lookups: was anything recorded in these projects in a period? Dates are in
 * database format (UTC). No access check: callers pass only projects the person can open.
 */
class ReportActivity
{
    private readonly ConnectionInterface $connection;

    public function __construct(DbCore $db, private readonly DatabaseHelper $dbHelper)
    {
        $this->connection = $db->getConnection();
    }

    /**
     * A project with everything under it: a strategy's programs and projects, a program's projects.
     *
     * @return int[]
     */
    public function getProjectTree(int $projectId): array
    {
        $tree = [$projectId];
        $level = [$projectId];
        while ($level !== []) {
            $level = $this->connection->table('zp_projects')
                ->whereIn('parent', $level)
                ->whereNotIn('id', $tree)
                ->pluck('id')
                ->map(fn (mixed $id): int => (int) $id)
                ->all();
            $tree = [...$tree, ...$level];
        }

        return $tree;
    }

    /**
     * @param  int[]  $projectIds
     */
    public function hasStatusUpdates(array $projectIds, string $from, string $to): bool
    {
        return $this->connection->table('zp_comment')
            ->where('module', 'project')
            ->whereIn('moduleId', $projectIds)
            ->whereBetween('date', [$from, $to])
            ->where(fn (Builder $query) => CommentKind::excludeFrom($query, 'status'))
            ->exists();
    }

    /**
     * @param  int[]  $projectIds
     */
    public function hasLoggedHours(array $projectIds, string $from, string $to): bool
    {
        return $this->connection->table('zp_timesheets')
            ->join('zp_tickets', 'zp_tickets.id', '=', 'zp_timesheets.ticketId')
            ->whereIn('zp_tickets.projectId', $projectIds)
            ->whereBetween('zp_timesheets.workDate', [$from, $to])
            ->where('zp_timesheets.hours', '<>', 0)
            ->exists();
    }

    /**
     * The statuses to-dos and milestones were moved to in the period, per project. A milestone
     * whose move to its status isn't in the history counts on its end date, or else on the day it
     * was last changed, as in the report.
     * Which statuses mean "done" differs per project, so the caller decides that.
     *
     * @param  int[]  $projectIds
     * @return array<int, int[]> Status ids by project id
     */
    public function getStatusesReached(array $projectIds, string $from, string $to): array
    {
        $moved = $this->connection->table('zp_tickethistory')
            ->join('zp_tickets', 'zp_tickets.id', '=', 'zp_tickethistory.ticketId')
            ->whereIn('zp_tickets.projectId', $projectIds)
            ->where('zp_tickethistory.changeType', 'status')
            ->whereBetween('zp_tickethistory.dateModified', [$from, $to])
            ->distinct()
            ->get(['zp_tickets.projectId', 'zp_tickethistory.changeValue as status']);

        $milestones = $this->connection->table('zp_tickets')
            ->whereIn('projectId', $projectIds)
            ->where('type', 'milestone')
            ->where(fn (Builder $query) => $query
                ->whereBetween('editTo', [$from, $to])
                ->orWhere(fn (Builder $query) => $query
                    // No end date: null, or a zero date in older databases.
                    ->where(fn (Builder $query) => $query->whereNull('editTo')->orWhere('editTo', '<', '1970-01-02 00:00:00'))
                    ->whereBetween('modified', [$from, $to])))
            ->whereNotExists(fn (Builder $query) => $query->select('id')
                ->from('zp_tickethistory')
                ->whereColumn('zp_tickethistory.ticketId', 'zp_tickets.id')
                ->where('changeType', 'status')
                // changeValue is a text column.
                ->whereRaw($this->dbHelper->wrapColumn('changeValue').' = '.$this->dbHelper->castAs($this->dbHelper->wrapColumn('zp_tickets.status'), 'text')))
            ->distinct()
            ->get(['projectId', 'status']);

        $statuses = [];
        foreach ([...$moved, ...$milestones] as $row) {
            // An empty status isn't status 0.
            if (is_numeric($row->status)) {
                $statuses[(int) $row->projectId][] = (int) $row->status;
            }
        }

        return $statuses;
    }
}

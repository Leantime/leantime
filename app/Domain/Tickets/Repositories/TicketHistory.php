<?php

namespace Leantime\Domain\Tickets\Repositories;

use Illuminate\Database\ConnectionInterface;
use Leantime\Core\Db\Db as DbCore;
use Leantime\Core\Support\EntityRelationshipEnum;

class TicketHistory
{
    private ConnectionInterface $db;

    /**
     * __construct - get database connection
     */
    public function __construct(DbCore $db)
    {
        $this->db = $db->getConnection();
    }

    /**
     * The to-dos of a person (assigned to them or collaborating) whose status changed since a day.
     *
     * @param  \DateTime  $startingFrom  The day, counted from its start.
     * @return array<int, int> To-do ids.
     */
    public function getIdsWithRecentStatusChange(\DateTime $startingFrom, int $userId): array
    {
        return $this->db->table('zp_tickethistory')
            ->join('zp_tickets', 'zp_tickets.id', '=', 'zp_tickethistory.ticketId')
            ->where('zp_tickethistory.dateModified', '>=', $startingFrom->format('Y-m-d'))
            ->where('zp_tickethistory.changeType', 'status')
            ->where(function ($person) use ($userId): void {
                $person->where('zp_tickets.editorId', (string) $userId)
                    ->orWhereExists(function ($collaborator) use ($userId): void {
                        $collaborator->selectRaw('1')
                            ->from('zp_entity_relationship')
                            ->whereColumn('zp_entity_relationship.entityA', 'zp_tickets.id')
                            ->where('zp_entity_relationship.entityAType', 'Ticket')
                            ->where('zp_entity_relationship.entityBType', 'User')
                            ->where('zp_entity_relationship.relationship', EntityRelationshipEnum::Collaborator->value)
                            ->where('zp_entity_relationship.entityB', $userId);
                    });
            })
            ->distinct()
            ->pluck('zp_tickethistory.ticketId')
            ->map(fn ($ticketId): int => (int) $ticketId)
            ->all();
    }

    /**
     * The statuses each of several to-dos was set to since a day, newest first.
     *
     * Access-agnostic: callers must authorize the to-dos before calling this.
     *
     * @param  \DateTime  $startingFrom  Changes from the start of this day on
     * @param  array<int, int>  $ticketIds  The to-dos
     * @return array<int, array<int, string>> [ticketId => [status key, ...]]; a to-do without a
     *                                        status change is left out
     */
    public function getRecentStatusChanges(\DateTime $startingFrom, array $ticketIds): array
    {
        $changes = [];

        // In parts: databases limit how many values one query can take.
        foreach (array_chunk($ticketIds, 1000) as $idsInPart) {
            $rows = $this->db->table('zp_tickethistory')
                ->where('dateModified', '>=', $startingFrom->format('Y-m-d'))
                ->where('changeType', 'status')
                ->whereIn('ticketId', $idsInPart)
                ->orderBy('dateModified', 'desc')
                ->get(['ticketId', 'changeValue']);

            foreach ($rows as $row) {
                $changes[(int) $row->ticketId][] = (string) $row->changeValue;
            }
        }

        return $changes;
    }

    /**
     * All recorded field changes of a ticket, oldest first, with the name of the user who made them.
     *
     * Access-agnostic: callers must authorize the ticket before calling this.
     *
     * @param  int  $ticketId  The ticket id
     * @param  int  $limit  Maximum number of rows (the most recent ones are kept)
     * @return array<int, array<string, mixed>> Rows with id, userId, changeType, changeValue,
     *                                          dateModified, firstname, lastname
     */
    public function getTicketChanges(int $ticketId, int $limit): array
    {
        $results = $this->db->table('zp_tickethistory')
            ->leftJoin('zp_user', 'zp_user.id', '=', 'zp_tickethistory.userId')
            ->select(
                'zp_tickethistory.id',
                'zp_tickethistory.userId',
                'zp_tickethistory.changeType',
                'zp_tickethistory.changeValue',
                'zp_tickethistory.dateModified',
                'zp_user.firstname',
                'zp_user.lastname'
            )
            ->where('zp_tickethistory.ticketId', $ticketId)
            ->orderBy('zp_tickethistory.dateModified', 'desc')
            ->orderBy('zp_tickethistory.id', 'desc')
            ->limit($limit)
            ->get();

        $rows = array_map(fn ($item): array => (array) $item, $results->toArray());

        return array_reverse($rows);
    }

    /**
     * The latest change of one field recorded before a given history row (ordered like
     * getTicketChanges(): by dateModified, then id).
     *
     * Access-agnostic: callers must authorize the ticket before calling this.
     *
     * @param  int  $ticketId  The ticket id
     * @param  string  $changeType  The field (changeType)
     * @param  string  $beforeDate  dateModified of the reference row
     * @param  int  $beforeId  id of the reference row
     * @return array<string, mixed>|null The row (same columns as getTicketChanges()), null if none
     */
    public function getLatestChangeBefore(int $ticketId, string $changeType, string $beforeDate, int $beforeId): ?array
    {
        $row = $this->db->table('zp_tickethistory')
            ->leftJoin('zp_user', 'zp_user.id', '=', 'zp_tickethistory.userId')
            ->select(
                'zp_tickethistory.id',
                'zp_tickethistory.userId',
                'zp_tickethistory.changeType',
                'zp_tickethistory.changeValue',
                'zp_tickethistory.dateModified',
                'zp_user.firstname',
                'zp_user.lastname'
            )
            ->where('zp_tickethistory.ticketId', $ticketId)
            ->where('zp_tickethistory.changeType', $changeType)
            ->where(function ($query) use ($beforeDate, $beforeId): void {
                $query->where('zp_tickethistory.dateModified', '<', $beforeDate)
                    ->orWhere(function ($sameTime) use ($beforeDate, $beforeId): void {
                        $sameTime->where('zp_tickethistory.dateModified', '=', $beforeDate)
                            ->where('zp_tickethistory.id', '<', $beforeId);
                    });
            })
            ->orderBy('zp_tickethistory.dateModified', 'desc')
            ->orderBy('zp_tickethistory.id', 'desc')
            ->first();

        return $row === null ? null : (array) $row;
    }

    /**
     * Display names for a set of user ids, keyed by user id.
     *
     * @param  array<int, int>  $userIds  The user ids to look up
     * @return array<int, string> "Firstname Lastname" keyed by user id
     */
    public function getUserNames(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        $users = $this->db->table('zp_user')
            ->select('id', 'firstname', 'lastname')
            ->whereIn('id', $userIds)
            ->get();

        $names = [];
        foreach ($users as $user) {
            $names[(int) $user->id] = trim($user->firstname.' '.$user->lastname);
        }

        return $names;
    }

    /**
     * Status changes of a project's to-dos within a time range, newest first.
     *
     * Every status change writes a history row (changeType 'status', changeValue = the new status
     * key). Milestones are left out. Access-agnostic: callers must authorize the project first.
     *
     * @param  int  $projectId  The project
     * @param  string  $from  Inclusive lower bound, 'Y-m-d H:i:s' in UTC
     * @param  string  $to  Inclusive upper bound, 'Y-m-d H:i:s' in UTC
     * @return array<int, array{ticketId: int, changeValue: string, dateModified: string, userId: int}>
     */
    public function getStatusChangesInProject(int $projectId, string $from, string $to): array
    {
        $rows = $this->db->table('zp_tickethistory')
            ->join('zp_tickets', 'zp_tickets.id', '=', 'zp_tickethistory.ticketId')
            ->select(
                'zp_tickethistory.ticketId',
                'zp_tickethistory.changeValue',
                'zp_tickethistory.dateModified',
                'zp_tickethistory.userId'
            )
            ->where('zp_tickets.projectId', $projectId)
            ->where('zp_tickets.type', '<>', 'milestone')
            ->where('zp_tickethistory.changeType', 'status')
            ->whereBetween('zp_tickethistory.dateModified', [$from, $to])
            ->orderBy('zp_tickethistory.dateModified', 'desc')
            ->orderBy('zp_tickethistory.id', 'desc')
            ->get();

        return array_map(fn ($row): array => [
            'ticketId' => (int) $row->ticketId,
            'changeValue' => (string) $row->changeValue,
            'dateModified' => (string) $row->dateModified,
            'userId' => (int) $row->userId,
        ], $rows->all());
    }

    /**
     * The status a to-do had before it was last archived (status -1), from its status history:
     * the newest recorded status that isn't -1. Null when the history has none.
     *
     * @param  int  $ticketId  The to-do.
     */
    public function getStatusBeforeArchive(int $ticketId): ?int
    {
        $value = $this->db->table('zp_tickethistory')
            ->where('ticketId', $ticketId)
            ->where('changeType', 'status')
            ->where('changeValue', '<>', '-1')
            ->orderByDesc('id')
            ->value('changeValue');

        return is_numeric($value) ? (int) $value : null;
    }
}

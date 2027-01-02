<?php

namespace Leantime\Domain\Notifications\Repositories;

use Illuminate\Database\ConnectionInterface;
use Leantime\Core\Db\Db as DbCore;

class Notifications
{
    private ConnectionInterface $db;

    /**
     * __construct - get database connection
     */
    public function __construct(DbCore $db)
    {
        $this->db = $db->getConnection();
    }

    public function getAllNotifications(int $userId, bool $showNewOnly = false, int $limitStart = 0, int $limitEnd = 100, array $filterOptions = []): false|array
    {
        $query = $this->db->table('zp_notifications')
            ->select(
                'zp_notifications.id',
                'userId',
                'read',
                'type',
                'module',
                'moduleId',
                'datetime',
                'url',
                'message',
                'authorId',
                'zp_user.firstname',
                'zp_user.lastname'
            )
            ->leftJoin('zp_user', 'zp_notifications.authorId', '=', 'zp_user.id')
            ->where('userId', $userId)
            ->whereNotIn('zp_notifications.type', self::NOT_IN_INBOX);

        if ($showNewOnly) {
            $query->where('read', 0);
        }

        if (count($filterOptions) > 0) {
            foreach ($filterOptions as $key => $value) {
                $query->where($key, $value);
            }
        }

        $results = $query->orderBy('datetime', 'desc')
            ->offset($limitStart)
            ->limit($limitEnd)
            ->get();

        return array_map(fn ($item): array => (array) $item, $results->toArray());
    }

    /**
     * The newest row of any of these types for a person written at or after $sinceUtc
     * ('Y-m-d H:i:s'), in the same shape as getAllNotifications() rows, or null.
     *
     * @param  array<int, string>  $types
     * @return array<string, mixed>|null
     */
    public function newestOfTypesSince(int $userId, array $types, string $sinceUtc): ?array
    {
        $row = $this->db->table('zp_notifications')
            ->select(
                'zp_notifications.id',
                'userId',
                'read',
                'type',
                'module',
                'moduleId',
                'datetime',
                'url',
                'message',
                'authorId',
                'zp_user.firstname',
                'zp_user.lastname'
            )
            ->leftJoin('zp_user', 'zp_notifications.authorId', '=', 'zp_user.id')
            ->where('userId', $userId)
            ->whereIn('zp_notifications.type', $types)
            ->where('datetime', '>=', $sinceUtc)
            ->orderBy('datetime', 'desc')
            ->first();

        return $row === null ? null : (array) $row;
    }

    /** Most notifications one INSERT writes: 9 values a row stay far below the 65,535 placeholders MySQL and PostgreSQL allow per query. */
    public const INSERT_CHUNK = 500;

    /**
     * Saves notifications, in chunks of INSERT_CHUNK rows inside one transaction: a batch import
     * can write a mention record for each of 10,000 to-dos, which one INSERT can't hold.
     *
     * @param  array<int, array<string, mixed>>  $notifications
     * @return bool|void True once all are saved; nothing when there are none.
     */
    public function addNotifications(array $notifications)
    {
        if (count($notifications) === 0) {
            return;
        }

        $insertData = [];
        foreach ($notifications as $notif) {
            $insertData[] = [
                'userId' => $notif['userId'],
                // Unread unless marked read (a mention record starts read).
                'read' => (int) ($notif['read'] ?? 0) === 1 ? 1 : 0,
                'type' => $notif['type'],
                'module' => $notif['module'],
                'moduleId' => $notif['moduleId'],
                'message' => $notif['message'],
                'datetime' => $notif['datetime'],
                'url' => $notif['url'],
                'authorId' => $notif['authorId'],
            ];
        }

        return $this->db->transaction(function () use ($insertData): bool {
            foreach (array_chunk($insertData, self::INSERT_CHUNK) as $chunk) {
                $this->db->table('zp_notifications')->insert($chunk);
            }

            return true;
        });
    }

    /**
     * A record that someone was told they were mentioned in an item, kept without a message of its
     * own: a batch import sends one notice for many to-dos and keeps one of these per to-do, so
     * a later import or edit doesn't tell them again. Never shown in the inbox or counted.
     */
    public const MENTION_RECORD = 'mention_record';

    /** Types the inbox, its unread count and the digest's "seen" check leave out. */
    public const NOT_IN_INBOX = ['ainotification', self::MENTION_RECORD];

    /** Entities per query in {@see latestByEntity()}: two WHERE terms each, well under SQLite's depth limit. */
    public const ENTITY_QUERY_CHUNK = 200;

    /**
     * For each given entity, when the user's newest READ and newest UNREAD inbox notifications
     * about it were created.
     *
     * The digest worker reads both: an email counts as seen only when a notification about its
     * entity was read AND nothing unread about that entity has arrived since the email was queued,
     * so an earlier read never hides a later update.
     *
     * @param  int  $userId  The inbox owner.
     * @param  array<int, array{module: string, moduleId: int}>  $entities  Entities to look up.
     * @return array<string, array{read: string|null, unread: string|null}> "module:moduleId" => the
     *                                                                      newest `datetime` (UTC, Y-m-d H:i:s) among
     *                                                                      that entity's read rows and among its unread
     *                                                                      rows (null when there are none). Entities
     *                                                                      with no notification at all are absent.
     */
    public function latestByEntity(int $userId, array $entities): array
    {
        $pairs = [];
        foreach ($entities as $entity) {
            $pairs[$entity['module'].':'.(int) $entity['moduleId']] = ['module' => $entity['module'], 'moduleId' => (int) $entity['moduleId']];
        }

        if ($pairs === []) {
            return [];
        }

        // Identifiers go through the grammar: zp_notifications is created with quoted camelCase
        // columns, which PostgreSQL would otherwise fold to lower case.
        $grammar = $this->db->getQueryGrammar();
        $read = $grammar->wrap('read');
        $datetime = $grammar->wrap('datetime');

        $latest = [];
        // One OR branch per entity, so a large backlog is asked in bounded chunks: SQLite refuses
        // an expression tree deeper than 1000 and the other engines have their own limits.
        foreach (array_chunk(array_values($pairs), self::ENTITY_QUERY_CHUNK) as $chunk) {
            $rows = $this->db->table('zp_notifications')
                ->select('module', 'moduleId')
                ->selectRaw('MAX(CASE WHEN '.$read.' = 1 THEN '.$datetime.' END) as '.$grammar->wrap('lastRead'))
                ->selectRaw('MAX(CASE WHEN '.$read.' = 1 THEN NULL ELSE '.$datetime.' END) as '.$grammar->wrap('lastUnread'))
                ->where('userId', $userId)
                // A mention record is "read" from the start; it says nothing about what was seen.
                ->where('type', '!=', self::MENTION_RECORD)
                ->where(function ($query) use ($chunk): void {
                    foreach ($chunk as $pair) {
                        $query->orWhere(function ($entity) use ($pair): void {
                            $entity->where('module', $pair['module'])->where('moduleId', $pair['moduleId']);
                        });
                    }
                })
                ->groupBy('module', 'moduleId')
                ->get();

            foreach ($rows as $row) {
                $latest[$row->module.':'.(int) $row->moduleId] = [
                    'read' => $row->lastRead === null ? null : (string) $row->lastRead,
                    'unread' => $row->lastUnread === null ? null : (string) $row->lastUnread,
                ];
            }
        }

        return $latest;
    }

    public function markNotificationRead(int $id, int $userId): bool
    {
        return $this->db->table('zp_notifications')
            ->where('id', $id)
            ->where('userId', $userId)
            ->update(['read' => 1]) > 0;
    }

    public function markNotificationUnread(int $id, int $userId): bool
    {
        return $this->db->table('zp_notifications')
            ->where('id', $id)
            ->where('userId', $userId)
            ->update(['read' => 0]) > 0;
    }

    public function markAllNotificationRead(int $userId): bool
    {
        $this->db->table('zp_notifications')
            ->where('userId', $userId)
            ->update(['read' => 1]);

        return true;
    }

    /**
     * Unread notification count for the given user. Excludes the
     * legacy ainotification type and mention records to match the inbox query's scope —
     * counts and inbox rows should be the same set. Uses the
     * (userId, read) composite index, so single fast lookup.
     */
    public function getUnreadCount(int $userId): int
    {
        return (int) $this->db->table('zp_notifications')
            ->where('userId', $userId)
            ->whereNotIn('type', self::NOT_IN_INBOX)
            ->where(function ($q): void {
                $q->where('read', 0)->orWhereNull('read');
            })
            ->count();
    }

    /**
     * The items each person was already told they were mentioned in: a mention notification
     * (the ordinary path sends one per person and item, and never a second) or a mention record
     * (a batch notice covered it).
     *
     * @param  string  $module  The module of the items, e.g. "tickets".
     * @param  array<int, int>  $userIds  The people.
     * @param  array<int, int>  $moduleIds  The items.
     * @return array<int, array<int, int>> Person => ids of the items they were notified about.
     */
    public function mentionedItems(string $module, array $userIds, array $moduleIds): array
    {
        $userIds = array_values(array_unique(array_filter(array_map(intval(...), $userIds), fn (int $id): bool => $id > 0)));
        $moduleIds = array_values(array_unique(array_filter(array_map(intval(...), $moduleIds), fn (int $id): bool => $id > 0)));
        if ($userIds === [] || $moduleIds === []) {
            return [];
        }

        $mentioned = [];
        // Both lists are chunked, so no query carries more than 500 + 500 values.
        foreach (array_chunk($userIds, 500) as $userChunk) {
            foreach (array_chunk($moduleIds, 500) as $chunk) {
                $rows = $this->db->table('zp_notifications')
                    ->whereIn('type', ['mention', self::MENTION_RECORD])
                    ->where('module', $module)
                    ->whereIn('userId', $userChunk)
                    ->whereIn('moduleId', $chunk)
                    ->distinct()
                    ->get(['userId', 'moduleId']);
                foreach ($rows as $row) {
                    $mentioned[(int) $row->userId][] = (int) $row->moduleId;
                }
            }
        }

        return $mentioned;
    }
}

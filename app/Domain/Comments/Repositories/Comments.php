<?php

namespace Leantime\Domain\Comments\Repositories;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Leantime\Core\Db\Db as DbCore;
use Leantime\Domain\Comments\Enums\CommentKind;

class Comments
{
    private ConnectionInterface $db;

    public function __construct(DbCore $db)
    {
        $this->db = $db->getConnection();
    }

    /**
     * Comments on one entity, newest first unless $orderByState is 1.
     *
     * The module must match exactly. The database collation may compare case- and
     * accent-insensitively ("ARTICLE", "árticle" match "article"), and callers authorize by the
     * module they pass, so a spelling the service doesn't recognize must not read another
     * module's comments.
     *
     * @param  string  $module  The stored comment module (ticket, article, ...)
     * @param  int  $moduleId  The entity id
     * @param  int  $parent  Parent comment id (0 = top level, negative = any)
     * @param  int  $orderByState  1 for oldest first
     * @return false|array Comment rows as arrays
     */
    public function getComments(string $module, int $moduleId, int $parent = 0, int $orderByState = 0): false|array
    {
        $orderBy = $orderByState === 1 ? 'asc' : 'desc';

        $query = $this->db->table('zp_comment as comment')
            ->select(
                'comment.id',
                'comment.module',
                'comment.text',
                'comment.date',
                'comment.moduleId',
                'comment.userId',
                'comment.commentParent',
                'comment.status',
                'user.firstname',
                'user.lastname',
                'user.profileId',
                'user.modified AS userModified'
            )
            ->addSelect('comment.date AS rawDate')
            ->join('zp_user as user', 'comment.userId', '=', 'user.id')
            ->where('comment.moduleId', $moduleId)
            ->where('comment.module', $module);

        if ($parent >= 0) {
            $query->where('comment.commentParent', $parent);
        }

        $results = $query->orderBy('comment.date', $orderBy)->get()
            ->filter(fn ($item): bool => $item->module === $module)
            ->values();

        return array_map(fn ($item): array => (array) $item, $results->toArray());
    }

    /**
     * @return int|mixed
     */
    public function countComments(?string $module = null, ?int $moduleId = null): mixed
    {
        $query = $this->db->table('zp_comment as comment');

        if ($module !== null) {
            $query->where('module', $module);
        }

        if ($moduleId !== null) {
            $query->where('moduleId', $moduleId);
        }

        return $query->count();
    }

    /**
     * @return array<int, array<string, mixed>> The direct replies to one comment, oldest first.
     */
    public function getReplies(int $id): false|array
    {
        return $this->getRepliesOf([$id])[$id] ?? [];
    }

    /**
     * The direct replies to several comments, read in one query.
     *
     * @param  array<int, int>  $ids  Comment ids.
     * @return array<int, array<int, array<string, mixed>>> Replies by comment id, oldest first. A
     *                                                      comment without replies has no entry.
     */
    public function getRepliesOf(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $results = $this->db->table('zp_comment as comment')
            ->select(
                'comment.id',
                'comment.text',
                'comment.date',
                'comment.moduleId',
                'comment.userId',
                'comment.commentParent',
                'user.firstname',
                'user.lastname',
                'user.profileId',
                'user.modified AS userModified'
            )
            ->join('zp_user as user', 'comment.userId', '=', 'user.id')
            ->whereIn('comment.commentParent', $ids)
            ->orderBy('comment.id')
            ->get();

        $replies = [];
        foreach ($results as $reply) {
            $replies[(int) $reply->commentParent][] = (array) $reply;
        }

        return $replies;
    }

    public function getComment(int $id): array|false
    {
        $result = $this->db->table('zp_comment as comment')
            ->select(
                'comment.id',
                'comment.text',
                'comment.date',
                'comment.module',
                'comment.moduleId',
                'comment.userId',
                'comment.commentParent',
                'comment.status',
                'user.firstname',
                'user.lastname'
            )
            ->join('zp_user as user', 'comment.userId', '=', 'user.id')
            ->where('comment.id', $id)
            ->first();

        return $result ? (array) $result : false;
    }

    /**
     * Resolve the owning project of a comment target (module + entity id) for authorization.
     *
     * Comments are cross-module; each module maps to a project differently:
     *  - project        -> the moduleId IS the project id
     *  - ticket         -> zp_tickets.projectId
     *  - canvas family  -> the moduleId is a zp_canvas_items row; project via its canvas. Only the
     *    KNOWN canvas comment modules are resolved this way: 'article', 'idea', and every
     *    "<type>canvasitem" (goalcanvasitem, leancanvasitem, wikicanvasitem, ...).
     *  - client / anything else -> null (company-scoped or unknown; the caller falls back to a
     *    session-scoped capability check so behavior is unchanged for those targets). An unknown
     *    module is NOT run through the canvas lookup, so it can never accidentally resolve a project
     *    from a colliding zp_canvas_items id.
     *
     * Direct table reads are used deliberately (no cross-domain service calls) to keep this a
     * decoupled, side-effect-free authorization lookup that cannot recurse into other gates.
     */
    public function resolveModuleProjectId(string $module, int $moduleId): ?int
    {
        if ($moduleId <= 0) {
            return null;
        }

        if ($module === 'project') {
            return $moduleId;
        }

        if ($module === 'ticket') {
            $projectId = $this->db->table('zp_tickets')->where('id', $moduleId)->value('projectId');

            return $projectId !== null ? (int) $projectId : null;
        }

        // Canvas-backed comment targets store the canvas-item id as the moduleId. Restrict to the
        // known canvas comment modules so an unknown module falls through to null (session-scoped).
        if ($module === 'article' || $module === 'idea' || str_ends_with($module, 'canvasitem')) {
            // zp_canvas_items is shared by every canvas type with one id sequence, so a bare item
            // id may belong to a different canvas type. Require the canvas type the module implies
            // (article -> wiki, idea -> idea, {x}canvasitem -> {x}canvas) and fail closed otherwise.
            $expectedCanvasType = match (true) {
                $module === 'article' => 'wiki',
                $module === 'idea' => 'idea',
                default => substr($module, 0, -strlen('item')),
            };

            $projectId = $this->db->table('zp_canvas_items')
                ->join('zp_canvas', 'zp_canvas.id', '=', 'zp_canvas_items.canvasId')
                ->where('zp_canvas_items.id', $moduleId)
                ->where('zp_canvas.type', $expectedCanvasType)
                ->value('zp_canvas.projectId');

            return $projectId !== null ? (int) $projectId : null;
        }

        return null;
    }

    public function addComment(array $values, string $module): false|string
    {
        $parentId = (int) ($values['commentParent'] ?? 0);

        return $this->db->transaction(function () use ($values, $module, $parentId): false|string {
            // A reply locks its parent row before inserting. deleteComment() locks the same row
            // first, so whichever transaction wins, no reply can commit under a parent that is
            // being deleted. The service validates the parent up front; this re-check closes
            // the race between that validation and the insert.
            if ($parentId > 0) {
                $parent = $this->db->table('zp_comment')
                    ->where('id', $parentId)
                    ->lockForUpdate()
                    ->first();

                if ($parent === null) {
                    return false;
                }
            }

            $id = $this->db->table('zp_comment')->insertGetId([
                'text' => $values['text'],
                'userId' => $values['userId'],
                'date' => $values['date'],
                'moduleId' => $values['moduleId'],
                'module' => $module,
                'commentParent' => $values['commentParent'],
                'status' => $values['status'] ?? '',
            ]);

            return $id ? (string) $id : false;
        });
    }

    /**
     * Delete a comment and every reply beneath it.
     *
     * Threads are one level deep, but older rows can nest further. Walk descendants iteratively
     * and delete the collected thread in one transaction, so no reply is left hidden under a
     * missing parent while still counted on its entity. The walk is limited to the comment's own
     * entity: rows pointing at it from another entity are legacy corruption migration 30541
     * removes, and deleting them here would reach into a project the user may have no rights in.
     */
    public function deleteComment(int $id): bool
    {
        return $this->db->transaction(function () use ($id): bool {
            // Lock the comment before walking its thread. addComment() locks the same row before
            // inserting a reply, so a concurrent reply either lands before the walk (and is
            // deleted with the thread) or fails its parent check once the row is gone.
            $comment = $this->db->table('zp_comment')
                ->where('id', $id)
                ->lockForUpdate()
                ->first();

            if ($comment === null) {
                return false;
            }

            $commentIds = [$id];
            $parentIds = [$id];

            while ($parentIds !== []) {
                // Locking read: canvas replies are not always flattened, so an insert can target
                // a non-root reply. Locking every discovered descendant serializes those inserts
                // with this deletion — and a locking read also sees rows committed after the
                // transaction's snapshot, so nothing in the thread can slip past the walk.
                $childIds = $this->db->table('zp_comment')
                    ->where('module', $comment->module)
                    ->where('moduleId', $comment->moduleId)
                    ->whereIn('commentParent', $parentIds)
                    ->lockForUpdate()
                    ->pluck('id')
                    ->map(fn ($childId): int => (int) $childId)
                    ->all();

                $childIds = array_values(array_diff(array_unique($childIds), $commentIds));
                $commentIds = array_merge($commentIds, $childIds);
                $parentIds = $childIds;
            }

            return $this->db->table('zp_comment')
                ->whereIn('id', $commentIds)
                ->delete() > 0;
        });
    }

    public function editComment(string $text, int $id): bool
    {
        $this->db->table('zp_comment')
            ->where('id', $id)
            ->update(['text' => $text]);

        return true;
    }

    /**
     * Turn an open question into an answered one. Any other comment stays as it is.
     *
     * @param  int  $id  The question's comment id.
     */
    public function markQuestionAnswered(int $id): void
    {
        $this->db->table('zp_comment')
            ->where('id', $id)
            ->where('status', CommentKind::Question->value)
            ->update(['status' => CommentKind::Answered->value]);
    }

    /**
     * Comments in the projects the session user can access, optionally narrowed to one project
     * and/or entity id. Comments on other users' draft articles are excluded.
     *
     * @param  int|null  $projectId  Only this project (null or 0 for all accessible projects)
     * @param  int|null  $moduleId  Only comments on this entity id (null or 0 for all)
     * @return array|false Comment rows as arrays, with the author's firstname and lastname (null for a deleted account)
     */
    public function getAllAccountComments(?int $projectId, ?int $moduleId): array|false
    {
        $userId = session('userdata.id') ?? -1;
        $clientId = session('userdata.clientId') ?? -1;
        $requesterRole = session()->exists('userdata') ? session('userdata.role') : -1;

        $query = $this->db->table('zp_comment as comment')
            ->select(
                'comment.id',
                'comment.module',
                'comment.text',
                'comment.date',
                'comment.moduleId',
                'comment.userId',
                'comment.commentParent',
                'comment.status',
                'author.firstname',
                'author.lastname',
                'zp_projects.id AS projectId'
            )
            ->leftJoin('zp_user as author', 'comment.userId', '=', 'author.id')
            // moduleId means a different table per module, so each join only applies to its own
            // module. Joining on the id alone tied a to-do comment to whatever canvas item shared
            // its id, and through it to that item's project.
            ->leftJoin('zp_tickets', function ($join): void {
                $join->on('comment.moduleId', '=', 'zp_tickets.id')
                    ->where('comment.module', '=', 'ticket');
            })
            ->leftJoin('zp_canvas_items', function ($join): void {
                $join->on('comment.moduleId', '=', 'zp_canvas_items.id')
                    ->where(function ($canvasModule): void {
                        $canvasModule->whereIn('comment.module', ['article', 'idea'])
                            ->orWhere('comment.module', 'like', '%canvasitem');
                    });
            })
            ->leftJoin('zp_canvas', 'zp_canvas.id', '=', 'zp_canvas_items.canvasId')
            ->leftJoin('zp_projects', function ($join): void {
                $join->on('zp_canvas.projectId', '=', 'zp_projects.id')
                    ->orOn('zp_tickets.projectId', '=', 'zp_projects.id')
                    ->orWhere(function ($projectComment): void {
                        $projectComment->whereColumn('comment.moduleId', 'zp_projects.id')
                            ->where('comment.module', '=', 'project');
                    });
            })
            ->where(function ($q) use ($userId, $clientId, $requesterRole): void {
                $q->whereIn('zp_projects.id', function ($subquery) use ($userId): void {
                    $subquery->select('projectId')
                        ->from('zp_relationuserproject')
                        ->where('userId', $userId);
                })
                    ->orWhere('zp_projects.psettings', 'all')
                    ->orWhere(function ($q2) use ($clientId): void {
                        $q2->where('zp_projects.psettings', 'clients')
                            ->where('zp_projects.clientId', $clientId);
                    })
                    ->orWhere(function ($q3) use ($requesterRole): void {
                        if (in_array($requesterRole, ['admin', 'manager'])) {
                            $q3->whereRaw('1=1');
                        }
                    });
            });

        // A comment on a Docs article is as private as the article: another user's draft hides
        // its comments. Anything but the literal 'draft' status (published, or none for
        // template-created articles) is visible, matching Wiki::isVisibleToCurrentUser().
        $query->where(function ($visible) use ($userId): void {
            $visible->where('comment.module', '<>', 'article')
                ->orWhereNull('zp_canvas_items.status')
                ->orWhere('zp_canvas_items.status', '<>', 'draft')
                ->orWhere('zp_canvas_items.author', $userId);
        });

        if (isset($projectId) && $projectId > 0) {
            $query->where('zp_projects.id', $projectId);
        }

        if (isset($moduleId) && $moduleId > 0) {
            $query->where('comment.moduleId', $moduleId);
        }

        $results = $query->groupBy(
            'comment.id',
            'comment.module',
            'comment.text',
            'comment.date',
            'comment.moduleId',
            'comment.userId',
            'comment.commentParent',
            'comment.status',
            'author.firstname',
            'author.lastname',
            'zp_projects.id'
        )->get();

        return array_map(fn ($item): array => (array) $item, $results->toArray());
    }

    /**
     * Decision and summary comments (CommentKind) in one project, newest first: those on the
     * project itself and those on its to-dos and milestones.
     *
     * Access-agnostic: callers must authorize the project first.
     *
     * @param  int  $projectId  The project id
     * @param  array<int, string>  $kinds  CommentKind values to include
     * @param  string|null  $fromDb  Period start, UTC database format, inclusive
     * @param  string|null  $untilDb  Period end, UTC database format, inclusive
     * @param  int  $limit  Maximum rows
     * @return array<int, array<string, mixed>> Comment rows with the author's name and, for to-do
     *                                          comments, the to-do's headline and type
     */
    public function getRecordComments(int $projectId, array $kinds, ?string $fromDb, ?string $untilDb, int $limit): array
    {
        $results = $this->db->table('zp_comment as comment')
            ->leftJoin('zp_user as user', 'comment.userId', '=', 'user.id')
            ->leftJoin('zp_tickets as ticket', function ($join): void {
                $join->on('comment.moduleId', '=', 'ticket.id')
                    ->where('comment.module', '=', 'ticket');
            })
            ->select(
                'comment.id',
                'comment.module',
                'comment.moduleId',
                'comment.text',
                'comment.date',
                'comment.userId',
                'comment.status',
                'user.firstname',
                'user.lastname',
                'ticket.headline AS entityHeadline',
                'ticket.type AS entityType'
            )
            ->whereIn('comment.status', $kinds)
            ->where('comment.commentParent', 0)
            ->where(function (Builder $query) use ($projectId): void {
                $query->where(fn (Builder $q) => $q->where('comment.module', 'ticket')->where('ticket.projectId', $projectId))
                    ->orWhere(fn (Builder $q) => $q->where('comment.module', 'project')->where('comment.moduleId', $projectId));
            })
            ->when($fromDb !== null, fn (Builder $query) => $query->where('comment.date', '>=', $fromDb))
            ->when($untilDb !== null, fn (Builder $query) => $query->where('comment.date', '<=', $untilDb))
            ->orderBy('comment.date', 'desc')
            ->orderBy('comment.id', 'desc')
            ->limit($limit)
            ->get()
            // Exact module match, as in getComments(): the collation may compare loosely.
            ->filter(fn ($row): bool => in_array($row->module, ['ticket', 'project'], true))
            ->values();

        return array_map(fn ($row): array => (array) $row, $results->toArray());
    }

    /**
     * Top-level comments on one entity posted within a period, newest first.
     *
     * Access-agnostic: callers must authorize the entity first.
     *
     * @param  string  $module  The stored comment module (ticket, project, ...)
     * @param  int  $moduleId  The entity id
     * @param  string  $fromDb  Period start, UTC database format (Y-m-d H:i:s), inclusive
     * @param  string  $untilDb  Period end, UTC database format (Y-m-d H:i:s), inclusive
     * @return array<int, array<string, mixed>> Comment rows with the author's first and last name
     */
    public function getCommentsBetween(string $module, int $moduleId, string $fromDb, string $untilDb): array
    {
        $results = $this->db->table('zp_comment as comment')
            ->leftJoin('zp_user as user', 'comment.userId', '=', 'user.id')
            ->select(
                'comment.id',
                'comment.module',
                'comment.text',
                'comment.date',
                'comment.moduleId',
                'comment.userId',
                'comment.status',
                'user.firstname',
                'user.lastname'
            )
            ->where('comment.moduleId', $moduleId)
            ->where('comment.module', $module)
            ->where('comment.commentParent', 0)
            ->whereBetween('comment.date', [$fromDb, $untilDb])
            ->orderBy('comment.date', 'desc')
            ->orderBy('comment.id', 'desc')
            ->get()
            // Exact module match, as in getComments(): the collation may compare loosely.
            ->filter(fn ($row): bool => $row->module === $module)
            ->values();

        return array_map(fn ($row): array => (array) $row, $results->toArray());
    }

    /**
     * The latest comment (top level or reply) on each of a set of entities, keyed by entity id.
     *
     * Access-agnostic: callers must authorize the entities first.
     *
     * @param  string  $module  The stored comment module (ticket, project, ...)
     * @param  array<int, int>  $moduleIds  The entity ids
     * @return array<int, array<string, mixed>> Comment rows (id, moduleId, text, date, userId,
     *                                          firstname, lastname) keyed by moduleId
     */
    public function getLatestComments(string $module, array $moduleIds): array
    {
        $moduleIds = array_values(array_unique(array_filter(array_map(intval(...), $moduleIds))));

        if ($moduleIds === []) {
            return [];
        }

        // The newest comment per entity, picked in SQL (MAX(id) per entity), then checked against
        // the exact module as in getComments(): the collation may compare loosely, so a 'TICKET'
        // row must not stand in for the real latest 'ticket' comment. A winner with the wrong
        // module is excluded and that entity is asked again, so the common case is two queries
        // and no entity's full comment history is loaded.
        $latest = [];
        $pending = $moduleIds;
        $excluded = [];

        while ($pending !== []) {
            $winners = $this->db->table('zp_comment')
                ->selectRaw('MAX(id) AS id')
                ->where('module', $module)
                ->whereIn('moduleId', $pending)
                ->when($excluded !== [], fn ($query) => $query->whereNotIn('id', $excluded))
                ->groupBy('moduleId')
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all();

            if ($winners === []) {
                break;
            }

            $rows = $this->db->table('zp_comment as comment')
                ->leftJoin('zp_user as user', 'comment.userId', '=', 'user.id')
                ->select(
                    'comment.id',
                    'comment.moduleId',
                    'comment.module',
                    'comment.text',
                    'comment.date',
                    'comment.userId',
                    'user.firstname',
                    'user.lastname'
                )
                ->whereIn('comment.id', $winners)
                ->get();

            $pending = [];
            foreach ($rows as $row) {
                if ($row->module === $module) {
                    $latest[(int) $row->moduleId] = (array) $row;
                } else {
                    $excluded[] = (int) $row->id;
                    $pending[] = (int) $row->moduleId;
                }
            }
        }

        return $latest;
    }
}

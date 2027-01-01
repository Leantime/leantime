<?php

namespace Leantime\Domain\Blueprints\Repositories;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Leantime\Core\Db\DatabaseHelper;
use Leantime\Core\Db\Db as DbCore;
use Leantime\Core\Db\Repository;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Domain\Tickets\Repositories\Tickets;

/**
 * @api
 */
class Blueprints extends Repository
{
    /**
     * Columns on zp_canvas_items that may be written via patchCanvasItem().
     * Acts as a mass-assignment allowlist for the inline-update API.
     */
    private const PATCHABLE_COLUMNS = [
        'title', 'description', 'assumptions', 'data', 'conclusion',
        'box', 'status', 'relates', 'milestoneId', 'kpi', 'data1',
        'startDate', 'endDate', 'setting', 'metricType', 'startValue',
        'currentValue', 'endValue', 'impact', 'effort', 'probability',
        'action', 'assignedTo', 'parent', 'tags', 'sortindex',
        'why_this_matters', 'starting_picture',
    ];

    /** Columns on zp_canvas_items that editCanvasItem() writes, when its payload has them. */
    private const EDITABLE_COLUMNS = [
        'title', 'description', 'assumptions', 'data', 'conclusion', 'status',
        'relates', 'milestoneId', 'kpi', 'data1', 'startDate', 'endDate', 'setting',
        'metricType', 'startValue', 'currentValue', 'endValue', 'impact', 'effort',
        'probability', 'action', 'assignedTo', 'parent', 'tags',
    ];

    protected ConnectionInterface $connection;

    protected DatabaseHelper $dbHelper;

    private readonly Tickets $ticketRepo;

    /**
     * @param  DbCore  $db  Database connection
     * @param  Tickets  $ticketRepo  Ticket repository
     * @param  DatabaseHelper  $dbHelper  Database helper
     */
    public function __construct(
        DbCore $db,
        Tickets $ticketRepo,
        DatabaseHelper $dbHelper
    ) {
        $this->connection = $db->getConnection();
        $this->ticketRepo = $ticketRepo;
        $this->dbHelper = $dbHelper;
    }

    /**
     * @param  int  $projectId  Project ID
     * @param  string  $canvasType  Database type (e.g., "swotcanvas")
     * @return false|array<int, array<string, mixed>>
     */
    public function getAllCanvas(int $projectId, string $canvasType): false|array
    {
        return $this->getAllCanvasOfTypes($projectId, [$canvasType]);
    }

    /**
     * A project's boards of several types in one query, each with its `type` and item count
     * (`boxItems`), ordered by title and creation.
     *
     * @param  int  $projectId  Project ID
     * @param  list<string>  $canvasTypes  Database types (e.g., ["swotcanvas", "leancanvas"])
     * @return array<int, array<string, mixed>>
     */
    public function getAllCanvasOfTypes(int $projectId, array $canvasTypes): array
    {
        if ($canvasTypes === []) {
            return [];
        }

        $results = $this->connection->table('zp_canvas')
            ->select([
                'zp_canvas.id',
                'zp_canvas.type',
                'zp_canvas.title',
                'zp_canvas.author',
                'zp_canvas.created',
                'zp_canvas.description',
                't1.firstname as authorFirstname',
                't1.lastname as authorLastname',
            ])
            ->selectRaw('COUNT(zp_canvas_items.id) AS '.$this->dbHelper->wrapColumn('boxItems'))
            ->leftJoin('zp_user as t1', 'zp_canvas.author', '=', 't1.id')
            ->leftJoin('zp_canvas_items', 'zp_canvas.id', '=', 'zp_canvas_items.canvasId')
            ->whereIn('zp_canvas.type', $canvasTypes)
            ->where('projectId', $projectId)
            ->groupBy(['zp_canvas.id', 'zp_canvas.type', 'zp_canvas.title', 'zp_canvas.created', 'zp_canvas.author', 'zp_canvas.description', 't1.firstname', 't1.lastname'])
            ->orderBy('zp_canvas.title')
            ->orderBy('zp_canvas.created')
            ->get();

        return array_map(fn ($item): array => (array) $item, $results->toArray());
    }

    /**
     * @param  int  $canvasId  Canvas board ID
     * @param  string  $canvasType  Database type (e.g., "swotcanvas")
     * @return false|array<int, array<string, mixed>>
     */
    public function getSingleCanvas(int $canvasId, string $canvasType): false|array
    {
        $results = $this->connection->table('zp_canvas')
            ->select([
                'zp_canvas.id',
                'zp_canvas.title',
                'zp_canvas.author',
                'zp_canvas.created',
                'zp_canvas.projectId',
                't1.firstname as authorFirstname',
                't1.lastname as authorLastname',
            ])
            ->leftJoin('zp_user as t1', 'zp_canvas.author', '=', 't1.id')
            ->where('type', $canvasType)
            ->where('zp_canvas.id', $canvasId)
            ->orderBy('zp_canvas.title')
            ->orderBy('zp_canvas.created')
            ->get();

        return array_map(fn ($item): array => (array) $item, $results->toArray());
    }

    /**
     * Resolve the project id a canvas ITEM ultimately belongs to (item → board → project),
     * optionally constrained to a canvas $canvasType. Returns null when the item does not exist
     * OR its board is of a different type.
     *
     * This is a fail-CLOSED primitive: the service layer uses it to authorize by-id item
     * operations against the item's REAL project, never the caller's session project. A
     * `null` return must be treated as "deny" — never as "fall back to currentProject".
     *
     * @param  int  $itemId  Canvas item id
     * @param  string|null  $canvasType  Constrain to this board type (e.g. "swotcanvas"); null = any type
     */
    public function getCanvasItemProjectId(int $itemId, ?string $canvasType = null): ?int
    {
        $query = $this->connection->table('zp_canvas_items')
            ->leftJoin('zp_canvas', 'zp_canvas.id', '=', 'zp_canvas_items.canvasId')
            ->where('zp_canvas_items.id', $itemId);

        if ($canvasType !== null) {
            $query->where('zp_canvas.type', $canvasType);
        }

        $projectId = $query->value('zp_canvas.projectId');

        return $projectId !== null ? (int) $projectId : null;
    }

    /**
     * Resolve the project id a canvas BOARD belongs to, optionally constrained to a canvas
     * $canvasType. Returns null when the board does not exist OR is of a different type.
     *
     * Fail-CLOSED companion to {@see getCanvasItemProjectId()} for by-id board operations.
     *
     * @param  int  $canvasId  Canvas board id
     * @param  string|null  $canvasType  Constrain to this board type; null = any type
     */
    public function getCanvasProjectId(int $canvasId, ?string $canvasType = null): ?int
    {
        $query = $this->connection->table('zp_canvas')
            ->where('id', $canvasId);

        if ($canvasType !== null) {
            $query->where('type', $canvasType);
        }

        $projectId = $query->value('projectId');

        return $projectId !== null ? (int) $projectId : null;
    }

    /**
     * The board a canvas item is on, or null when the item doesn't exist.
     *
     * @param  int  $itemId  Canvas item id
     */
    public function getCanvasItemBoardId(int $itemId): ?int
    {
        $canvasId = $this->connection->table('zp_canvas_items')->where('id', $itemId)->value('canvasId');

        return $canvasId !== null ? (int) $canvasId : null;
    }

    /**
     * A canvas item's text (its description column), or null when the item doesn't exist.
     *
     * @param  int  $itemId  Canvas item id
     */
    public function getCanvasItemText(int $itemId): ?string
    {
        $text = $this->connection->table('zp_canvas_items')->where('id', $itemId)->value('description');

        return $text !== null ? (string) $text : null;
    }

    /**
     * The type of a canvas board (e.g. "swotcanvas"), or null when the board doesn't exist.
     *
     * @param  int  $canvasId  Canvas board id
     */
    public function getCanvasType(int $canvasId): ?string
    {
        $type = $this->connection->table('zp_canvas')->where('id', $canvasId)->value('type');

        return $type !== null ? (string) $type : null;
    }

    /**
     * @param  int  $id  Canvas board ID
     */
    public function deleteCanvas(int $id): void
    {
        $this->connection->table('zp_canvas_items')
            ->where('canvasId', $id)
            ->delete();

        $this->connection->table('zp_canvas')
            ->where('id', $id)
            ->delete();
    }

    /**
     * @param  array<string, mixed>  $values  Canvas values
     * @param  string  $canvasType  Database type (e.g., "swotcanvas")
     */
    public function addCanvas(array $values, string $canvasType): false|string
    {
        $insertId = $this->connection->table('zp_canvas')->insertGetId([
            'title' => $values['title'],
            'description' => $values['description'] ?? '',
            'author' => $values['author'],
            'created' => dtHelper()->dbNow()->formatDateTimeForDb(),
            'type' => $canvasType,
            'projectId' => $values['projectId'],
        ]);

        return (string) $insertId;
    }

    /**
     * Updates a board's title, and its description when $values has one: a rename keeps the description.
     *
     * @param  array<string, mixed>  $values  Canvas values
     */
    public function updateCanvas(array $values): mixed
    {
        $changes = ['title' => $values['title']];
        if (array_key_exists('description', $values)) {
            // An emptied field arrives as null.
            $changes['description'] = $values['description'] ?? '';
        }

        return $this->connection->table('zp_canvas')
            ->where('id', $values['id'])
            ->update($changes);
    }

    /**
     * Update a canvas item's editable columns. Only the columns in $values are written: the item
     * windows show a few of them, and a save must not blank the ones they don't show.
     *
     * The target id must be a single positive integer; anything else (notably an array, which a
     * `where('id', [...])` would silently turn into an IN-list) is ignored.
     *
     * @param  array<string, mixed>  $values  Item values (`itemId` or `id` selects the row)
     */
    public function editCanvasItem(array $values): void
    {
        $rawItemId = $values['itemId'] ?? $values['id'] ?? null;
        if (! is_int($rawItemId) && ! is_string($rawItemId)) {
            return;
        }

        $itemId = (int) $rawItemId;
        if ($itemId <= 0) {
            return;
        }

        $updates = [];
        foreach (self::EDITABLE_COLUMNS as $column) {
            if (array_key_exists($column, $values)) {
                // A blank form field arrives as null.
                $updates[$column] = $values[$column] ?? '';
            }
        }
        $updates['modified'] = dtHelper()->dbNow()->formatDateTimeForDb();

        $this->connection->table('zp_canvas_items')
            ->where('id', $itemId)
            ->update($updates);
    }

    /**
     * @param  int  $id  Item ID
     * @param  array<string, mixed>  $params  Fields to patch
     */
    public function patchCanvasItem(int $id, array $params): bool
    {
        $updates = [];
        foreach ($params as $key => $value) {
            if (in_array($key, self::PATCHABLE_COLUMNS, true)) {
                $updates[$key] = $value;
            }
        }

        if ($updates === []) {
            return false;
        }

        return (bool) $this->connection->table('zp_canvas_items')
            ->where('id', $id)
            ->update($updates);
    }

    /**
     * Marks a canvas item as changed now, as the item dialog's save does; recent boards sort by it.
     *
     * @param  int  $id  Item ID
     */
    public function touchCanvasItem(int $id): void
    {
        $this->connection->table('zp_canvas_items')
            ->where('id', $id)
            ->update(['modified' => dtHelper()->dbNow()->formatDateTimeForDb()]);
    }

    /**
     * Change one column of a canvas item inside a transaction that locks the row, so the value
     * $change starts from is still the stored one when the new value is written.
     *
     * @param  int  $id  Canvas item id
     * @param  string  $field  A column from the patchable allowlist
     * @param  callable(?string): string  $change  Gets the stored value, returns the new one
     * @return bool|null True when a new value was written (and modified moved to now), false when
     *                   $change returned the stored value, null when the item doesn't exist
     *
     * @throws \InvalidArgumentException When $field isn't in the patchable allowlist.
     */
    public function changeCanvasItemField(int $id, string $field, callable $change): ?bool
    {
        if (! in_array($field, self::PATCHABLE_COLUMNS, true)) {
            throw new \InvalidArgumentException("Canvas item field '$field' can't be changed.");
        }

        return $this->connection->transaction(function () use ($id, $field, $change): ?bool {
            $row = $this->connection->table('zp_canvas_items')
                ->where('id', $id)
                ->lockForUpdate()
                ->first([$field]);

            if ($row === null) {
                return null;
            }

            // Compare with the same value $change was given: numeric columns can come back as
            // integers, and an unchanged value must not be written again.
            $current = $row->{$field} === null ? null : (string) $row->{$field};
            $new = $change($current);
            if ($new === $current) {
                return false;
            }

            // modified isn't updated by the database, and the boards overview orders by it.
            $this->connection->table('zp_canvas_items')
                ->where('id', $id)
                ->update([$field => $new, 'modified' => dtHelper()->dbNow()->formatDateTimeForDb()]);

            return true;
        });
    }

    /**
     * @param  int  $id  Canvas board ID
     * @param  string  $commentModule  Comment module name (e.g., "swotcanvasitem")
     * @return false|array<int, array<string, mixed>>
     */
    public function getCanvasItemsById(int $id, string $commentModule): false|array
    {
        $statusGroups = $this->ticketRepo->getStatusListGroupedByType(session('currentProject'));

        $results = $this->connection->table('zp_canvas_items')
            ->select([
                'zp_canvas_items.id',
                'zp_canvas_items.description',
                'zp_canvas_items.assumptions',
                'zp_canvas_items.data',
                'zp_canvas_items.conclusion',
                'zp_canvas_items.box',
                'zp_canvas_items.author',
                'zp_canvas_items.created',
                'zp_canvas_items.modified',
                'zp_canvas_items.canvasId',
                'zp_canvas_items.sortindex',
                'zp_canvas_items.status',
                'zp_canvas_items.relates',
                'zp_canvas_items.milestoneId',
                'zp_canvas_items.parent',
                'zp_canvas_items.title',
                'zp_canvas_items.tags',
                'zp_canvas_items.kpi',
                'zp_canvas_items.data1',
                'zp_canvas_items.data2',
                'zp_canvas_items.data3',
                'zp_canvas_items.data4',
                'zp_canvas_items.data5',
                'zp_canvas_items.startDate',
                'zp_canvas_items.endDate',
                'zp_canvas_items.setting',
                'zp_canvas_items.metricType',
                'zp_canvas_items.startValue',
                'zp_canvas_items.currentValue',
                'zp_canvas_items.endValue',
                'zp_canvas_items.impact',
                'zp_canvas_items.effort',
                'zp_canvas_items.probability',
                'zp_canvas_items.action',
                'zp_canvas_items.assignedTo',
                'zp_canvas_items.why_this_matters',
                'zp_canvas_items.starting_picture',
                't1.firstname as authorFirstname',
                't1.lastname as authorLastname',
                't1.profileId as authorProfileId',
                'milestone.headline as milestoneHeadline',
                'milestone.editTo as milestoneEditTo',
            ])
            ->selectRaw('COUNT(DISTINCT zp_comment.id) AS '.$this->dbHelper->wrapColumn('commentCount'))
            ->selectRaw('0 AS '.$this->dbHelper->wrapColumn('percentDone'))
            ->leftJoin('zp_user as t1', 'zp_canvas_items.author', '=', 't1.id')
            ->leftJoin('zp_tickets as milestone', function ($join): void {
                $join->on('zp_canvas_items.milestoneId', '=', $this->connection->raw($this->dbHelper->castAs($this->dbHelper->wrapColumn('milestone.id'), 'text')));
            })
            ->leftJoin('zp_comment', function ($join) use ($commentModule): void {
                $join->on('zp_canvas_items.id', '=', 'zp_comment.moduleId')
                    ->where('zp_comment.module', '=', $commentModule);
            })
            ->where('zp_canvas_items.canvasId', $id)
            ->groupBy(['zp_canvas_items.id', 'zp_canvas_items.box', 'zp_canvas_items.sortindex', 't1.firstname', 't1.lastname', 't1.profileId', 'milestone.headline', 'milestone.editTo'])
            ->orderBy('zp_canvas_items.box')
            ->orderBy('zp_canvas_items.sortindex')
            ->get();

        return array_map(fn ($item): array => (array) $item, $results->toArray());
    }

    /**
     * @param  int  $id  Canvas item ID
     */
    public function getSingleCanvasItem(int $id): mixed
    {
        // The milestone's progress goes by the statuses of its own project, which need not be the current one.
        $milestoneId = (int) $this->connection->table('zp_canvas_items')->where('id', $id)->value('milestoneId');
        $statusProjectId = (int) ($milestoneId > 0
            ? $this->connection->table('zp_tickets')->where('id', $milestoneId)->value('projectId')
            : 0) ?: (int) session('currentProject');
        $statusGroups = $this->ticketRepo->getStatusListGroupedByType($statusProjectId);

        $result = $this->connection->table('zp_canvas_items')
            ->select([
                'zp_canvas_items.id',
                'zp_canvas_items.title',
                'zp_canvas_items.description',
                'zp_canvas_items.assumptions',
                'zp_canvas_items.data',
                'zp_canvas_items.conclusion',
                'zp_canvas_items.box',
                'zp_canvas_items.author',
                'zp_canvas_items.created',
                'zp_canvas_items.modified',
                'zp_canvas_items.canvasId',
                'zp_canvas_items.sortindex',
                'zp_canvas_items.status',
                'zp_canvas_items.relates',
                'zp_canvas_items.milestoneId',
                'zp_canvas_items.kpi',
                'zp_canvas_items.data1',
                'zp_canvas_items.data2',
                'zp_canvas_items.data3',
                'zp_canvas_items.data4',
                'zp_canvas_items.data5',
                'zp_canvas_items.startDate',
                'zp_canvas_items.endDate',
                'zp_canvas_items.setting',
                'zp_canvas_items.metricType',
                'zp_canvas_items.startValue',
                'zp_canvas_items.currentValue',
                'zp_canvas_items.endValue',
                'zp_canvas_items.impact',
                'zp_canvas_items.effort',
                'zp_canvas_items.probability',
                'zp_canvas_items.action',
                'zp_canvas_items.assignedTo',
                'zp_canvas_items.parent',
                'zp_canvas_items.tags',
                'zp_canvas_items.why_this_matters',
                'zp_canvas_items.starting_picture',
                'board.title as boardTitle',
                'parentKPI.description as parentKPIDescription',
                'parentGoal.title as parentGoalDescription',
                't1.firstname as authorFirstname',
                't1.lastname as authorLastname',
                'milestone.headline as milestoneHeadline',
                'milestone.editTo as milestoneEditTo',
            ])
            ->selectRaw('COUNT('.$this->dbHelper->wrapColumn('progressTickets.id').') AS '.$this->dbHelper->wrapColumn('allTickets'))
            ->selectSub(function ($query) use ($statusGroups, $statusProjectId): void {
                $progressSubId = $this->dbHelper->wrapColumn('progressSub.id');
                $progressSubStatus = $this->dbHelper->wrapColumn('progressSub.status');
                $progressSubStorypoints = $this->dbHelper->wrapColumn('progressSub.storypoints');
                $query->from('zp_tickets as progressSub')
                    ->selectRaw('(
                        CASE WHEN
                          COUNT(DISTINCT '.$progressSubId.') > 0
                        THEN
                          ROUND(
                            (
                              SUM(CASE WHEN '.$progressSubStatus.' '.$statusGroups['DONE'].' THEN CASE WHEN '.$progressSubStorypoints.' = 0 THEN 3 ELSE '.$progressSubStorypoints.' END ELSE 0 END) /
                              SUM(CASE WHEN '.$progressSubStorypoints.' = 0 THEN 3 ELSE '.$progressSubStorypoints.' END)
                            ) *100)
                        ELSE
                          0
                        END)
                    ')
                    ->whereColumn(
                        $this->connection->raw($this->dbHelper->castAs($this->dbHelper->wrapColumn('progressSub.milestoneid'), 'text')),
                        '=',
                        'zp_canvas_items.milestoneId'
                    )
                    ->where('progressSub.type', '<>', 'milestone');
                $this->ticketRepo->onlyCountedTickets($query, $statusProjectId, 'progressSub.status');
            }, 'percentDone')
            ->leftJoin('zp_canvas_items as parentKPI', 'zp_canvas_items.kpi', '=', 'parentKPI.id')
            ->leftJoin('zp_canvas as board', 'board.id', '=', 'zp_canvas_items.canvasId')
            ->leftJoin('zp_canvas_items as parentGoal', 'zp_canvas_items.parent', '=', 'parentGoal.id')
            ->leftJoin('zp_tickets as progressTickets', function ($join): void {
                $join->on(
                    $this->connection->raw($this->dbHelper->castAs($this->dbHelper->wrapColumn('progressTickets.milestoneid'), 'text')),
                    '=',
                    'zp_canvas_items.milestoneId'
                )
                    ->where('progressTickets.type', '<>', 'milestone')
                    ->where('progressTickets.type', '<>', 'subtask');
            })
            ->leftJoin('zp_tickets as milestone', function ($join): void {
                $join->on('zp_canvas_items.milestoneId', '=', $this->connection->raw($this->dbHelper->castAs($this->dbHelper->wrapColumn('milestone.id'), 'text')));
            })
            ->leftJoin('zp_user as t1', 'zp_canvas_items.author', '=', 't1.id')
            ->where('zp_canvas_items.id', $id)
            ->groupBy([
                'zp_canvas_items.id',
                'board.title',
                'parentKPI.description',
                'parentGoal.title',
                't1.firstname',
                't1.lastname',
                'milestone.headline',
                'milestone.editTo',
            ])
            ->first();

        if ($result !== null && $result->id != null) {
            return (array) $result;
        } else {
            return false;
        }
    }

    /**
     * @param  array<string, mixed>  $values  Item values
     */
    public function addCanvasItem(array $values): false|string
    {
        // Null means empty for priority, target and current; MySQL would store '' as 0.
        $id = $this->connection->table('zp_canvas_items')->insertGetId([
            'description' => $values['description'] ?? '',
            'title' => $values['title'] ?? '',
            'assumptions' => $values['assumptions'] ?? '',
            'data' => $values['data'] ?? '',
            'conclusion' => $values['conclusion'] ?? '',
            'box' => $values['box'],
            'author' => $values['author'],
            'created' => dtHelper()->dbNow()->formatDateTimeForDb(),
            'modified' => dtHelper()->dbNow()->formatDateTimeForDb(),
            'canvasId' => $values['canvasId'],
            'status' => $values['status'] ?? '',
            'relates' => $values['relates'] ?? '',
            'milestoneId' => $values['milestoneId'] ?? '',
            'kpi' => $values['kpi'] ?? '',
            'data1' => $values['data1'] ?? '',
            'startDate' => $values['startDate'] ?? '',
            'endDate' => $values['endDate'] ?? '',
            'setting' => $values['setting'] ?? '',
            'metricType' => $values['metricType'] ?? '',
            'impact' => array_key_exists('impact', $values) ? $values['impact'] : '',
            'effort' => $values['effort'] ?? '',
            'probability' => $values['probability'] ?? '',
            'action' => $values['action'] ?? '',
            'assignedTo' => $values['assignedTo'] ?? '',
            'startValue' => $values['startValue'] ?? '',
            'currentValue' => array_key_exists('currentValue', $values) ? $values['currentValue'] : '',
            'endValue' => array_key_exists('endValue', $values) ? $values['endValue'] : '',
            'parent' => $values['parent'] ?? '',
            'tags' => $values['tags'] ?? '',
            'why_this_matters' => $values['why_this_matters'] ?? null,
            'starting_picture' => $values['starting_picture'] ?? null,
        ]);

        return (string) $id;
    }

    /**
     * Runs $work while holding the lock for creating one type of board in one project, so a title
     * check and the insert after it can't interleave with another create of the same type.
     *
     * @param  int  $projectId  Project ID
     * @param  string  $canvasType  Database type (e.g., "swotcanvas")
     * @param  callable(): mixed  $work  The check and insert
     * @return mixed What $work returns.
     *
     * @throws ValidationException When another create holds the lock for more than 5 seconds.
     */
    public function withBoardCreateLock(int $projectId, string $canvasType, callable $work): mixed
    {
        try {
            return Cache::lock('blueprints.create.'.$projectId.'.'.$canvasType, 10)->block(5, $work);
        } catch (LockTimeoutException $e) {
            $message = 'Someone is creating a board of this type in this project right now. Try again in a moment.';

            throw new ValidationException(['title' => [$message]], $message, $e);
        }
    }

    /**
     * Adds several canvas items in one transaction: all are saved or, on a database error, none.
     *
     * @param  list<array<string, mixed>>  $items  Item values as addCanvasItem() takes them
     * @return list<int> The new items' ids, in the order given.
     */
    public function addCanvasItems(array $items): array
    {
        return $this->connection->transaction(function () use ($items): array {
            $ids = [];
            foreach ($items as $values) {
                $ids[] = (int) $this->addCanvasItem($values);
            }

            return $ids;
        });
    }

    /**
     * @param  int  $id  Item ID
     */
    public function delCanvasItem(int $id): void
    {
        $this->connection->table('zp_canvas_items')
            ->where('id', $id)
            ->delete();
    }

    /**
     * @param  int|null  $projectId  Project ID
     * @param  string  $canvasType  Database type (e.g., "swotcanvas")
     */
    public function getNumberOfCanvasItems(?int $projectId, string $canvasType): mixed
    {
        $query = $this->connection->table('zp_canvas_items')
            ->selectRaw('COUNT(zp_canvas_items.id) AS '.$this->dbHelper->wrapColumn('canvasCount'))
            ->leftJoin('zp_canvas as canvasBoard', 'zp_canvas_items.canvasId', '=', 'canvasBoard.id')
            ->where('canvasBoard.type', $canvasType);

        if (! is_null($projectId)) {
            $query->where('canvasBoard.projectId', $projectId);
        }

        $result = $query->first();

        return $result->canvasCount ?? 0;
    }

    /**
     * @param  int|null  $projectId  Project ID
     * @param  string  $canvasType  Database type (e.g., "swotcanvas")
     */
    public function getNumberOfBoards(?int $projectId, string $canvasType): mixed
    {
        $query = $this->connection->table('zp_canvas')
            ->selectRaw('COUNT(zp_canvas.id) AS '.$this->dbHelper->wrapColumn('boardCount'))
            ->where('zp_canvas.type', $canvasType);

        if (! is_null($projectId)) {
            $query->where('zp_canvas.projectId', $projectId);
        }

        $result = $query->first();

        return $result->boardCount ?? 0;
    }

    /**
     * @param  int  $projectId  Project ID
     * @param  string  $canvasTitle  Canvas title
     * @param  string  $canvasType  Database type (e.g., "swotcanvas")
     */
    public function existCanvas(int $projectId, string $canvasTitle, string $canvasType): bool
    {
        $result = $this->connection->table('zp_canvas')
            ->selectRaw('COUNT(id) as '.$this->dbHelper->wrapColumn('nbCanvas'))
            ->where('projectId', $projectId)
            ->where('title', $canvasTitle)
            ->where('type', $canvasType)
            ->first();

        return isset($result->nbCanvas) && $result->nbCanvas > 0;
    }

    /**
     * Whether a board other than $canvasId has this title in the project.
     *
     * @param  int  $canvasId  The board to leave out
     * @param  int  $projectId  Project ID
     * @param  string  $title  Canvas title
     * @param  string  $canvasType  Database type (e.g., "swotcanvas")
     */
    public function otherBoardHasTitle(int $canvasId, int $projectId, string $title, string $canvasType): bool
    {
        return $this->connection->table('zp_canvas')
            ->where('projectId', $projectId)
            ->where('type', $canvasType)
            ->where('title', $title)
            ->where('id', '<>', $canvasId)
            ->exists();
    }

    /**
     * @param  int  $projectId  Project ID
     * @param  int  $canvasId  Source canvas ID
     * @param  int  $authorId  Author ID
     * @param  string  $canvasTitle  New canvas title
     * @param  string  $canvasType  Database type (e.g., "swotcanvas")
     * @return int New canvas ID
     */
    public function copyCanvas(int $projectId, int $canvasId, int $authorId, string $canvasTitle, string $canvasType): int
    {
        $values = ['title' => $canvasTitle, 'author' => $authorId, 'projectId' => $projectId];
        $newCanvasId = $this->addCanvas($values, $canvasType);

        $this->copyItems($canvasId, (int) $newCanvasId);

        return (int) $newCanvasId;
    }

    /**
     * @param  int  $canvasId  Target canvas ID
     * @param  int  $mergeId  Source canvas ID
     */
    public function mergeCanvas(int $canvasId, int $mergeId): bool
    {
        $this->connection->transaction(function () use ($canvasId, $mergeId): void {
            $this->copyItems($mergeId, $canvasId, $this->nextPosition($canvasId));
        });

        return true;
    }

    /**
     * Copy every item of a board to another board, in the order people see them. The copies start
     * without a milestone.
     *
     * @param  int  $fromCanvasId  Source canvas ID
     * @param  int  $toCanvasId  Target canvas ID
     * @param  int|null  $firstPosition  Number the copies from here; null keeps each item's own position
     */
    private function copyItems(int $fromCanvasId, int $toCanvasId, ?int $firstPosition = null): void
    {
        $now = $this->connection->raw($this->dbHelper->currentTimestamp());

        $copies = $this->itemsInOrder($fromCanvasId)
            ->get([
                'title', 'description', 'assumptions', 'data', 'conclusion', 'box', 'author',
                'status', 'relates', 'kpi', 'data1', 'startDate', 'endDate', 'setting', 'metricType',
                'impact', 'effort', 'probability', 'action', 'assignedTo', 'startValue',
                'currentValue', 'endValue', 'sortindex',
            ])
            ->map(fn (object $item, int $index): array => [
                ...(array) $item,
                'canvasId' => $toCanvasId,
                'milestoneId' => '',
                'created' => $now,
                'modified' => $now,
                'sortindex' => $firstPosition === null ? $item->sortindex : $firstPosition + $index,
            ]);

        foreach ($copies->chunk(100) as $chunk) {
            $this->connection->table('zp_canvas_items')->insert($chunk->values()->all());
        }
    }

    /**
     * The position after a board's last item. Items nobody has moved have none yet, and databases
     * disagree on whether those come first or last, so then every item gets its current place first.
     */
    private function nextPosition(int $canvasId): int
    {
        $items = $this->itemsInOrder($canvasId)->get(['id', 'sortindex']);

        if ($items->contains(fn (object $item): bool => $item->sortindex === null)) {
            foreach ($items as $index => $item) {
                $this->connection->table('zp_canvas_items')->where('id', $item->id)->update(['sortindex' => $index + 1]);
            }

            return $items->count() + 1;
        }

        return (int) $items->max('sortindex') + 1;
    }

    /**
     * A board's items in the order getCanvasItemsById() shows them.
     */
    private function itemsInOrder(int $canvasId): Builder
    {
        return $this->connection->table('zp_canvas_items')
            ->where('canvasId', $canvasId)
            ->orderBy('box')
            ->orderBy('sortindex')
            ->orderBy('id');
    }

    /**
     * @param  int  $projectId  Project ID
     * @param  array<int, string>  $boards  Board types to query
     * @return array<int, array<string, mixed>>|bool
     */
    public function getCanvasProgressCount(int $projectId, array $boards): array|bool
    {
        $query = $this->connection->table('zp_canvas')
            ->select([
                'zp_canvas.id as canvasId',
                'zp_canvas.type as canvasType',
                'zp_canvas_items.box',
            ])
            ->selectRaw('COUNT(zp_canvas_items.id) AS '.$this->dbHelper->wrapColumn('boxItems'))
            ->leftJoin('zp_canvas_items', 'zp_canvas.id', '=', 'zp_canvas_items.canvasId')
            ->where('projectId', $projectId);

        if (count($boards) > 0) {
            $query->whereIn('type', $boards);
        }

        $results = $query->groupBy(['zp_canvas.id', 'zp_canvas.type', 'zp_canvas_items.box'])
            ->orderBy('zp_canvas.title')
            ->orderBy('zp_canvas.created')
            ->get();

        return array_map(fn ($item): array => (array) $item, $results->toArray());
    }

    /**
     * @param  int  $projectId  Project ID
     * @param  array<int, string>  $boards  Board types to query
     * @return array<int, array<string, mixed>>
     */
    public function getLastUpdatedCanvas(int $projectId, array $boards): array
    {
        $query = $this->connection->table('zp_canvas')
            ->select([
                'zp_canvas.id as id',
                'zp_canvas.type as type',
                'zp_canvas.title as title',
            ])
            ->selectRaw('COALESCE(MAX(zp_canvas_items.modified), zp_canvas.created) AS modified')
            ->leftJoin('zp_canvas_items', 'zp_canvas.id', '=', 'zp_canvas_items.canvasId');

        if ($projectId > 0) {
            $query->where('projectId', $projectId);
        }

        if (count($boards) > 0) {
            $query->whereIn('type', $boards);
        }

        $results = $query->groupBy(['zp_canvas.id', 'zp_canvas.type', 'zp_canvas.title', 'zp_canvas.created'])
            ->orderByDesc('modified')
            ->get();

        return array_map(fn ($item): array => (array) $item, $results->toArray());
    }

    /**
     * @param  int  $projectId  Project ID
     * @return array<int, array<string, mixed>>
     */
    public function getTags(int $projectId): array
    {
        $results = $this->connection->table('zp_canvas_items')
            ->select('zp_canvas_items.tags')
            ->leftJoin('zp_canvas', 'zp_canvas.id', '=', 'zp_canvas_items.canvasId')
            ->where('zp_canvas.projectId', $projectId)
            ->get();

        return array_map(fn ($item): array => (array) $item, $results->toArray());
    }
}

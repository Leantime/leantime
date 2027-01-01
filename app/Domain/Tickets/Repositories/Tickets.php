<?php

namespace Leantime\Domain\Tickets\Repositories;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Leantime\Core\Db\DatabaseHelper;
use Leantime\Core\Db\Db as DbCore;
use Leantime\Core\Events\DispatchesEvents as EventhelperCore;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Core\Language as LanguageCore;
use Leantime\Core\Support\EntityRelationshipEnum;
use Leantime\Domain\Auth\Models\Roles;
use Leantime\Domain\Search\Models\SearchQuery;
use Leantime\Domain\Setting\Repositories\Setting as SettingRepository;
use Leantime\Domain\Tickets\Events\TicketStatusUpdated;
use Leantime\Domain\Users\Services\Users;

class Tickets
{
    use EventhelperCore;

    /** Length of zp_tickethistory.changeValue (varchar(150)); longer values are cut to fit. */
    public const HISTORY_VALUE_MAX_LENGTH = 150;

    /** The largest id an INT column holds. */
    private const MAX_ID = 2147483647;

    public ?object $result = null;

    public ?object $tickets = null;

    private DbCore $db;

    private ConnectionInterface $connection;

    private DatabaseHelper $dbHelper;

    public array $statusClasses = ['3' => 'label-info', '1' => 'label-important', '4' => 'label-warning', '2' => 'label-warning', '0' => 'label-success', '-1' => 'label-default'];

    public array $statusListSeed = [
        3 => [
            'name' => 'status.new',
            'class' => 'label-info',
            'statusType' => 'NEW',
            'kanbanCol' => true,
            'sortKey' => 1,
        ],
        1 => [
            'name' => 'status.blocked',
            'class' => 'label-important',
            'statusType' => 'INPROGRESS',
            'kanbanCol' => true,
            'sortKey' => 2,
        ],
        4 => [
            'name' => 'status.in_progress',
            'class' => 'label-warning',
            'statusType' => 'INPROGRESS',
            'kanbanCol' => true,
            'sortKey' => 3,
        ],
        2 => [
            'name' => 'status.waiting_for_approval',
            'class' => 'label-warning',
            'statusType' => 'INPROGRESS',
            'kanbanCol' => true,
            'sortKey' => 4,
        ],
        0 => [
            'name' => 'status.done',
            'class' => 'label-success',
            'statusType' => 'DONE',
            'kanbanCol' => true,
            'sortKey' => 5,
        ],
        -1 => [
            'name' => 'status.archived',
            'class' => 'label-default',
            'statusType' => 'DONE',
            'kanbanCol' => false,
            'sortKey' => 6,
        ],
    ];

    public array $priority = ['1' => 'Critical', '2' => 'High', '3' => 'Medium', '4' => 'Low', '5' => 'Lowest'];

    public array $efforts = ['0.5' => '< 2min', '1' => 'XS', '2' => 'S', '3' => 'M', '5' => 'L', '8' => 'XL', '13' => 'XXL'];

    public array $type = ['task', 'subtask', 'story', 'bug'];

    public array $typeIcons = ['story' => 'fa-book', 'task' => 'fa-check-square', 'subtask' => 'fa-diagram-successor', 'bug' => 'fa-bug', 'milestone' => 'fa-flag'];

    /**
     * @var bool
     */
    private int|bool $page = 0;

    /**
     * @var bool
     */
    public int|bool $rowsPerPage = 10;

    private string $limitSelect = '';

    public string $numPages = '';

    public string $sortBy = 'date';

    private LanguageCore $language;

    /**
     * __construct - get db connection
     */
    public function __construct(DbCore $db, LanguageCore $language, DatabaseHelper $dbHelper, private SettingRepository $settingsRepo)
    {
        $this->db = $db;
        $this->connection = $db->getConnection();
        $this->language = $language;
        $this->dbHelper = $dbHelper;
    }

    /**
     * @api
     * Get Ticket Status List
     *
     * @param  int|null  $projectId  The project; the one open in the app when null.
     * @param  bool  $fresh  Read the stored statuses, not the cache. Writers use this inside
     *                       withStatusLabelsLock(): a reader outside the lock can put an older
     *                       list back into the cache at any time.
     */
    public function getStateLabels($projectId = null, bool $fresh = false): array
    {
        // Read once: asking has() first reads the whole entry a second time, on every call.
        $cached = $fresh ? null : Cache::get('projectsettings.'.$projectId.'.ticketlabels');
        if ($cached !== null) {
            return self::withSafeLabelClasses((array) $cached);
        }

        if ($projectId == null) {
            $projectId = session('currentProject');
        }

        $result = $this->connection->table('zp_settings')
            ->select('value')
            ->where('key', 'projectsettings.'.$projectId.'.ticketlabels')
            ->first();

        $statusList = $this->readStateLabels($result === null ? null : (string) $result->value);

        Cache::put('projectsettings.'.$projectId.'.ticketlabels', $statusList, 3600);

        return $statusList;
    }

    /**
     * A project's statuses from its stored setting, without touching the cache.
     *
     * @param  string|null  $stored  The value of its ticketlabels setting; null when it has none.
     * @return array<int, array<string, mixed>>
     */
    public function readStateLabels(?string $stored): array
    {

        // Override the state values that are in the db
        if ($stored !== null) {

            $statusList = [];

            // Archive is required and protected.
            // Adding the original version back in case folks removed it
            $statusList[-1] = $this->statusListSeed[-1];

            foreach (safe_unserialize($stored, []) as $key => $status) {
                if (is_int($key)) {
                    // Backwards Compatibility with existing labels in db
                    // Prior to 2.1.9 labels were stored as <<statuskey>>:<<labelString>>
                    // Afterwards labelString was replaced with an array to include all different status attributes needed for custom status types
                    if (! is_array($status)) {
                        $statusList[$key] = $this->statusListSeed[$key];

                        if (is_array($statusList[$key]) && isset($statusList[$key]['name']) && $key !== -1) {
                            $statusList[$key]['name'] = $status;
                        }
                    } else {
                        $statusList[$key] = $status;
                    }
                }
            }
        } else {
            // If the values are not coming from the db, the project has the default set.
            $statusList = $this->getDefaultStateLabels();
        }

        // Sort by order number
        uasort($statusList, function ($a, $b): int {
            return $a['sortKey'] <=> $b['sortKey'];
        });

        // Label settings saved before class validation existed may hold arbitrary strings.
        return self::withSafeLabelClasses($statusList);
    }

    /**
     * The statuses a project has until someone changes them: the default set, named in the
     * person's language and in their order.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getDefaultStateLabels(): array
    {
        $statusList = $this->statusListSeed;
        foreach ($statusList as &$status) {
            $status['name'] = $this->language->__($status['name']);
        }
        unset($status);

        uasort($statusList, fn ($a, $b): int => $a['sortKey'] <=> $b['sortKey']);

        return self::withSafeLabelClasses($statusList);
    }

    /**
     * Stores a project's statuses, the list getStateLabels() reads, and drops the cached copy.
     * The one place they are written: adding a status, renaming one and the settings form all
     * come here, inside withStatusLabelsLock(). It writes through the settings repository, so the
     * settings cache that other readers use (duplicateProject() copies statuses from it) holds the
     * new list too, not an older one for up to an hour.
     *
     * @param  int  $projectId  The project.
     * @param  array<int, array<string, mixed>>  $labels  The whole list, keyed by status id.
     * @return bool Whether the settings repository stored it.
     */
    public function saveStateLabels(int $projectId, array $labels): bool
    {
        $saved = $this->settingsRepo->saveSetting('projectsettings.'.$projectId.'.ticketlabels', serialize($labels));

        Cache::forget('projectsettings.'.$projectId.'.ticketlabels');

        return $saved;
    }

    /**
     * Runs $work while holding the lock for one project's to-do statuses, so writers that change
     * them (adding, renaming, the project settings form) can't overwrite each other's changes.
     * Inside $work, read with getStateLabels($projectId, fresh: true): the cache can hold an
     * older list that a reader outside the lock put back.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     *
     * @throws ValidationException When another change to this project's statuses takes longer than a few seconds.
     */
    public function withStatusLabelsLock(int $projectId, callable $work): mixed
    {
        try {
            return Cache::lock('projectsettings.'.$projectId.'.ticketlabels.lock', 10)->block(5, function () use ($projectId, $work) {
                Cache::forget('projectsettings.'.$projectId.'.ticketlabels');

                return $work();
            });
        } catch (LockTimeoutException $e) {
            $message = 'Someone is changing this project\'s statuses right now. Try again in a moment.';

            throw new ValidationException(['projectId' => [$message]], $message, $e);
        }
    }

    /**
     * Whether the project has its own saved status list (Project settings), rather than the
     * default statuses. Read from the database, not the label cache.
     *
     * @param  int  $projectId  The project.
     */
    public function hasStoredStateLabels(int $projectId): bool
    {
        return $this->connection->table('zp_settings')
            ->where('key', 'projectsettings.'.$projectId.'.ticketlabels')
            ->exists();
    }

    /**
     * Whether a status label css class is safe to render: a plain label-* class.
     */
    public static function isValidLabelClass(mixed $labelClass): bool
    {
        return is_string($labelClass) && preg_match('/^label-[a-z0-9-]+$/', $labelClass) === 1;
    }

    /**
     * Replace any status label class that is not a plain label-* class with label-default.
     *
     * @param  array<int|string, mixed>  $statusList
     * @return array<int|string, mixed>
     */
    private static function withSafeLabelClasses(array $statusList): array
    {
        foreach ($statusList as $key => $status) {
            if (is_array($status) && isset($status['class']) && ! self::isValidLabelClass($status['class'])) {
                $statusList[$key]['class'] = 'label-default';
            }
        }

        return $statusList;
    }

    public function getStatusList(): mixed
    {
        return $this->statusListSeed;
    }

    /**
     * @return string[]
     */
    public function getStatusListGroupedByType($projectId): array
    {

        // Ignoring status type NONE by design
        $statusByType = [
            'DONE' => [],
            'INPROGRESS' => [],
            'NEW' => [],
        ];
        $states = $this->getStateLabels($projectId);

        foreach ($states as $key => $value) {
            $statusByType[self::progressStatusType($key, $value)][] = $key;
        }

        $doneQuery = 'IN('.implode(',', $statusByType['DONE']).')';
        $inProgressQuery = 'IN('.implode(',', $statusByType['INPROGRESS']).')';
        $newQuery = 'IN('.implode(',', $statusByType['NEW']).')';
        $openTodos = 'IN('.implode(',', array_merge($statusByType['NEW'], $statusByType['INPROGRESS'])).')';

        // IN(NULL) matches nothing. IN(FALSE) would match status 0, the default Done.
        if ($doneQuery === 'IN()') {
            $doneQuery = 'IN(NULL)';
        }
        if ($inProgressQuery === 'IN()') {
            $inProgressQuery = 'IN(NULL)';
        }
        if ($newQuery === 'IN()') {
            $newQuery = 'IN(NULL)';
        }
        if ($openTodos === 'IN()') {
            $openTodos = 'IN(NULL)';
        }

        $statusByTypeQuery = [
            'DONE' => $doneQuery,
            'INPROGRESS' => $inProgressQuery,
            'NEW' => $newQuery,
            'ALLOPEN' => $openTodos,
        ];

        return $statusByTypeQuery;
    }

    /**
     * The type a status counts as wherever open and done to-dos are told apart: its own type, but
     * archived is done also when its type is set to New or In progress. An archived status set to
     * "Not counted" stays NONE.
     *
     * @param  int|string  $statusId  The status id, -1 for archived.
     * @param  mixed  $label  The status, from getStateLabels().
     * @return string NEW, INPROGRESS, DONE, NONE, or '' for a status without a type.
     */
    public static function progressStatusType(int|string $statusId, mixed $label): string
    {
        $statusType = is_array($label) ? strtoupper((string) ($label['statusType'] ?? '')) : '';

        return (int) $statusId === -1 && in_array($statusType, ['NEW', 'INPROGRESS'], true) ? 'DONE' : $statusType;
    }

    /**
     * The ids of the statuses set to "Not counted" (status type NONE).
     *
     * To-dos in these statuses count neither as done nor in the total, everywhere progress is
     * worked out: projects, milestones, goals and reports. The archived status is only one of them
     * when its type is set to "Not counted"; otherwise archived to-dos count as done. A status that
     * was removed from the project is not "Not counted": its to-dos stay in the total.
     *
     * @param  array<int|string, mixed>  $statusLabels  A project's statuses, from getStateLabels().
     * @return int[]
     */
    public static function notCountedStatusIds(array $statusLabels): array
    {
        $ids = [];
        foreach ($statusLabels as $statusId => $label) {
            if (is_array($label) && strtoupper((string) ($label['statusType'] ?? '')) === 'NONE') {
                $ids[] = (int) $statusId;
            }
        }

        return $ids;
    }

    /**
     * Leaves the to-dos in a project's "Not counted" statuses out of a query: notCountedStatusIds()
     * for the progress totals that are worked out in the database.
     *
     * @param  \Illuminate\Database\Query\Builder  $query  A query on zp_tickets.
     * @param  int|string  $projectId  The project whose statuses apply.
     * @param  string  $statusColumn  The status column, with its table alias.
     */
    public function onlyCountedTickets($query, int|string $projectId, string $statusColumn = 'zp_tickets.status'): void
    {
        $notCounted = self::notCountedStatusIds($this->getStateLabels($projectId));
        if ($notCounted === []) {
            return;
        }

        // NOT IN never matches an empty status, and a to-do without one still counts.
        $query->where(function ($counted) use ($statusColumn, $notCounted): void {
            $counted->whereNotIn($statusColumn, $notCounted)
                ->orWhereNull($statusColumn);
        });
    }

    public function getStatusIdByName($statusLabel, $projectId): int|false
    {
        $statusList = $this->getStateLabels($projectId);

        foreach ($statusList as $key => $status) {
            if ($status['name'] == $statusLabel) {
                return $key;
            }
        }

        return false;
    }

    /**
     * Search filters that hold a comma separated list of values (users=2,3).
     */
    public const LIST_FILTERS = [
        'users', 'status', 'statusType', 'milestone', 'type', 'excludeType', 'priority',
        'tags', 'ids', 'projects', 'sprint', 'clients',
    ];

    /**
     * Turn list filters sent as an array (users[]=2&users[]=3) into the comma separated form
     * (users=2,3) the search reads, so both forms filter the same way. Array items that are not
     * plain values, and empty items, are dropped. Strings are left as they are, and each filter
     * still checks and casts its values where it is applied.
     *
     * @param  array  $searchCriteria  Search filters, e.g. request params.
     * @return array The same filters, with every list filter as a string.
     */
    public static function normalizeListFilters(array $searchCriteria): array
    {
        foreach (self::LIST_FILTERS as $filter) {
            if (! isset($searchCriteria[$filter]) || ! is_array($searchCriteria[$filter])) {
                continue;
            }

            $values = [];
            foreach ($searchCriteria[$filter] as $value) {
                if (is_scalar($value) && trim((string) $value) !== '') {
                    $values[] = trim((string) $value);
                }
            }

            $searchCriteria[$filter] = implode(',', $values);
        }

        return $searchCriteria;
    }

    /**
     * Resolve the set of project ids a search applies to. A multi-project `projects`
     * criterion (program cross-project views) wins over the single `currentProject`.
     *
     * @return int[]
     */
    private function resolveScopedProjectIds(array $searchCriteria): array
    {
        if (isset($searchCriteria['projects']) && $searchCriteria['projects'] != '') {
            return array_values(array_filter(
                array_map(intval(...), explode(',', (string) $searchCriteria['projects'])),
                static fn (int $id): bool => $id > 0
            ));
        }

        if (isset($searchCriteria['currentProject']) && $searchCriteria['currentProject'] != '') {
            return [(int) $searchCriteria['currentProject']];
        }

        return [];
    }

    /**
     * Only what a calendar shows between two UTC times (null: no limit): to-dos that are due then,
     * and to-dos whose planned time touches it. Archived to-dos are on no calendar.
     *
     * @param  \Illuminate\Database\Query\Builder  $query  The zp_tickets query.
     * @param  string|null  $from  Start, as stored in the database.
     * @param  string|null  $until  End, as stored in the database.
     */
    private function applyCalendarFilter($query, ?string $from, ?string $until): void
    {
        // Later than the legacy "no date" values ('0000-00-00 …' and '1969-12-31 …').
        $anyDate = '1969-12-31 00:00:01';

        $query->where('zp_tickets.status', '<>', -1)
            ->where(function ($dates) use ($from, $until, $anyDate): void {
                $dates->where(function ($due) use ($from, $until, $anyDate): void {
                    $due->where('zp_tickets.dateToFinish', '>=', $from ?? $anyDate)
                        ->when($until !== null, fn ($q) => $q->where('zp_tickets.dateToFinish', '<=', $until));
                })->orWhere(function ($planned) use ($from, $until, $anyDate): void {
                    // A plan without an end is a single moment.
                    $planned->where('zp_tickets.editFrom', '>=', $anyDate)
                        ->when($from !== null, fn ($q) => $q->where(fn ($ends) => $ends
                            ->where('zp_tickets.editFrom', '>=', $from)
                            ->orWhere('zp_tickets.editTo', '>=', $from)))
                        ->when($until !== null, fn ($q) => $q->where('zp_tickets.editFrom', '<=', $until));
                });
            });
    }

    /**
     * Limit a ticket query to projects the user may see: assigned projects, projects open to
     * everyone, projects open to the user's client, or every project for manager+ (role that sees all projects).
     *
     * The query must already join zp_projects and the requesting user as "requestor".
     *
     * @param  \Illuminate\Database\Query\Builder  $query  The zp_tickets query.
     * @param  mixed  $userId  The session user id.
     * @param  mixed  $clientId  The session user's client id.
     */
    private function applyProjectAccessScope($query, mixed $userId, mixed $clientId): void
    {
        $query->leftJoin('zp_relationuserproject as rup', function ($join) use ($userId): void {
            $join->on('zp_tickets.projectId', '=', 'rup.projectId')
                ->where('rup.userId', '=', $userId);
        })
            ->where(function ($q) use ($clientId): void {
                $q->whereNotNull('rup.projectId')
                    ->orWhere('zp_projects.psettings', 'all')
                    ->orWhere(function ($q2) use ($clientId): void {
                        $q2->where('zp_projects.psettings', 'clients')
                            ->where('zp_projects.clientId', $clientId);
                    })
                    ->orWhereIn('requestor.role', Roles::keysThatSeeAllProjects());
            });
    }

    /**
     * Base query for the compact status summary (#3703): non-milestone tickets, archived ones
     * included, the session user can access, optionally limited to one project, changed since a time, and
     * without subtasks. Closed projects are skipped unless a project is given explicitly.
     *
     * @param  int|null  $projectId  One project, or null for all accessible projects.
     * @param  string  $modifiedAfter  UTC database datetime, or '' for no limit.
     * @param  bool  $includeSubtasks  Whether subtasks are included.
     * @return \Illuminate\Database\Query\Builder
     */
    private function statusSummaryBaseQuery(?int $projectId, string $modifiedAfter, bool $includeSubtasks)
    {
        $requestorId = session()->exists('userdata') ? session('userdata.id') : -1;

        $query = $this->connection->table('zp_tickets')
            ->leftJoin('zp_projects', 'zp_tickets.projectId', '=', 'zp_projects.id')
            ->leftJoin('zp_user as requestor', function ($join) use ($requestorId): void {
                $join->on('requestor.id', '=', $this->connection->raw((int) $requestorId));
            });

        $this->applyProjectAccessScope($query, session('userdata.id') ?? '-1', session('userdata.clientId') ?? '-1');

        $query->where('zp_tickets.type', '<>', 'milestone');

        if (! $includeSubtasks) {
            $query->where('zp_tickets.type', '<>', 'subtask');
        }

        if ($projectId !== null) {
            $query->where('zp_tickets.projectId', $projectId);
        } else {
            $query->where(function ($q): void {
                $q->where('zp_projects.state', '<>', -1)
                    ->orWhereNull('zp_projects.state');
            });
        }

        if ($modifiedAfter !== '') {
            $lastChangedSql = 'COALESCE('.$this->dbHelper->wrapColumn('zp_tickets.modified').', '.$this->dbHelper->wrapColumn('zp_tickets.date').')';
            $query->whereRaw($lastChangedSql.' >= ?', [$modifiedAfter]);
        }

        return $query;
    }

    /**
     * Ticket counts grouped by project and status for the status summary (#3703).
     *
     * @param  int|null  $projectId  One project, or null for all accessible projects.
     * @param  string  $modifiedAfter  UTC database datetime, or '' for no limit.
     * @param  bool  $includeSubtasks  Whether subtasks are counted.
     * @return array<int, array{projectId: int, status: int|null, count: int}> status is null for to-dos without one.
     */
    public function countTicketsByProjectAndStatus(?int $projectId, string $modifiedAfter, bool $includeSubtasks): array
    {
        $rows = $this->statusSummaryBaseQuery($projectId, $modifiedAfter, $includeSubtasks)
            ->select('zp_tickets.projectId', 'zp_tickets.status')
            ->selectRaw('COUNT(DISTINCT zp_tickets.id) AS '.$this->dbHelper->wrapColumn('ticketCount'))
            ->groupBy('zp_tickets.projectId', 'zp_tickets.status')
            ->get();

        return $rows->map(fn ($row): array => [
            'projectId' => (int) $row->projectId,
            'status' => $row->status === null ? null : (int) $row->status,
            'count' => (int) $row->ticketCount,
        ])->all();
    }

    /**
     * The most recently changed tickets of the given status types, as slim rows (#3703).
     *
     * @param  int|null  $projectId  One project, or null for all accessible projects.
     * @param  string  $modifiedAfter  UTC database datetime, or '' for no limit.
     * @param  bool  $includeSubtasks  Whether subtasks are included.
     * @param  string  $statusTypes  Comma-separated NEW, INPROGRESS, DONE, NOT_DONE.
     * @param  int  $limit  Maximum rows returned.
     * @return array{rows: array<int, array<string, mixed>>, total: int}
     */
    public function getActiveTicketSummaries(?int $projectId, string $modifiedAfter, bool $includeSubtasks, string $statusTypes, int $limit): array
    {
        // Archived to-dos are in the counts, as done, but never in the list.
        $query = $this->statusSummaryBaseQuery($projectId, $modifiedAfter, $includeSubtasks)
            ->where('zp_tickets.status', '<>', -1);
        $this->applyStatusTypeFilter($query, $projectId !== null ? [$projectId] : [], $statusTypes);

        $total = (int) (clone $query)->distinct()->count('zp_tickets.id');

        $lastChangedSql = 'COALESCE('.$this->dbHelper->wrapColumn('zp_tickets.modified').', '.$this->dbHelper->wrapColumn('zp_tickets.date').')';
        $commentCountSql = '(SELECT COUNT(*) FROM zp_comment WHERE zp_comment.module = ? AND '.$this->dbHelper->wrapColumn('zp_comment.moduleId').' = zp_tickets.id)';

        $rows = $query
            ->select([
                'zp_tickets.id',
                'zp_tickets.headline',
                'zp_tickets.type',
                'zp_tickets.projectId',
                'zp_projects.name as projectName',
                'zp_tickets.status',
                'zp_tickets.editorId',
                'zp_tickets.dependingTicketId',
                'zp_tickets.milestoneid',
                'zp_tickets.dateToFinish',
            ])
            ->selectRaw($lastChangedSql.' AS '.$this->dbHelper->wrapColumn('lastModified'))
            ->selectRaw($commentCountSql.' AS '.$this->dbHelper->wrapColumn('commentCount'), ['ticket'])
            ->orderByRaw($lastChangedSql.' DESC')
            ->orderByDesc('zp_tickets.id')
            ->limit($limit)
            ->get();

        return [
            'rows' => array_map(fn ($row): array => (array) $row, $rows->all()),
            'total' => $total,
        ];
    }

    /**
     * Restrict a ticket query to the status types requested, per project.
     *
     * Every project in scope contributes "(projectId = p AND status IN (keys of p with that
     * type))". Without an explicit project scope the projects are taken from the query itself
     * (i.e. the projects the caller can see that have matching tickets).
     *
     * @param  \Illuminate\Database\Query\Builder  $query  The ticket query (access scope already applied).
     * @param  int[]  $scopedProjectIds  Explicit project scope, or [] for "all visible projects".
     * @param  string  $statusTypes  Comma-separated NEW, INPROGRESS, DONE and/or NOT_DONE.
     */
    private function applyStatusTypeFilter($query, array $scopedProjectIds, string $statusTypes): void
    {
        $wantedTypes = array_values(array_filter(array_map(
            fn (string $type): string => strtoupper(str_replace([' ', '_', '-'], '', trim($type))),
            explode(',', $statusTypes)
        )));
        $includeNotDone = in_array('NOTDONE', $wantedTypes, true);

        $projectIds = $scopedProjectIds;
        if ($projectIds === []) {
            $projectIds = (clone $query)
                ->select('zp_tickets.projectId')
                ->distinct()
                ->pluck('projectId')
                ->map(fn ($projectId): int => (int) $projectId)
                ->all();
        }

        $statusKeysByProject = [];
        foreach ($projectIds as $projectId) {
            foreach ($this->getStateLabels($projectId) as $statusKey => $label) {
                $statusType = self::progressStatusType($statusKey, $label);
                // Archived to-dos are never open, whatever type the archived status is set to.
                $matches = in_array($statusType, $wantedTypes, true)
                    || ($includeNotDone && $statusType !== 'DONE' && (int) $statusKey !== -1);

                if ($matches) {
                    $statusKeysByProject[$projectId][] = (int) $statusKey;
                }
            }
        }

        if ($statusKeysByProject === []) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where(function ($statusQuery) use ($statusKeysByProject): void {
            foreach ($statusKeysByProject as $projectId => $statusKeys) {
                $statusQuery->orWhere(function ($projectQuery) use ($projectId, $statusKeys): void {
                    $projectQuery->where('zp_tickets.projectId', $projectId)
                        ->whereIn('zp_tickets.status', $statusKeys);
                });
            }
        });
    }

    /**
     * getAll - get all Tickets, depending on userrole
     *
     * @throws BindingResolutionException
     */
    public function getAll(int $limit = 9999): false|array
    {

        $id = session('userdata.id');

        $values = $this->getUsersTickets($id, $limit);

        return $values;
    }

    /**
     * @throws BindingResolutionException
     */
    public function getUsersTickets($id, $limit): false|array
    {
        $users = app()->make(Users::class);
        $user = $users->getUser($id);

        $query = $this->connection->table('zp_tickets as ticket')
            ->select([
                'ticket.id',
                'ticket.headline',
                'ticket.type',
                'ticket.description',
                'ticket.date',
                'ticket.dateToFinish',
                'ticket.projectId',
                'ticket.priority',
                'ticket.status',
                'project.name as projectName',
                'client.name as clientName',
                't1.id as authorId',
                't1.firstname as authorFirstname',
                't1.lastname as authorLastname',
                't2.id as editorId',
                't2.firstname as editorFirstname',
                't2.lastname as editorLastname',
            ])
            ->leftJoin('zp_projects as project', 'ticket.projectId', '=', 'project.id')
            ->leftJoin('zp_clients as client', 'project.clientId', '=', 'client.id')
            ->leftJoin('zp_user as t1', 'ticket.userId', '=', 't1.id')
            ->leftJoin('zp_user as t2', function ($join): void {
                $join->on('ticket.editorId', '=', $this->connection->raw($this->dbHelper->castAs($this->dbHelper->wrapColumn('t2.id'), 'text')));
            })
            ->where('ticket.type', '<>', 'milestone')
            ->orderByDesc('ticket.id');

        $this->onlyProjectsOfUser($query, $id, $user['clientId'] ?? '');

        if ($limit > -1) {
            $query->limit($limit);
        }

        $results = $query->get();

        return array_map(fn ($item): array => (array) $item, $results->toArray());
    }

    /**
     * Limits a query on zp_tickets "ticket" and zp_projects "project" to a person's own projects,
     * projects open to everyone, and projects open to their client.
     */
    private function onlyProjectsOfUser(Builder $query, mixed $userId, mixed $clientId): void
    {
        $query->where(function ($q) use ($userId, $clientId): void {
            $q->whereIn('ticket.projectId', function ($subquery) use ($userId): void {
                $subquery->select('projectId')
                    ->from('zp_relationuserproject')
                    ->where('zp_relationuserproject.userId', $userId);
            })
                ->orWhere('project.psettings', 'all')
                ->orWhere(function ($q2) use ($clientId): void {
                    $q2->where('project.psettings', 'clients')
                        ->where('project.clientId', $clientId);
                });
        });
    }

    /**
     * Id, title and project of the to-dos getUsersTickets() returns, newest first: just enough to
     * offer them in a list.
     *
     * @param  int  $projectId  One project, or 0 for all of them.
     * @param  string  $term  Part of the title or the id, '' for every to-do.
     * @param  int[]  $without  To-dos to leave out.
     * @return array<int, object{id: int, headline: string, projectId: int}>
     */
    public function getUsersTicketChoices(int $userId, int $projectId, string $term, int $limit, array $without = []): array
    {
        $user = app()->make(Users::class)->getUser($userId);

        $query = $this->connection->table('zp_tickets as ticket')
            ->select(['ticket.id', 'ticket.headline', 'ticket.projectId'])
            ->leftJoin('zp_projects as project', 'ticket.projectId', '=', 'project.id')
            ->where('ticket.type', '<>', 'milestone')
            ->limit($limit);

        $this->onlyProjectsOfUser($query, $userId, $user['clientId'] ?? '');

        if ($projectId > 0) {
            $query->where('ticket.projectId', $projectId);
        }

        if ($without !== []) {
            $query->whereNotIn('ticket.id', $without);
        }

        $this->onlyMatching($query, $term, 'ticket.headline', 'ticket.id');

        return $query->orderByDesc('ticket.id')->get()->all();
    }

    /**
     * Id, title and project of the to-dos and milestones the signed-in person can see, newest first.
     * Same rows as getAllBySearchCriteria() without filters: nothing archived, no closed projects.
     *
     * @param  int  $projectId  One project, or 0 for all of them.
     * @param  string  $term  Part of the title or the id, '' for everything.
     * @param  int  $only  Just this one, also when it is archived or its project is closed. 0 for all.
     * @param  int  $clientId  The projects of one client, or 0 for all of them.
     * @return array<int, object{id: int, headline: string, projectId: int}>
     */
    public function getVisibleTicketChoices(int $projectId, string $term, int $limit, int $only = 0, int $clientId = 0): array
    {
        $query = $this->connection->table('zp_tickets')
            ->select(['zp_tickets.id', 'zp_tickets.headline', 'zp_tickets.projectId'])
            ->leftJoin('zp_projects', 'zp_tickets.projectId', '=', 'zp_projects.id')
            ->leftJoin('zp_user as requestor', function ($join): void {
                $join->on('requestor.id', '=', $this->connection->raw((int) (session('userdata.id') ?? -1)));
            })
            // Some people are assigned to a project twice.
            ->groupBy(['zp_tickets.id', 'zp_tickets.headline', 'zp_tickets.projectId', 'zp_tickets.date'])
            ->limit($limit);

        $this->applyProjectAccessScope($query, session('userdata.id') ?? '-1', session('userdata.clientId') ?? '-1');

        if ($only > 0) {
            return $query->where('zp_tickets.id', $only)->get()->all();
        }

        $query->where('zp_tickets.status', '<>', -1)
            ->where(function ($q): void {
                $q->where('zp_projects.state', '<>', -1)
                    ->orWhereNull('zp_projects.state');
            });

        if ($projectId > 0) {
            $query->where('zp_tickets.projectId', $projectId);
        }

        if ($clientId > 0) {
            $query->where('zp_projects.clientId', $clientId);
        }

        $this->onlyMatching($query, $term, 'zp_tickets.headline', 'zp_tickets.id');

        return $query->orderByDesc('zp_tickets.date')->orderByDesc('zp_tickets.id')->get()->all();
    }

    /**
     * Limits a query to rows whose title contains the term, or whose id is the term. Exact matches
     * come first: a long list shows only some of the rows, and there is nothing more to type.
     */
    private function onlyMatching(Builder $query, string $term, string $headline, string $id): void
    {
        $term = trim($term);
        if ($term === '') {
            return;
        }

        $titleIsLike = $this->dbHelper->wrapColumn($headline).' '.$this->dbHelper->likeOperator().' ?'.$this->dbHelper->likeEscapeClause();
        $title = SearchQuery::escapeLike($term);
        // PostgreSQL refuses to compare a number that doesn't fit the column.
        $number = (int) filter_var($term, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => self::MAX_ID]]);

        $query->where(function ($q) use ($titleIsLike, $title, $id, $number): void {
            $q->whereRaw($titleIsLike, ['%'.$title.'%']);
            if ($number > 0) {
                $q->orWhere($id, $number);
            }
        })
            ->orderByRaw('CASE WHEN '.$titleIsLike.' OR '.$this->dbHelper->wrapColumn($id).' = ? THEN 0 ELSE 1 END', [$title, $number]);
    }

    /**
     * Applies the ORDER BY for a getAllBySearchCriteria() sort key. Unknown keys add no order.
     *
     * @param  Builder  $query  The ticket query.
     * @param  string  $sort  One of standard, kanbansort, duedate, priority, date, effort, title.
     */
    private function applySearchSort(Builder $query, string $sort): void
    {
        if ($sort === 'standard') {
            $query->orderBy('zp_tickets.sortindex', 'ASC')
                ->orderByDesc('zp_tickets.id');
        } elseif ($sort === 'kanbansort') {
            $query->orderBy('zp_tickets.kanbanSortIndex', 'ASC')
                ->orderByDesc('zp_tickets.id');
        } elseif ($sort === 'duedate') {
            // Soonest first; no due date goes last. "No date" is NULL or one of the legacy
            // sentinels (0000-00-00 00:00:00, 1969-12-31 00:00:00) — both sort before 1970-01-02,
            // and comparing against that literal is valid on MySQL, PostgreSQL and SQL Server.
            $dueDateColumn = $this->dbHelper->wrapColumn('zp_tickets.dateToFinish');
            $query->orderByRaw('(CASE WHEN '.$dueDateColumn.' IS NULL OR '.$dueDateColumn." < '1970-01-02' THEN 1 ELSE 0 END)")
                ->orderBy('zp_tickets.dateToFinish', 'ASC')
                ->orderBy('zp_tickets.sortindex', 'ASC')
                ->orderByDesc('zp_tickets.id');
        } elseif ($sort === 'priority') {
            // Highest priority (1) first; tickets without a priority go last, not first.
            $priorityColumn = $this->dbHelper->wrapColumn('zp_tickets.priority');
            $query->orderByRaw('(CASE WHEN '.$priorityColumn.' IS NULL OR '.$priorityColumn." = '' OR ".$priorityColumn." = '0' THEN 1 ELSE 0 END)")
                ->orderBy('zp_tickets.priority', 'ASC')
                ->orderBy('zp_tickets.dateToFinish', 'ASC')
                ->orderBy('zp_tickets.sortindex', 'ASC')
                ->orderByDesc('zp_tickets.id');
        } elseif ($sort === 'date') {
            $query->orderByDesc('zp_tickets.date')
                ->orderBy('zp_tickets.sortindex', 'ASC')
                ->orderByDesc('zp_tickets.id');
        } elseif ($sort === 'effort') {
            // Largest effort first; tickets without an estimate go last.
            $effortColumn = $this->dbHelper->wrapColumn('zp_tickets.storypoints');
            $query->orderByRaw('(CASE WHEN '.$effortColumn.' IS NULL OR '.$effortColumn.' <= 0 THEN 1 ELSE 0 END)')
                ->orderByDesc('zp_tickets.storypoints')
                ->orderBy('zp_tickets.kanbanSortIndex', 'ASC')
                ->orderByDesc('zp_tickets.id');
        } elseif ($sort === 'title') {
            $query->orderBy('zp_tickets.headline', 'ASC')
                ->orderByDesc('zp_tickets.id');
        }
    }

    /**
     * getAllBySearchCriteria - get Tickets by search criteria array
     *
     * The project-access scope (which projects' tickets the result may contain) is the session
     * user/client. Search criteria can arrive from JSON-RPC, so a caller-supplied
     * currentUser/currentClient in $searchCriteria never widens it.
     *
     * $scopeUserId/$scopeClientId replace the session user/client for in-process callers that
     * have already authenticated a user WITHOUT a session, e.g. the hash-authenticated iCal
     * feed (#4018). Repositories are not reachable over JSON-RPC, so these can't be spoofed by
     * a request; never pass request input to them.
     *
     * @param  array  $searchCriteria  Filters (currentProject, projects, users, status, type, ...)
     * @param  string  $sort  One of standard, kanbansort, duedate, priority, date, effort, title.
     * @param  int|null  $limit  Maximum number of rows, null for all
     * @param  bool  $includeCounts  Include comment/file/subtask counts
     * @param  int|null  $offset  Rows to skip (only with a limit)
     * @param  int|null  $scopeUserId  Access-scope user instead of the session user
     * @param  int|null  $scopeClientId  Access-scope client instead of the session client
     */
    public function getAllBySearchCriteria(array $searchCriteria, string $sort = 'standard', ?int $limit = null, $includeCounts = true, ?int $offset = null, ?int $scopeUserId = null, ?int $scopeClientId = null): bool|array
    {
        $searchCriteria = self::normalizeListFilters($searchCriteria);

        $requestorId = session()->exists('userdata') ? session('userdata.id') : -1;
        $userId = session('userdata.id') ?? '-1';
        $clientId = session('userdata.clientId') ?? '-1';

        if ($scopeUserId !== null) {
            $requestorId = $scopeUserId;
            $userId = $scopeUserId;
            $clientId = $scopeClientId ?? '-1';
        }

        $query = $this->connection->table('zp_tickets')
            ->select([
                'zp_tickets.id',
                'zp_tickets.headline',
                'zp_tickets.description',
                'zp_tickets.date',
                'zp_tickets.sprint',
                'zp_tickets.storypoints',
                'zp_tickets.sortindex',
                'zp_tickets.dateToFinish',
                'zp_tickets.projectId',
                'zp_tickets.priority',
                'zp_tickets.status',
                'zp_tickets.tags',
                'zp_tickets.editorId',
                'zp_tickets.dependingTicketId',
                'zp_tickets.milestoneid',
                'zp_tickets.planHours',
                'zp_tickets.editFrom',
                'zp_tickets.editTo',
                'zp_tickets.hourRemaining',
                'zp_sprints.name as sprintName',
                'zp_projects.name as projectName',
                'zp_clients.name as clientName',
                'zp_clients.id as clientId',
                't1.id as authorId',
                't1.lastname as authorLastname',
                't1.firstname as authorFirstname',
                't1.profileId as authorProfileId',
                't2.firstname as editorFirstname',
                't2.lastname as editorLastname',
                't2.profileId as editorProfileId',
                'milestone.headline as milestoneHeadline',
                'parent.headline as parentHeadline',
                'zp_tickets.modified',
            ])
            ->selectRaw("CASE WHEN zp_tickets.type <> '' THEN zp_tickets.type ELSE 'task' END AS type")
            ->selectRaw('CASE WHEN ('.$this->dbHelper->wrapColumn('milestone.tags').' IS NULL OR '.$this->dbHelper->wrapColumn('milestone.tags')." = '') THEN 'var(--grey)' ELSE ".$this->dbHelper->wrapColumn('milestone.tags').' END AS '.$this->dbHelper->wrapColumn('milestoneColor'))
            // Filled in by withHoursAndCounts() for the rows that come back.
            ->selectRaw('0 AS '.$this->dbHelper->wrapColumn('bookedHours'))
            ->selectRaw('0 AS '.$this->dbHelper->wrapColumn('commentCount'))
            ->selectRaw('0 AS '.$this->dbHelper->wrapColumn('fileCount'))
            ->selectRaw('0 AS '.$this->dbHelper->wrapColumn('subtaskCount'));

        $query->leftJoin('zp_projects', 'zp_tickets.projectId', '=', 'zp_projects.id')
            ->leftJoin('zp_clients', 'zp_projects.clientId', '=', 'zp_clients.id')
            ->leftJoin('zp_user as t1', 'zp_tickets.userId', '=', 't1.id')
            ->leftJoin('zp_user as t2', function ($join): void {
                $join->on('zp_tickets.editorId', '=', $this->connection->raw($this->dbHelper->castAs($this->dbHelper->wrapColumn('t2.id'), 'text')));
            })
            ->leftJoin('zp_user as requestor', function ($join) use ($requestorId): void {
                $join->on('requestor.id', '=', $this->connection->raw((int) $requestorId));
            })
            ->leftJoin('zp_sprints', 'zp_tickets.sprint', '=', 'zp_sprints.id')
            ->leftJoin('zp_tickets as milestone', function ($join): void {
                $join->on('zp_tickets.milestoneid', '=', 'milestone.id')
                    ->where('zp_tickets.milestoneid', '>', 0)
                    ->where('milestone.type', '=', 'milestone');
            })
            ->leftJoin('zp_tickets as parent', 'zp_tickets.dependingTicketId', '=', 'parent.id');

        $this->applyProjectAccessScope($query, $userId, $clientId);

        // Apply search criteria filters
        if (isset($searchCriteria['dateFrom']) && $searchCriteria['dateFrom'] != '') {
            $query->where('zp_tickets.date', '>', $searchCriteria['dateFrom']);
        }

        if (isset($searchCriteria['dateTo']) && $searchCriteria['dateTo'] != '') {
            $query->where('zp_tickets.date', '<', $searchCriteria['dateTo']);
        }

        if (isset($searchCriteria['excludeType']) && $searchCriteria['excludeType'] != '') {
            // A NULL or empty type is a task, as the select above reads it: <> alone would drop
            // those rows when excluding milestones, and keep them when excluding tasks.
            $query->whereRaw(
                'COALESCE(NULLIF('.$this->dbHelper->wrapColumn('zp_tickets.type').", ''), 'task') <> ?",
                [$searchCriteria['excludeType']]
            );
        }

        // A multi-project filter (program cross-project views) takes precedence over the
        // single currentProject filter. In program context currentProject is the program
        // id, which owns no tickets, so we must not AND the two together.
        $scopedProjectIds = $this->resolveScopedProjectIds($searchCriteria);
        if (isset($searchCriteria['projects']) && $searchCriteria['projects'] != '') {
            if ($scopedProjectIds !== []) {
                $query->whereIn('zp_tickets.projectId', $scopedProjectIds);
            } else {
                // A projects filter was requested but resolved to no valid ids — match nothing
                // rather than silently dropping the project scope (which would leak every
                // accessible ticket across all projects).
                $query->whereRaw('1 = 0');
            }
        } elseif (isset($searchCriteria['currentProject']) && $searchCriteria['currentProject'] != '') {
            $query->where('zp_tickets.projectId', $searchCriteria['currentProject']);
        } else {
            // No explicit project scope (My Work / cross-project aggregation): hide tickets from
            // closed projects to reduce clutter. When the user has explicitly scoped to a project
            // or program above, that scope wins and its tickets show regardless of closed state, so
            // a closed project stays fully browsable when opened directly (#3626).
            $query->where(function ($q): void {
                $q->where('zp_projects.state', '<>', -1)
                    ->orWhereNull('zp_projects.state');
            });
        }

        if (isset($searchCriteria['users']) && $searchCriteria['users'] != '') {
            $userIds = explode(',', $searchCriteria['users']);
            $query->where(function ($q) use ($userIds): void {
                $q->whereIn('zp_tickets.editorId', $userIds)
                    ->orWhereExists(function ($subquery) use ($userIds): void {
                        $subquery->selectRaw('1')
                            ->from('zp_entity_relationship')
                            ->whereColumn('zp_entity_relationship.entityA', 'zp_tickets.id')
                            ->where('zp_entity_relationship.entityAType', 'Ticket')
                            ->where('zp_entity_relationship.entityBType', 'User')
                            ->where('zp_entity_relationship.relationship', EntityRelationshipEnum::Collaborator->value)
                            ->whereIn('zp_entity_relationship.entityB', $userIds);
                    });
            });
        }

        // Comma-separated ticket ids (callers load a known set in one query).
        if (isset($searchCriteria['ids']) && $searchCriteria['ids'] !== '') {
            $query->whereIn('zp_tickets.id', array_map(intval(...), explode(',', (string) $searchCriteria['ids'])));
        }

        if (isset($searchCriteria['milestone']) && $searchCriteria['milestone'] != '') {
            $milestoneIds = explode(',', $searchCriteria['milestone']);

            // A milestone id of "0" is the "Not assigned to a milestone" filter
            // option (#3252). Unassigned tickets store milestoneid as NULL or 0,
            // so match both, while still honoring any real milestone ids selected
            // alongside it.
            $includeUnassigned = in_array('0', $milestoneIds, true);
            $realMilestoneIds = array_values(array_filter($milestoneIds, fn (string $id): bool => $id !== '0' && $id !== ''));

            $query->where(function ($q) use ($realMilestoneIds, $includeUnassigned): void {
                if ($realMilestoneIds !== []) {
                    $q->whereIn('zp_tickets.milestoneid', $realMilestoneIds);
                }

                if ($includeUnassigned) {
                    $q->orWhereNull('zp_tickets.milestoneid')
                        ->orWhere('zp_tickets.milestoneid', 0);
                }
            });
        }

        if (isset($searchCriteria['status']) && $searchCriteria['status'] == 'all') {
            // No filter
        } elseif (isset($searchCriteria['status']) && $searchCriteria['status'] != '') {
            $statusArray = explode(',', $searchCriteria['status']);

            // "not_done" / "done" go through each project's own labels, so they also work
            // without a project scope (a person's to-dos across all their projects).
            if (array_search('not_done', $statusArray) !== false) {
                $this->applyStatusTypeFilter($query, $scopedProjectIds, 'NOT_DONE');
            } elseif (array_search('done', $statusArray) !== false) {
                $this->applyStatusTypeFilter($query, $scopedProjectIds, 'DONE');
            } else {
                $statuses = array_map(intval(...), explode(',', $searchCriteria['status']));
                $query->whereIn('zp_tickets.status', $statuses);
            }
        } else {
            $query->where('zp_tickets.status', '<>', -1);
        }

        // Semantic status filter (NEW / INPROGRESS / DONE / NOT_DONE). Status ids mean different
        // things in different projects, so each project's own label config is applied to its own
        // tickets — which also makes it work without a project scope (#3700).
        if (isset($searchCriteria['statusType']) && $searchCriteria['statusType'] != '') {
            $this->applyStatusTypeFilter($query, $scopedProjectIds, (string) $searchCriteria['statusType']);
        }

        // Change-feed filters for API watchers: modified (falling back to the creation date for
        // rows never modified) within the given UTC range (#3700).
        $lastChangedSql = 'COALESCE('.$this->dbHelper->wrapColumn('zp_tickets.modified').', '.$this->dbHelper->wrapColumn('zp_tickets.date').')';
        if (isset($searchCriteria['modifiedAfter']) && $searchCriteria['modifiedAfter'] != '') {
            $query->whereRaw($lastChangedSql.' >= ?', [(string) $searchCriteria['modifiedAfter']]);
        }

        if (isset($searchCriteria['modifiedBefore']) && $searchCriteria['modifiedBefore'] != '') {
            $query->whereRaw($lastChangedSql.' <= ?', [(string) $searchCriteria['modifiedBefore']]);
        }

        // Due before a UTC time. To-dos without a due date (NULL or the legacy "no date" values
        // '0000-00-00 …' and '1969-12-31 …') never match.
        if (isset($searchCriteria['dueBefore']) && $searchCriteria['dueBefore'] !== '') {
            $query->whereNotNull('zp_tickets.dateToFinish')
                ->where('zp_tickets.dateToFinish', '>=', '1970-01-01 00:00:00')
                ->where('zp_tickets.dateToFinish', '<', (string) $searchCriteria['dueBefore']);
        }

        if (isset($searchCriteria['onCalendar'])) {
            $this->applyCalendarFilter($query, $searchCriteria['onCalendar']['from'] ?? null, $searchCriteria['onCalendar']['until'] ?? null);
        }

        if (isset($searchCriteria['type']) && $searchCriteria['type'] != '') {
            $types = array_map(strtolower(...), explode(',', $searchCriteria['type']));
            $query->whereIn($this->connection->raw('LOWER(zp_tickets.type)'), $types);
        }

        if (isset($searchCriteria['priority']) && $searchCriteria['priority'] != '') {
            $priorities = array_map(strtolower(...), explode(',', $searchCriteria['priority']));
            $query->whereIn($this->connection->raw('LOWER(zp_tickets.priority)'), $priorities);
        }

        if (isset($searchCriteria['tags']) && $searchCriteria['tags'] !== '') {
            $tags = array_values(array_filter(
                array_map(trim(...), explode(',', (string) $searchCriteria['tags'])),
                static fn (string $tag): bool => $tag !== ''
            ));
            if ($tags !== []) {
                $findTagSql = $this->dbHelper->findInSet('LOWER(?)', 'LOWER(zp_tickets.tags)');
                $query->where(function ($q) use ($tags, $findTagSql): void {
                    foreach ($tags as $tag) {
                        $q->orWhereRaw($findTagSql, [$tag]);
                    }
                });
            }
        }

        if (isset($searchCriteria['term']) && $searchCriteria['term'] != '') {
            $term = $searchCriteria['term'];
            $termWild = '%'.$term.'%';
            $like = $this->dbHelper->likeOperator();
            $findInSetSql = $this->dbHelper->findInSet('LOWER(?)', 'LOWER(zp_tickets.tags)');
            $query->where(function ($q) use ($term, $termWild, $like, $findInSetSql): void {
                $q->whereRaw($findInSetSql, [$term])
                    ->orWhere('zp_tickets.headline', $like, $termWild)
                    ->orWhere('zp_tickets.description', $like, $termWild)
                    ->orWhere('zp_tickets.id', $like, $termWild);
            });
        }

        if (isset($searchCriteria['sprint']) && $searchCriteria['sprint'] !== '' && $searchCriteria['sprint'] !== 'backlog') {
            $sprintIds = array_values(array_filter(
                array_map(trim(...), explode(',', (string) $searchCriteria['sprint'])),
                static fn (string $token): bool => ctype_digit($token) && (int) $token > 0
            ));

            if ($sprintIds !== []) {
                $query->whereIn('zp_tickets.sprint', array_map(intval(...), $sprintIds));
            }
        }

        if (isset($searchCriteria['sprint']) && $searchCriteria['sprint'] === 'backlog') {
            $query->where(function ($q): void {
                $q->whereNull('zp_tickets.sprint')
                    ->orWhere('zp_tickets.sprint', 0)
                    ->orWhere('zp_tickets.sprint', -1);
            });
        }

        $groupByColumns = [
            'zp_tickets.id',
            'zp_sprints.name',
            'zp_projects.name',
            'zp_clients.name',
            'zp_clients.id',
            't1.id',
            't1.lastname',
            't1.firstname',
            't1.profileId',
            't2.firstname',
            't2.lastname',
            't2.profileId',
            'milestone.headline',
            'milestone.tags',
            'parent.headline',
            'zp_tickets.type',
        ];

        $query->groupBy($groupByColumns);

        $this->applySearchSort($query, $sort);

        if ($limit !== null && $limit > 0) {
            $query->limit($limit);
            if ($offset !== null && $offset > 0) {
                $query->offset($offset);
            }
        }

        $tickets = array_map(fn ($item) => (array) $item, $query->get()->toArray());

        return $this->withHoursAndCounts($tickets, (bool) $includeCounts);
    }

    /**
     * Adds each to-do's logged hours and, on request, its numbers of comments, files and subtasks.
     * They are read for these to-dos only: joined to the list's query, they would be added up for
     * every to-do in the workspace each time a list opens.
     *
     * @param  array<int, array<string, mixed>>  $tickets  Rows with an id
     * @return array<int, array<string, mixed>>
     */
    private function withHoursAndCounts(array $tickets, bool $includeCounts): array
    {
        if ($tickets === []) {
            return [];
        }

        $ids = array_column($tickets, 'id');
        $perTicket = fn (string $table, string $ticketColumn, string $sql) => $this->connection->table($table)
            ->select($ticketColumn)
            ->selectRaw($sql.' as total')
            ->whereIntegerInRaw($ticketColumn, $ids)
            ->groupBy($ticketColumn);

        $hours = $perTicket('zp_timesheets', 'ticketId', 'CAST(SUM(hours) AS DECIMAL(10,2))')->pluck('total', 'ticketId');
        $comments = $includeCounts ? $perTicket('zp_comment', 'moduleId', 'COUNT(*)')->where('module', 'ticket')->pluck('total', 'moduleId') : [];
        $files = $includeCounts ? $perTicket('zp_file', 'moduleId', 'COUNT(*)')->where('module', 'ticket')->pluck('total', 'moduleId') : [];
        $subtasks = $includeCounts ? $perTicket('zp_tickets', 'dependingTicketId', 'COUNT(*)')->pluck('total', 'dependingTicketId') : [];

        foreach ($tickets as &$ticket) {
            $ticket['bookedHours'] = $hours[$ticket['id']] ?? '0.00';
            $ticket['commentCount'] = $comments[$ticket['id']] ?? 0;
            $ticket['fileCount'] = $files[$ticket['id']] ?? 0;
            $ticket['subtaskCount'] = $subtasks[$ticket['id']] ?? 0;
        }

        return $tickets;
    }

    /**
     * To-dos (and other ticket types) in projects the requestor can see, optionally narrowed to one
     * person's (assigned or collaborating), one project and some types.
     *
     * @param  int|null  $requestorId  Whose project access applies. Null: the signed-in user's. Pass
     *                                 a user id when there is no session (the scheduler); their own
     *                                 client is used for client-shared projects.
     * @param  array<int, int>|null  $ticketIds  Only these tickets (instead of narrowing by person).
     * @param  array<int, array<int, int>>|null  $statusesByProject  Only these statuses, by project id.
     *                                                               Projects that aren't in it are left out.
     *                                                               Key '' is for tickets without a project.
     */
    public function simpleTicketQuery(?int $userId, ?int $projectId, array $types = [], bool $excludeClosedProjects = false, ?int $requestorId = null, ?array $ticketIds = null, ?array $statusesByProject = null): array|false
    {
        // A project without statuses has nothing to find.
        $statusesByProject = $statusesByProject === null ? null : array_filter($statusesByProject);
        if ($ticketIds === [] || $statusesByProject === []) {
            return [];
        }

        $results = $this->simpleTicketsBase($userId, $projectId, $types, $excludeClosedProjects, $requestorId, $ticketIds)
            ->when($statusesByProject !== null, fn ($query) => $query->where(function ($anyProject) use ($statusesByProject): void {
                // Most projects have the same open statuses: those share one condition.
                $projectsByStatuses = [];
                foreach ($statusesByProject as $id => $statuses) {
                    sort($statuses);
                    $projectsByStatuses[implode(',', $statuses)][] = $id;
                }

                foreach ($projectsByStatuses as $statuses => $projectIds) {
                    $anyProject->orWhere(function ($project) use ($statuses, $projectIds): void {
                        $project->whereIntegerInRaw('zp_tickets.status', explode(',', (string) $statuses))
                            ->where(function ($q) use ($projectIds): void {
                                $q->whereIntegerInRaw('zp_tickets.projectId', array_filter($projectIds, is_int(...)));
                                // To-dos without a project: PHP turns their null key into ''.
                                if (in_array('', $projectIds, true)) {
                                    $q->orWhereNull('zp_tickets.projectId');
                                }
                            });
                    });
                }
            }))
            ->orderByDesc('zp_tickets.dateToFinish')
            ->orderBy('zp_tickets.sortindex', 'ASC')
            ->orderByDesc('zp_tickets.id')
            ->get();

        return array_map(fn ($item): array => (array) $item, $results->toArray());
    }

    /**
     * How many tickets simpleTicketQuery() would return, per project, status, type and milestone.
     * For counts that depend on each project's own statuses, without reading the tickets.
     *
     * @return array<int, array{projectId: mixed, status: mixed, type: string, milestoneid: int, count: int}>
     */
    public function countTicketGroups(?int $userId, ?int $projectId, array $types = [], bool $excludeClosedProjects = false): array
    {
        $type = "CASE WHEN zp_tickets.type <> '' THEN zp_tickets.type ELSE 'task' END";
        $milestone = 'COALESCE('.$this->dbHelper->wrapColumn('zp_tickets.milestoneid').', 0)';

        return $this->simpleTicketsBase($userId, $projectId, $types, $excludeClosedProjects)
            ->select(['zp_tickets.projectId', 'zp_tickets.status'])
            ->selectRaw($type.' AS '.$this->dbHelper->wrapColumn('type'))
            ->selectRaw($milestone.' AS '.$this->dbHelper->wrapColumn('milestoneid'))
            ->selectRaw('COUNT(*) AS '.$this->dbHelper->wrapColumn('ticketCount'))
            ->groupBy('zp_tickets.projectId', 'zp_tickets.status')
            ->groupByRaw($type)
            ->groupByRaw($milestone)
            ->get()
            ->map(fn ($row): array => [
                'projectId' => $row->projectId,
                'status' => $row->status,
                'type' => (string) $row->type,
                'milestoneid' => (int) $row->milestoneid,
                'count' => (int) $row->ticketCount,
            ])
            ->all();
    }

    /**
     * The query behind simpleTicketQuery(), see there.
     */
    private function simpleTicketsBase(?int $userId, ?int $projectId, array $types = [], bool $excludeClosedProjects = false, ?int $requestorId = null, ?array $ticketIds = null): \Illuminate\Database\Query\Builder
    {
        $clientFromRequestor = $requestorId !== null;
        $requestorId ??= session()->exists('userdata') ? session('userdata.id') : -1;
        $clientId = session('userdata.clientId') ?? '-1';

        $query = $this->connection->table('zp_tickets')
            ->select([
                'zp_tickets.id',
                'zp_tickets.headline',
                'zp_tickets.description',
                'zp_tickets.date',
                'zp_tickets.sprint',
                'zp_tickets.storypoints',
                'zp_tickets.sortindex',
                'zp_tickets.dateToFinish',
                'zp_tickets.projectId',
                'zp_tickets.priority',
                'zp_tickets.status',
                'zp_tickets.tags',
                'zp_tickets.userId',
                'zp_tickets.editorId',
                'zp_tickets.dependingTicketId',
                'zp_tickets.milestoneid',
                'zp_tickets.planHours',
                'zp_tickets.editFrom',
                'zp_tickets.editTo',
                'zp_tickets.hourRemaining',
                'milestones.headline as milestoneHeadline',
                'zp_projects.name as projectName',
                'zp_projects.details as projectDescription',
            ])
            ->selectRaw("CASE WHEN zp_tickets.type <> '' THEN zp_tickets.type ELSE 'task' END AS type")
            ->leftJoin('zp_projects', 'zp_tickets.projectId', '=', 'zp_projects.id')
            ->leftJoin('zp_user as requestor', function ($join) use ($requestorId): void {
                $join->on('requestor.id', '=', $this->connection->raw((int) $requestorId));
            })
            ->leftJoin('zp_tickets as milestones', 'zp_tickets.milestoneid', '=', 'milestones.id')
            ->where(function ($q) use ($requestorId, $clientId, $clientFromRequestor): void {
                $q->whereIn('zp_tickets.projectId', function ($subquery) use ($requestorId): void {
                    $subquery->select('projectId')
                        ->from('zp_relationuserproject')
                        ->where('zp_relationuserproject.userId', $requestorId);
                })
                    ->orWhere('zp_projects.psettings', 'all')
                    ->orWhere(function ($q2) use ($clientId, $clientFromRequestor): void {
                        $q2->where('zp_projects.psettings', 'clients');
                        $clientFromRequestor
                            ? $q2->whereColumn('zp_projects.clientId', 'requestor.clientId')
                            : $q2->where('zp_projects.clientId', $clientId);
                    })
                    ->orWhereIn('requestor.role', Roles::keysThatSeeAllProjects());
            });

        if (isset($projectId) && $projectId > 0) {
            $query->where('zp_tickets.projectId', $projectId);
        }

        if (isset($userId) && $userId > 0) {
            // As a list of ids, so the database looks them up by person. "Assigned to them or they
            // collaborate on it" as one condition makes it read every to-do in the workspace.
            $assigned = $this->connection->table('zp_tickets')
                ->select('id')
                ->where('editorId', (string) $userId)
                ->when($projectId > 0, fn ($query) => $query->where('projectId', $projectId));
            $collaborating = $this->connection->table('zp_entity_relationship')
                ->select('entityA')
                ->where('entityAType', 'Ticket')
                ->where('entityBType', 'User')
                ->where('relationship', EntityRelationshipEnum::Collaborator->value)
                ->where('entityB', $userId);
            $query->whereIn('zp_tickets.id', fn ($ids) => $ids->select('id')->fromSub($assigned->union($collaborating), 'theirs'));
        }

        if ($ticketIds !== null) {
            $query->whereIn('zp_tickets.id', array_map(intval(...), $ticketIds));
        }

        if (count($types) > 0) {
            $query->whereIn('zp_tickets.type', $types);
        }

        // Closed projects (state === -1) are inactive. Callers wanting a "my
        // active work" view drop their tickets at the SQL level so closed-
        // project rows are never fetched or returned — matches the existing
        // `state <> -1 OR state IS NULL` pattern used elsewhere in this repo.
        if ($excludeClosedProjects) {
            $query->where(function ($q): void {
                $q->where('zp_projects.state', '<>', -1)
                    ->orWhereNull('zp_projects.state');
            });
        }

        return $query;
    }

    /**
     * Retrieves to-dos whose scheduled work period overlaps the given UTC datetime range.
     * Null, empty, zero and legacy pre-epoch dates are treated as unset. An unset end falls
     * back to the start; rows without a usable start stay unscheduled.
     *
     * @param  CarbonImmutable  $dateFrom  The range start, expected in UTC.
     * @param  CarbonImmutable  $dateTo  The range end, expected in UTC.
     * @param  int|null  $userId  Optional user ID to filter the to-dos.
     * @return array<int, array<string, mixed>>
     */
    public function getScheduledTasks(CarbonImmutable $dateFrom, CarbonImmutable $dateTo, ?int $userId = null)
    {
        $requestorId = session()->exists('userdata') ? session('userdata.id') : -1;
        $clientId = session('userdata.clientId') ?? '-1';
        $activeUserId = $userId ?? (session('userdata.id') ?? '-1');

        $query = $this->connection->table('zp_tickets')
            ->select([
                'zp_tickets.id',
                'zp_tickets.headline',
                'zp_tickets.description',
                'zp_tickets.date',
                'zp_tickets.sprint',
                'zp_tickets.storypoints',
                'zp_tickets.sortindex',
                'zp_tickets.dateToFinish',
                'zp_tickets.projectId',
                'zp_tickets.priority',
                'zp_tickets.status',
                'zp_tickets.tags',
                'zp_tickets.editorId',
                'zp_tickets.dependingTicketId',
                'zp_tickets.milestoneid',
                'zp_tickets.planHours',
                'zp_tickets.editFrom',
                'zp_tickets.editTo',
                'zp_tickets.hourRemaining',
            ])
            ->selectRaw("CASE WHEN zp_tickets.type <> '' THEN zp_tickets.type ELSE 'task' END AS type")
            ->leftJoin('zp_projects', 'zp_tickets.projectId', '=', 'zp_projects.id')
            ->leftJoin('zp_user as requestor', function ($join) use ($requestorId): void {
                $join->on('requestor.id', '=', $this->connection->raw((int) $requestorId));
            })
            ->where(function ($q) use ($activeUserId, $clientId): void {
                $q->whereIn('zp_tickets.projectId', function ($subquery) use ($activeUserId): void {
                    $subquery->select('projectId')
                        ->from('zp_relationuserproject')
                        ->where('zp_relationuserproject.userId', $activeUserId);
                })
                    ->orWhere('zp_projects.psettings', 'all')
                    ->orWhere(function ($q2) use ($clientId): void {
                        $q2->where('zp_projects.psettings', 'clients')
                            ->where('zp_projects.clientId', $clientId);
                    })
                    ->orWhereIn('requestor.role', Roles::keysThatSeeAllProjects());
            })
            ->where('zp_tickets.type', '<>', 'milestone');

        if (isset($userId)) {
            $query->where(function ($q) use ($userId): void {
                $q->where('zp_tickets.editorId', (string) $userId)
                    ->orWhereExists(function ($subquery) use ($userId): void {
                        $subquery->selectRaw('1')
                            ->from('zp_entity_relationship')
                            ->whereColumn('zp_entity_relationship.entityA', 'zp_tickets.id')
                            ->where('zp_entity_relationship.entityAType', 'Ticket')
                            ->where('zp_entity_relationship.entityBType', 'User')
                            ->where('zp_entity_relationship.relationship', EntityRelationshipEnum::Collaborator->value)
                            ->where('zp_entity_relationship.entityB', $userId);
                    });
            });
        }

        $from = $dateFrom->formatDateTimeForDb();
        $to = $dateTo->formatDateTimeForDb();
        $unsetDateCutoff = '1970-01-01 00:00:00';

        $query->where(function ($q) use ($from, $to, $unsetDateCutoff): void {
            $q->where('zp_tickets.editFrom', '>=', $unsetDateCutoff)
                ->where('zp_tickets.editFrom', '<=', $to)
                ->where(function ($q2) use ($from, $unsetDateCutoff): void {
                    $q2->where(function ($q3) use ($from, $unsetDateCutoff): void {
                        $q3->where('zp_tickets.editTo', '>=', $unsetDateCutoff)
                            ->where('zp_tickets.editTo', '>=', $from);
                    })->orWhere(function ($q3) use ($from, $unsetDateCutoff): void {
                        $q3->where(function ($q4) use ($unsetDateCutoff): void {
                            $q4->whereNull('zp_tickets.editTo')
                                ->orWhere('zp_tickets.editTo', '<', $unsetDateCutoff);
                        })->where('zp_tickets.editFrom', '>=', $from);
                    });
                });
        });

        $results = $query->get();

        return array_map(fn ($item): array => (array) $item, $results->toArray());
    }

    public function getAllByProjectId($projectId): false|array
    {
        $results = $this->connection->table('zp_tickets')
            ->select([
                'zp_tickets.id',
                'zp_tickets.headline',
                'zp_tickets.description',
                'zp_tickets.date',
                'zp_tickets.dateToFinish',
                'zp_tickets.projectId',
                'zp_tickets.priority',
                'zp_tickets.status',
                'zp_tickets.sprint',
                'zp_tickets.storypoints',
                'zp_tickets.hourRemaining',
                'zp_tickets.acceptanceCriteria',
                'zp_tickets.outcomeImpact',
                'zp_tickets.userId',
                'zp_tickets.editorId',
                'zp_tickets.planHours',
                'zp_tickets.tags',
                'zp_tickets.url',
                'zp_tickets.editFrom',
                'zp_tickets.editTo',
                'zp_tickets.dependingTicketId',
                'zp_tickets.milestoneid',
                'zp_projects.name as projectName',
                'zp_clients.name as clientName',
                'zp_user.firstname as userFirstname',
                'zp_user.lastname as userLastname',
                't3.firstname as editorFirstname',
                't3.lastname as editorLastname',
            ])
            ->selectRaw("CASE WHEN zp_tickets.type <> '' THEN zp_tickets.type ELSE 'task' END AS type")
            ->leftJoin('zp_projects', 'zp_tickets.projectId', '=', 'zp_projects.id')
            ->leftJoin('zp_clients', 'zp_projects.clientId', '=', 'zp_clients.id')
            ->leftJoin('zp_user', 'zp_tickets.userId', '=', 'zp_user.id')
            ->leftJoin('zp_user as t3', function ($join): void {
                $join->on('zp_tickets.editorId', '=', $this->connection->raw($this->dbHelper->castAs($this->dbHelper->wrapColumn('t3.id'), 'text')));
            })
            ->where('zp_tickets.projectId', $projectId)
            ->get();

        // Convert stdClass objects to Tickets model instances
        $tickets = [];
        foreach ($results as $row) {
            $ticket = new \Leantime\Domain\Tickets\Models\Tickets;
            foreach ((array) $row as $key => $value) {
                if (property_exists($ticket, $key)) {
                    $ticket->$key = $value;
                }
            }
            $tickets[] = $ticket;
        }

        return $tickets;
    }

    /**
     * Batched sibling of getAllByProjectId(): fetch every ticket for a SET of
     * projects in a single query, grouped by project id. Callers that would
     * otherwise loop getAllByProjectId() once per project (e.g. the capacity
     * analyzer building a plan report) use this to collapse N round-trips into
     * one. Returns the same hydrated Tickets models, keyed by projectId; every
     * requested project is present (empty array when it has no tickets) so the
     * caller can index without existence checks.
     *
     * @param  int[]  $projectIds
     * @return array<int, array<int, \Leantime\Domain\Tickets\Models\Tickets>> projectId => Tickets[]
     */
    public function getAllByProjectIds(array $projectIds): array
    {
        $projectIds = array_values(array_unique(array_map(intval(...), $projectIds)));
        if ($projectIds === []) {
            return [];
        }

        $results = $this->connection->table('zp_tickets')
            ->select([
                'zp_tickets.id',
                'zp_tickets.headline',
                'zp_tickets.description',
                'zp_tickets.date',
                'zp_tickets.dateToFinish',
                'zp_tickets.projectId',
                'zp_tickets.priority',
                'zp_tickets.status',
                'zp_tickets.sprint',
                'zp_tickets.storypoints',
                'zp_tickets.hourRemaining',
                'zp_tickets.acceptanceCriteria',
                'zp_tickets.outcomeImpact',
                'zp_tickets.userId',
                'zp_tickets.editorId',
                'zp_tickets.planHours',
                'zp_tickets.tags',
                'zp_tickets.url',
                'zp_tickets.editFrom',
                'zp_tickets.editTo',
                'zp_tickets.dependingTicketId',
                'zp_tickets.milestoneid',
                'zp_projects.name as projectName',
                'zp_clients.name as clientName',
                'zp_user.firstname as userFirstname',
                'zp_user.lastname as userLastname',
                't3.firstname as editorFirstname',
                't3.lastname as editorLastname',
            ])
            ->selectRaw("CASE WHEN zp_tickets.type <> '' THEN zp_tickets.type ELSE 'task' END AS type")
            ->leftJoin('zp_projects', 'zp_tickets.projectId', '=', 'zp_projects.id')
            ->leftJoin('zp_clients', 'zp_projects.clientId', '=', 'zp_clients.id')
            ->leftJoin('zp_user', 'zp_tickets.userId', '=', 'zp_user.id')
            ->leftJoin('zp_user as t3', function ($join): void {
                $join->on('zp_tickets.editorId', '=', $this->connection->raw($this->dbHelper->castAs($this->dbHelper->wrapColumn('t3.id'), 'text')));
            })
            ->whereIn('zp_tickets.projectId', $projectIds)
            ->get();

        // Pre-seed every requested project so a project with no tickets maps to
        // [] rather than a missing key.
        $grouped = array_fill_keys($projectIds, []);
        foreach ($results as $row) {
            $ticket = new \Leantime\Domain\Tickets\Models\Tickets;
            foreach ((array) $row as $key => $value) {
                if (property_exists($ticket, $key)) {
                    $ticket->$key = $value;
                }
            }
            $grouped[(int) $row->projectId][] = $ticket;
        }

        return $grouped;
    }

    public function getTags($projectId): false|array
    {
        $results = $this->connection->table('zp_tickets')
            ->select('zp_tickets.tags')
            ->leftJoin('zp_projects', 'zp_tickets.projectId', '=', 'zp_projects.id')
            ->where('zp_tickets.projectId', $projectId)
            ->where('zp_tickets.type', '<>', 'milestone')
            ->get();

        return array_map(fn ($item): array => (array) $item, $results->toArray());
    }

    /**
     * getTicket - get a specific Ticket depending on the role
     */
    public function getTicket($id): \Leantime\Domain\Tickets\Models\Tickets|bool
    {
        $result = $this->connection->table('zp_tickets')
            ->select([
                'zp_tickets.id',
                'zp_tickets.headline',
                'zp_tickets.description',
                'zp_tickets.date',
                'zp_tickets.dateToFinish',
                'zp_tickets.projectId',
                'zp_tickets.priority',
                'zp_tickets.status',
                'zp_tickets.sprint',
                'zp_tickets.storypoints',
                'zp_tickets.hourRemaining',
                'zp_tickets.acceptanceCriteria',
                'zp_tickets.outcomeImpact',
                'zp_tickets.userId',
                'zp_tickets.editorId',
                'zp_tickets.planHours',
                'zp_tickets.tags',
                'zp_tickets.url',
                'zp_tickets.editFrom',
                'zp_tickets.editTo',
                'zp_tickets.dependingTicketId',
                'zp_tickets.milestoneid',
                'milestones.headline as milestoneHeadline',
                'zp_projects.name as projectName',
                'zp_projects.details as projectDescription',
                'zp_clients.name as clientName',
                'zp_user.firstname as userFirstname',
                'zp_user.lastname as userLastname',
                't3.firstname as editorFirstname',
                't3.lastname as editorLastname',
                'parent.headline as parentHeadline',
                'zp_tickets.modified',
            ])
            ->selectRaw("CASE WHEN zp_tickets.type <> '' THEN zp_tickets.type ELSE 'task' END AS type")
            ->leftJoin('zp_projects', 'zp_tickets.projectId', '=', 'zp_projects.id')
            ->leftJoin('zp_clients', 'zp_projects.clientId', '=', 'zp_clients.id')
            ->leftJoin('zp_user', 'zp_tickets.userId', '=', 'zp_user.id')
            ->leftJoin('zp_user as t3', function ($join): void {
                $join->on('zp_tickets.editorId', '=', $this->connection->raw($this->dbHelper->castAs($this->dbHelper->wrapColumn('t3.id'), 'text')));
            })
            ->leftJoin('zp_tickets as parent', 'zp_tickets.dependingTicketId', '=', 'parent.id')
            ->leftJoin('zp_tickets as milestones', 'zp_tickets.milestoneid', '=', 'milestones.id')
            ->where('zp_tickets.id', $id)
            ->limit(1)
            ->first();

        if (! $result) {
            return false;
        }

        $values = new \Leantime\Domain\Tickets\Models\Tickets;
        foreach ((array) $result as $key => $value) {
            $values->$key = $value;
        }

        $values->collaborators = $this->getCollaborators($id);

        return $values;
    }

    /**
     * Total hours logged against the given To-Dos, in one aggregate query. Rows without a
     * workDate are excluded, matching the per-ticket booked-hours figure.
     *
     * @param  array<int, int>  $ticketIds  To-Do ids (callers authorize them first)
     * @return float Sum of zp_timesheets.hours, 0 for an empty list
     */
    public function sumLoggedHoursForTickets(array $ticketIds): float
    {
        if ($ticketIds === []) {
            return 0.0;
        }

        return (float) $this->connection->table('zp_timesheets')
            ->whereIn('ticketId', $ticketIds)
            // Same rows as Timesheets::getLoggedHoursForTicket(): entries without a work date are not counted.
            ->whereNotNull('workDate')
            ->sum('hours');
    }

    /**
     * Hours logged on each milestone and on its to-dos in the same project, in one query. Milestones
     * without hours are missing from the result.
     *
     * @param  array<int, int>  $milestoneIds  Milestone ids (callers authorize them first)
     * @return array<int, float> Hours by milestone id
     */
    public function sumLoggedHoursByMilestone(array $milestoneIds): array
    {
        if ($milestoneIds === []) {
            return [];
        }

        // A milestone can depend on another one through the same column: its hours stay its own.
        $milestoneId = "CASE WHEN LOWER(zp_tickets.type) = 'milestone' THEN zp_tickets.id ELSE zp_tickets.milestoneid END";

        return $this->connection->table('zp_timesheets')
            ->join('zp_tickets', 'zp_timesheets.ticketId', '=', 'zp_tickets.id')
            ->leftJoin('zp_tickets as milestone', 'zp_tickets.milestoneid', '=', 'milestone.id')
            ->where(fn ($query) => $query
                ->whereIntegerInRaw('zp_tickets.id', $milestoneIds)
                ->orWhere(fn ($query) => $query
                    ->whereIntegerInRaw('zp_tickets.milestoneid', $milestoneIds)
                    ->whereColumn('zp_tickets.projectId', 'milestone.projectId')))
            ->whereNotNull('zp_timesheets.workDate')
            ->groupByRaw($milestoneId)
            ->selectRaw($milestoneId.' AS milestone_id, SUM(zp_timesheets.hours) AS hours')
            ->pluck('hours', 'milestone_id')
            ->map(fn ($hours): float => (float) $hours)
            ->all();
    }

    public function getAllSubtasks($id): false|array
    {
        $dateFormatSql = match ($this->dbHelper->getDriverName()) {
            'mysql' => "DATE_FORMAT(zp_tickets.date, '%Y,%m,%e')",
            'pgsql' => "TO_CHAR(zp_tickets.date, 'YYYY,MM,DD')",
            default => "DATE_FORMAT(zp_tickets.date, '%Y,%m,%e')",
        };

        $wrappedDateToFinish = $this->dbHelper->wrapColumn('zp_tickets.dateToFinish');
        $dateToFinishFormatSql = match ($this->dbHelper->getDriverName()) {
            'mysql' => "DATE_FORMAT({$wrappedDateToFinish}, '%Y,%m,%e')",
            'pgsql' => "TO_CHAR({$wrappedDateToFinish}, 'YYYY,MM,DD')",
            default => "DATE_FORMAT({$wrappedDateToFinish}, '%Y,%m,%e')",
        };

        $results = $this->connection->table('zp_tickets')
            ->select([
                'zp_tickets.id',
                'zp_tickets.headline',
                'zp_tickets.description',
                'zp_tickets.date',
                'zp_tickets.dateToFinish',
                'zp_tickets.projectId',
                'zp_tickets.priority',
                'zp_tickets.status',
                'zp_tickets.sprint',
                'zp_tickets.storypoints',
                'zp_tickets.acceptanceCriteria',
                'zp_tickets.outcomeImpact',
                'zp_tickets.userId',
                'zp_tickets.editorId',
                'zp_tickets.tags',
                'zp_tickets.url',
                'zp_tickets.editFrom',
                'zp_tickets.editTo',
                'zp_tickets.dependingTicketId',
                'zp_tickets.milestoneid',
                'zp_projects.name as projectName',
                'zp_clients.name as clientName',
                'zp_user.firstname as userFirstname',
                'zp_user.lastname as userLastname',
                't3.firstname as editorFirstname',
                't3.lastname as editorLastname',
            ])
            ->selectRaw("CASE WHEN zp_tickets.type <> '' THEN zp_tickets.type ELSE 'task' END AS type")
            ->selectRaw("{$dateFormatSql} AS ".$this->dbHelper->wrapColumn('timelineDate'))
            ->selectRaw("{$dateToFinishFormatSql} AS ".$this->dbHelper->wrapColumn('timelineDateToFinish'))
            ->selectRaw('COALESCE('.$this->dbHelper->wrapColumn('zp_tickets.hourRemaining').', 0) AS '.$this->dbHelper->wrapColumn('hourRemaining'))
            ->selectRaw('COALESCE('.$this->dbHelper->wrapColumn('zp_tickets.planHours').', 0) AS '.$this->dbHelper->wrapColumn('planHours'))
            ->leftJoin('zp_projects', 'zp_tickets.projectId', '=', 'zp_projects.id')
            ->leftJoin('zp_clients', 'zp_projects.clientId', '=', 'zp_clients.id')
            ->leftJoin('zp_user', 'zp_tickets.userId', '=', 'zp_user.id')
            ->leftJoin('zp_user as t3', function ($join): void {
                $join->on('zp_tickets.editorId', '=', $this->connection->raw($this->dbHelper->castAs($this->dbHelper->wrapColumn('t3.id'), 'text')));
            })
            ->where('zp_tickets.dependingTicketId', $id)
            ->orderByDesc('zp_tickets.date')
            ->get();

        return array_map(fn ($item): array => (array) $item, $results->toArray());
    }

    /**
     * Limits a query on zp_tickets to what can be the parent of a to-do.
     *
     * @param  int  $ticketId  The to-do, 0 for a new one.
     * @param  mixed  $projectId  Its project, 0 for any.
     */
    private function onlyPossibleParents(Builder $query, int $ticketId, mixed $projectId): void
    {
        $query->where('zp_tickets.id', '<>', $ticketId)
            ->where('zp_tickets.type', '<>', 'milestone');

        // Exclude this ticket's own children (they can't also be its parent). Only meaningful for a
        // saved ticket: for a new one the id is empty, and comparing against 0 dropped every
        // top-level ticket (dependingTicketId = 0), so stories were missing from "Related to"
        // until the ticket was saved once (#3147).
        if ($ticketId !== 0) {
            $query->where(function ($q) use ($ticketId): void {
                $q->where('zp_tickets.dependingTicketId', '<>', $ticketId)
                    ->orWhereNull('zp_tickets.dependingTicketId');
            });
        }

        if ($projectId !== 0) {
            $query->where('zp_tickets.projectId', $projectId);
        }
    }

    /**
     * Id and title of the to-dos getAllPossibleParents() returns, newest first: just enough to
     * offer them in a list.
     *
     * @param  int  $ticketId  The to-do whose parent is picked, 0 for a new one.
     * @param  string  $term  Part of the title or the id, '' for every to-do.
     * @param  int  $only  Just this one, if it can be the parent. 0 for all.
     * @return array<int, object{id: int, headline: string}>
     */
    public function getParentChoices(int $ticketId, int $projectId, string $term, int $limit, int $only = 0): array
    {
        $query = $this->connection->table('zp_tickets')
            ->select(['zp_tickets.id', 'zp_tickets.headline'])
            ->limit($limit);

        $this->onlyPossibleParents($query, $ticketId, $projectId);

        if ($only > 0) {
            return $query->where('zp_tickets.id', $only)->get()->all();
        }

        $this->onlyMatching($query, $term, 'zp_tickets.headline', 'zp_tickets.id');

        return $query->orderByDesc('zp_tickets.date')->orderByDesc('zp_tickets.id')->get()->all();
    }

    public function getAllPossibleParents(\Leantime\Domain\Tickets\Models\Tickets $ticket, $projectId): false|array
    {
        $query = $this->connection->table('zp_tickets')
            ->select([
                'zp_tickets.id',
                'zp_tickets.headline',
                'zp_tickets.description',
                'zp_tickets.date',
                'zp_tickets.dateToFinish',
                'zp_tickets.projectId',
                'zp_tickets.priority',
                'zp_tickets.status',
                'zp_tickets.sprint',
                'zp_tickets.storypoints',
                'zp_tickets.acceptanceCriteria',
                'zp_tickets.outcomeImpact',
                'zp_tickets.userId',
                'zp_tickets.editorId',
                'zp_tickets.tags',
                'zp_tickets.url',
                'zp_tickets.editFrom',
                'zp_tickets.editTo',
                'zp_tickets.dependingTicketId',
                'zp_tickets.milestoneid',
                'zp_projects.name as projectName',
                'zp_clients.name as clientName',
                'zp_user.firstname as userFirstname',
                'zp_user.lastname as userLastname',
                't3.firstname as editorFirstname',
                't3.lastname as editorLastname',
            ])
            ->selectRaw("CASE WHEN zp_tickets.type <> '' THEN zp_tickets.type ELSE 'task' END AS type")
            ->selectRaw($this->dbHelper->formatDate('zp_tickets.date', '%Y,%m,%e').' AS '.$this->dbHelper->wrapColumn('timelineDate'))
            ->selectRaw($this->dbHelper->formatDate($this->dbHelper->wrapColumn('zp_tickets.dateToFinish'), '%Y,%m,%e').' AS '.$this->dbHelper->wrapColumn('timelineDateToFinish'))
            ->selectRaw('COALESCE('.$this->dbHelper->wrapColumn('zp_tickets.hourRemaining').', 0) AS '.$this->dbHelper->wrapColumn('hourRemaining'))
            ->selectRaw('COALESCE('.$this->dbHelper->wrapColumn('zp_tickets.planHours').', 0) AS '.$this->dbHelper->wrapColumn('planHours'))
            ->leftJoin('zp_projects', 'zp_tickets.projectId', '=', 'zp_projects.id')
            ->leftJoin('zp_clients', 'zp_projects.clientId', '=', 'zp_clients.id')
            ->leftJoin('zp_user', 'zp_tickets.userId', '=', 'zp_user.id')
            ->leftJoin('zp_user as t3', function ($join): void {
                $join->on('zp_tickets.editorId', '=', $this->connection->raw($this->dbHelper->castAs($this->dbHelper->wrapColumn('t3.id'), 'text')));
            });

        $this->onlyPossibleParents($query, (int) ($ticket->id ?? 0), $projectId);

        $results = $query->orderByDesc('zp_tickets.date')->get();

        // Convert stdClass objects to Tickets model instances
        $tickets = [];
        foreach ($results as $row) {
            $ticket = new \Leantime\Domain\Tickets\Models\Tickets;
            foreach ((array) $row as $key => $value) {
                if (property_exists($ticket, $key)) {
                    $ticket->$key = $value;
                }
            }
            $tickets[] = $ticket;
        }

        return $tickets;
    }

    /**
     * Gets all tasks grouped around milestones for timeline views
     */
    public function getAllMilestones(array $searchCriteria, string $sort = 'standard'): false|array
    {
        $searchCriteria = self::normalizeListFilters($searchCriteria);

        $statusGroups = $this->getStatusListGroupedByType($searchCriteria['currentProject'] ?? session('currentProject'));

        $requestorId = session('userdata.id') ?? '-1';
        // Membership scope is ALWAYS the session user/client — never caller-supplied criteria.
        $userId = session('userdata.id') ?? '-1';
        $clientId = session('userdata.clientId') ?? '-1';

        $query = $this->connection->table('zp_tickets')
            ->select([
                'zp_tickets.id',
                'zp_tickets.headline',
                'zp_tickets.description',
                'zp_tickets.date',
                'zp_tickets.dateToFinish',
                'zp_tickets.projectId',
                'zp_tickets.priority',
                'zp_tickets.status',
                'zp_tickets.sprint',
                'zp_tickets.storypoints',
                'zp_tickets.hourRemaining',
                'zp_tickets.acceptanceCriteria',
                'zp_tickets.outcomeImpact',
                'zp_tickets.userId',
                'zp_tickets.editorId',
                'zp_tickets.planHours',
                'zp_tickets.url',
                'zp_tickets.editFrom',
                'zp_tickets.editTo',
                'zp_tickets.sortindex',
                'zp_tickets.dependingTicketId',
                'zp_tickets.milestoneid',
                'zp_projects.name as projectName',
                'zp_clients.name as clientName',
                'zp_user.firstname as userFirstname',
                'zp_user.lastname as userLastname',
                't3.firstname as editorFirstname',
                't3.lastname as editorLastname',
                't3.profileId as editorProfileId',
                'depMilestone.headline as milestoneHeadline',
            ])
            ->selectRaw("CASE WHEN zp_tickets.type <> '' THEN zp_tickets.type ELSE 'task' END AS type")
            ->selectRaw($this->dbHelper->formatDate('zp_tickets.date', '%Y,%m,%e').' AS '.$this->dbHelper->wrapColumn('timelineDate'))
            ->selectRaw($this->dbHelper->formatDate($this->dbHelper->wrapColumn('zp_tickets.dateToFinish'), '%Y,%m,%e').' AS '.$this->dbHelper->wrapColumn('timelineDateToFinish'))
            ->selectRaw('CASE WHEN ('.$this->dbHelper->wrapColumn('depMilestone.tags').' IS NULL OR '.$this->dbHelper->wrapColumn('depMilestone.tags')." = '') THEN 'var(--grey)' ELSE ".$this->dbHelper->wrapColumn('depMilestone.tags').' END AS '.$this->dbHelper->wrapColumn('milestoneColor'))
            ->selectRaw("CASE WHEN (zp_tickets.tags IS NULL OR zp_tickets.tags = '') THEN 'var(--grey)' ELSE zp_tickets.tags END AS tags")
            ->leftJoin('zp_projects', 'zp_tickets.projectId', '=', 'zp_projects.id')
            ->leftJoin('zp_tickets as depMilestone', 'zp_tickets.milestoneid', '=', 'depMilestone.id')
            ->leftJoin('zp_clients', 'zp_projects.clientId', '=', 'zp_clients.id')
            ->leftJoin('zp_user', 'zp_tickets.userId', '=', 'zp_user.id')
            ->leftJoin('zp_user as t3', function ($join): void {
                $join->on('zp_tickets.editorId', '=', $this->connection->raw($this->dbHelper->castAs($this->dbHelper->wrapColumn('t3.id'), 'text')));
            })
            ->leftJoin('zp_user as requestor', function ($join) use ($requestorId): void {
                $join->on('requestor.id', '=', $this->connection->raw((int) $requestorId));
            })
            ->where(function ($q) use ($userId, $clientId): void {
                $q->whereIn('zp_tickets.projectId', function ($subquery) use ($userId): void {
                    $subquery->select('projectId')
                        ->from('zp_relationuserproject')
                        ->where('zp_relationuserproject.userId', $userId);
                })
                    ->orWhere('zp_projects.psettings', 'all')
                    ->orWhere(function ($q2) use ($clientId): void {
                        $q2->where('zp_projects.psettings', 'clients')
                            ->where('zp_projects.clientId', $clientId);
                    })
                    ->orWhereIn('requestor.role', Roles::keysThatSeeAllProjects());
            });

        // Restrict to milestone-type rows only when the caller didn't specify a type at all (e.g. the
        // mobile milestone picker), so it doesn't get tasks/subtasks listed as milestones. Any caller
        // that passes an explicit type — a single type, a comma-separated list, or '' from the Roadmap
        // "Show Tasks" toggle (via normalizeRoadmapParams) — is handled by the whereIn type filter
        // further below, so a milestone's child tasks come back and nest under it when requested (#3625).
        if (! isset($searchCriteria['type'])) {
            $query->where('zp_tickets.type', '=', 'milestone');
        }

        // Apply search criteria filters. A multi-project filter takes precedence over the
        // single currentProject filter (see getAllBySearchCriteria for rationale).
        $scopedProjectIds = $this->resolveScopedProjectIds($searchCriteria);
        if (isset($searchCriteria['projects']) && $searchCriteria['projects'] != '') {
            if ($scopedProjectIds !== []) {
                $query->whereIn('zp_tickets.projectId', $scopedProjectIds);
            } else {
                // A projects filter was requested but resolved to no valid ids — match nothing.
                $query->whereRaw('1 = 0');
            }
        } elseif (isset($searchCriteria['currentProject']) && $searchCriteria['currentProject'] != '') {
            $query->where('zp_tickets.projectId', $searchCriteria['currentProject']);
        } else {
            // No explicit project scope: hide milestones from closed projects to reduce clutter in
            // cross-project views. An explicitly-opened project/program (above) shows its milestones
            // regardless of closed state, matching getAllBySearchCriteria (#3626).
            $query->where(function ($q): void {
                $q->where('zp_projects.state', '<>', -1)
                    ->orWhereNull('zp_projects.state');
            });
        }

        if (isset($searchCriteria['clients']) && $searchCriteria['clients'] != 0 && $searchCriteria['clients'] != '') {
            $clientIds = explode(',', $searchCriteria['clients']);
            $query->whereIn('zp_projects.clientId', $clientIds);
        }

        if (isset($searchCriteria['users']) && $searchCriteria['users'] != '') {
            $userIds = explode(',', $searchCriteria['users']);
            $query->where(function ($q) use ($userIds): void {
                $q->whereIn('zp_tickets.editorId', $userIds)
                    ->orWhereExists(function ($subquery) use ($userIds): void {
                        $subquery->selectRaw('1')
                            ->from('zp_entity_relationship')
                            ->whereColumn('zp_entity_relationship.entityA', 'zp_tickets.id')
                            ->where('zp_entity_relationship.entityAType', 'Ticket')
                            ->where('zp_entity_relationship.entityBType', 'User')
                            ->where('zp_entity_relationship.relationship', EntityRelationshipEnum::Collaborator->value)
                            ->whereIn('zp_entity_relationship.entityB', $userIds);
                    });
            });
        }

        if (isset($searchCriteria['milestone']) && $searchCriteria['milestone'] != '') {
            $milestoneIds = explode(',', $searchCriteria['milestone']);

            // A milestone id of "0" is the "Not assigned to a milestone" filter
            // option (#3252). Unassigned tickets store milestoneid as NULL or 0,
            // so match both, while still honoring any real milestone ids selected
            // alongside it.
            $includeUnassigned = in_array('0', $milestoneIds, true);
            $realMilestoneIds = array_values(array_filter($milestoneIds, fn (string $id): bool => $id !== '0' && $id !== ''));

            $query->where(function ($q) use ($realMilestoneIds, $includeUnassigned): void {
                if ($realMilestoneIds !== []) {
                    $q->whereIn('zp_tickets.milestoneid', $realMilestoneIds);
                }

                if ($includeUnassigned) {
                    $q->orWhereNull('zp_tickets.milestoneid')
                        ->orWhere('zp_tickets.milestoneid', 0);
                }
            });
        }

        if (isset($searchCriteria['status']) && $searchCriteria['status'] == 'all') {
            // No filter
        } elseif (isset($searchCriteria['status']) && $searchCriteria['status'] != '') {
            $statusArray = explode(',', $searchCriteria['status']);

            // "not_done" / "done" go through each project's own labels, so they also work
            // without a project scope (a person's to-dos across all their projects).
            if (array_search('not_done', $statusArray) !== false) {
                $this->applyStatusTypeFilter($query, $scopedProjectIds, 'NOT_DONE');
            } elseif (array_search('done', $statusArray) !== false) {
                $this->applyStatusTypeFilter($query, $scopedProjectIds, 'DONE');
            } else {
                $statuses = array_map(intval(...), explode(',', $searchCriteria['status']));
                $query->whereIn('zp_tickets.status', $statuses);
            }
        } else {
            $query->where('zp_tickets.status', '<>', -1);
        }

        if (isset($searchCriteria['type']) && $searchCriteria['type'] != '') {
            $types = array_map(strtolower(...), explode(',', $searchCriteria['type']));
            $query->whereIn($this->connection->raw('LOWER(zp_tickets.type)'), $types);
        }

        if (isset($searchCriteria['priority']) && $searchCriteria['priority'] != '') {
            $priorities = array_map(strtolower(...), explode(',', $searchCriteria['priority']));
            $query->whereIn($this->connection->raw('LOWER(zp_tickets.priority)'), $priorities);
        }

        if (isset($searchCriteria['term']) && $searchCriteria['term'] != '') {
            $term = $searchCriteria['term'];
            $termWild = '%'.$term.'%';
            $like = $this->dbHelper->likeOperator();
            $findInSetSql = $this->dbHelper->findInSet('LOWER(?)', 'LOWER(zp_tickets.tags)');
            $query->where(function ($q) use ($term, $termWild, $like, $findInSetSql): void {
                $q->whereRaw($findInSetSql, [$term])
                    ->orWhere('zp_tickets.headline', $like, $termWild)
                    ->orWhere('zp_tickets.description', $like, $termWild)
                    ->orWhere('zp_tickets.id', $like, $termWild);
            });
        }

        if (isset($searchCriteria['sprint']) && $searchCriteria['sprint'] !== '' && $searchCriteria['sprint'] !== 'backlog') {
            $sprintIds = array_values(array_filter(
                array_map(trim(...), explode(',', (string) $searchCriteria['sprint'])),
                static fn (string $token): bool => ctype_digit($token) && (int) $token > 0
            ));

            if ($sprintIds !== []) {
                $intSprintIds = array_map(intval(...), $sprintIds);
                $query->where(function ($q) use ($intSprintIds): void {
                    $q->whereIn('zp_tickets.sprint', $intSprintIds)
                        ->orWhere('zp_tickets.type', 'milestone');
                });
            }
        }

        if (isset($searchCriteria['sprint']) && $searchCriteria['sprint'] === 'backlog') {
            $query->where(function ($q): void {
                $q->whereNull('zp_tickets.sprint')
                    ->orWhere('zp_tickets.sprint', 0)
                    ->orWhere('zp_tickets.sprint', -1)
                    ->orWhere('zp_tickets.type', 'milestone');
            });
        }

        $query->groupBy([
            'zp_tickets.id',
            'zp_projects.name',
            'zp_clients.name',
            'zp_user.firstname',
            'zp_user.lastname',
            't3.firstname',
            't3.lastname',
            't3.profileId',
            'depMilestone.headline',
            'depMilestone.tags',
        ]);

        // Apply sorting
        if ($sort === 'standard') {
            $query->orderBy('zp_tickets.sortindex', 'ASC')
                ->orderBy('zp_tickets.editFrom', 'ASC')
                ->orderByDesc('zp_tickets.id');
        } elseif ($sort === 'kanbansort') {
            $query->orderBy('zp_tickets.kanbanSortIndex', 'ASC')
                ->orderByDesc('zp_tickets.id');
        } elseif ($sort === 'duedate') {
            $query->orderByRaw('('.$this->dbHelper->wrapColumn('zp_tickets.dateToFinish').' IS NULL)')
                ->orderBy('zp_tickets.dateToFinish', 'ASC')
                ->orderBy('zp_tickets.sortindex', 'ASC')
                ->orderByDesc('zp_tickets.id');
        } elseif ($sort === 'date') {
            $query->orderByDesc('zp_tickets.date')
                ->orderBy('zp_tickets.sortindex', 'ASC')
                ->orderByDesc('zp_tickets.id');
        }

        $results = $query->get();

        // Convert stdClass objects to Tickets model instances
        $tickets = [];
        foreach ($results as $row) {
            $ticket = new \Leantime\Domain\Tickets\Models\Tickets;
            foreach ((array) $row as $key => $value) {
                if (property_exists($ticket, $key)) {
                    $ticket->$key = $value;
                }
            }
            $tickets[] = $ticket;
        }

        return $tickets;
    }

    /**
     * getType - get the Type from the type array
     */
    public function getType(): array
    {
        return $this->type;
    }

    /**
     * getPriority - get the priority from the priority array
     */
    public function getPriority($priority): string
    {

        if ($priority !== null && $priority !== '') {
            return $this->priority[$priority];
        } else {
            return $this->priority[1];
        }
    }

    public function getFirstTicket($projectId): mixed
    {
        $result = $this->connection->table('zp_tickets')
            ->select([
                'zp_tickets.id',
                'zp_tickets.headline',
                'zp_tickets.description',
                'zp_tickets.date',
                'zp_tickets.dateToFinish',
                'zp_tickets.projectId',
                'zp_tickets.priority',
                'zp_tickets.status',
                'zp_tickets.sprint',
                'zp_tickets.storypoints',
                'zp_tickets.hourRemaining',
                'zp_tickets.acceptanceCriteria',
                'zp_tickets.outcomeImpact',
                'zp_tickets.userId',
                'zp_tickets.editorId',
                'zp_tickets.planHours',
                'zp_tickets.tags',
                'zp_tickets.url',
                'zp_tickets.editFrom',
                'zp_tickets.editTo',
                'zp_tickets.dependingTicketId',
                'zp_tickets.milestoneid',
            ])
            ->selectRaw("CASE WHEN zp_tickets.type <> '' THEN zp_tickets.type ELSE 'task' END AS type")
            ->selectRaw($this->dbHelper->formatDate('zp_tickets.date', '%Y,%m,%e').' AS '.$this->dbHelper->wrapColumn('timelineDate'))
            ->selectRaw($this->dbHelper->formatDate($this->dbHelper->wrapColumn('zp_tickets.dateToFinish'), '%Y,%m,%e').' AS '.$this->dbHelper->wrapColumn('timelineDateToFinish'))
            ->where('zp_tickets.type', '<>', 'milestone')
            ->where('zp_tickets.projectId', $projectId)
            ->orderBy('zp_tickets.date', 'ASC')
            ->limit(1)
            ->first();

        if (! $result) {
            return false;
        }

        $ticket = new \Leantime\Domain\Tickets\Models\Tickets;
        foreach ((array) $result as $key => $value) {
            if (property_exists($ticket, $key)) {
                $ticket->$key = $value;
            }
        }

        return $ticket;
    }

    public function getNumberOfAllTickets($projectId = null): mixed
    {
        $query = $this->connection->table('zp_tickets')
            ->where('zp_tickets.type', '<>', 'milestone');

        if (! is_null($projectId)) {
            $query->where('zp_tickets.projectId', $projectId);
            $this->onlyCountedTickets($query, $projectId);
        }

        return $query->count();
    }

    public function getNumberOfMilestones($projectId = null): mixed
    {
        $query = $this->connection->table('zp_tickets')
            ->where('zp_tickets.type', 'milestone');

        if (! is_null($projectId)) {
            $query->where('zp_tickets.projectId', $projectId);
        }

        return $query->count();
    }

    public function getNumberOfClosedTickets($projectId): mixed
    {
        $statusGroupsSQL = $this->getStatusListGroupedByType($projectId);
        $statusGroups = $this->dbHelper->parseStatusGroups($statusGroupsSQL);

        $query = $this->connection->table('zp_tickets')
            ->where('zp_tickets.type', '<>', 'milestone')
            ->where('zp_tickets.projectId', $projectId);

        if (! empty($statusGroups['DONE'])) {
            $query->whereIn('zp_tickets.status', $statusGroups['DONE']);
        } else {
            $query->whereRaw('1=0'); // Empty status group = no matches
        }

        return $query->count();
    }

    public function getEffortOfClosedTickets($projectId, $averageStorySize): mixed
    {
        $statusGroupsSQL = $this->getStatusListGroupedByType($projectId);
        $statusGroups = $this->dbHelper->parseStatusGroups($statusGroupsSQL);

        $query = $this->connection->table('zp_tickets')
            ->selectRaw('SUM(CASE WHEN zp_tickets.storypoints IS NOT NULL AND zp_tickets.storypoints <> 0 THEN zp_tickets.storypoints ELSE ? END) AS '.$this->dbHelper->wrapColumn('allEffort'), [$averageStorySize])
            ->where('zp_tickets.type', '<>', 'milestone')
            ->where('zp_tickets.projectId', $projectId);

        if (! empty($statusGroups['DONE'])) {
            $query->whereIn('zp_tickets.status', $statusGroups['DONE']);
        } else {
            $query->whereRaw('1=0'); // Empty status group = no matches
        }

        $result = $query->first();

        return $result->allEffort ?? 0;
    }

    public function getEffortOfAllTickets($projectId, $averageStorySize): mixed
    {
        $query = $this->connection->table('zp_tickets')
            ->selectRaw('SUM(CASE WHEN zp_tickets.storypoints IS NOT NULL AND zp_tickets.storypoints <> 0 THEN zp_tickets.storypoints ELSE ? END) AS '.$this->dbHelper->wrapColumn('allEffort'), [$averageStorySize])
            ->where('zp_tickets.type', '<>', 'milestone')
            ->where('zp_tickets.projectId', $projectId);
        $this->onlyCountedTickets($query, $projectId);

        $result = $query->first();

        return $result->allEffort ?? 0;
    }

    public function getAverageTodoSize($projectId): mixed
    {
        $query = $this->connection->table('zp_tickets')
            ->selectRaw('AVG(zp_tickets.storypoints) as '.$this->dbHelper->wrapColumn('avgSize'))
            ->where('zp_tickets.type', '<>', 'milestone')
            ->where('zp_tickets.storypoints', '<>', 0)
            ->whereNotNull('zp_tickets.storypoints')
            ->where('zp_tickets.projectId', $projectId);
        $this->onlyCountedTickets($query, $projectId);

        $result = $query->first();

        return $result->avgSize ?? null;
    }

    /**
     * Single-query equivalent of getNumberOfAllTickets + getNumberOfClosedTickets +
     * getEffortOfAllTickets + getEffortOfClosedTickets for one project. Used by the
     * project-progress widget to avoid four separate table scans per project.
     *
     * The effort expression mirrors the standalone effort methods exactly: a ticket's
     * storypoints, or the project's average story size as a fallback when unset/zero.
     * To-dos in a "Not counted" status are in none of the four numbers.
     *
     * @param  int|string  $projectId
     * @param  mixed  $averageStorySize  Fallback effort for tickets without storypoints.
     * @return array{allCount:int, closedCount:int, allEffort:float, closedEffort:float}
     */
    public function getProjectProgressAggregates($projectId, $averageStorySize): array
    {
        $statusGroupsSQL = $this->getStatusListGroupedByType($projectId);
        $statusGroups = $this->dbHelper->parseStatusGroups($statusGroupsSQL);
        $doneStatuses = $statusGroups['DONE'] ?? [];

        $effortExpr = 'CASE WHEN zp_tickets.storypoints IS NOT NULL AND zp_tickets.storypoints <> 0 THEN zp_tickets.storypoints ELSE ? END';

        $select = 'COUNT(*) AS '.$this->dbHelper->wrapColumn('allCount')
            .', SUM('.$effortExpr.') AS '.$this->dbHelper->wrapColumn('allEffort');
        $bindings = [$averageStorySize];

        if (! empty($doneStatuses)) {
            $placeholders = implode(',', array_fill(0, count($doneStatuses), '?'));

            $select .= ', SUM(CASE WHEN zp_tickets.status IN ('.$placeholders.') THEN 1 ELSE 0 END) AS '.$this->dbHelper->wrapColumn('closedCount')
                .', SUM(CASE WHEN zp_tickets.status IN ('.$placeholders.') THEN ('.$effortExpr.') ELSE 0 END) AS '.$this->dbHelper->wrapColumn('closedEffort');

            // Binding order must match the placeholders left-to-right:
            // allEffort fallback, closedCount IN-list, closedEffort IN-list, closedEffort fallback.
            $bindings = array_merge([$averageStorySize], $doneStatuses, $doneStatuses, [$averageStorySize]);
        }

        $query = $this->connection->table('zp_tickets')
            ->selectRaw($select, $bindings)
            ->where('zp_tickets.type', '<>', 'milestone')
            ->where('zp_tickets.projectId', $projectId);
        $this->onlyCountedTickets($query, $projectId);

        $result = $query->first();

        return [
            'allCount' => (int) ($result->allCount ?? 0),
            'closedCount' => (int) ($result->closedCount ?? 0),
            'allEffort' => (float) ($result->allEffort ?? 0),
            'closedEffort' => (float) ($result->closedEffort ?? 0),
        ];
    }

    /**
     * Adds a to-do or milestone.
     *
     * @param  array<string, mixed>  $values  The zp_tickets values, and `collaborators` (user ids).
     * @param  bool  $finishedNow  Whether its status goes into the history as set now. For a to-do that is
     *                             added as finished: reports of finished work read the history. Leave it off
     *                             for copies and imports, whose to-dos were finished earlier.
     * @return bool|int The new id.
     */
    public function addTicket(array $values, bool $finishedNow = false): bool|int
    {
        // One transaction: a to-do without its history row would be missing from those reports.
        return $this->connection->transaction(function () use ($values, $finishedNow): int {
            $ticketId = $this->connection->table('zp_tickets')->insertGetId([
                'headline' => $values['headline'],
                'type' => $values['type'],
                'description' => $values['description'],
                'date' => $values['date'],
                'dateToFinish' => $values['dateToFinish'],
                'projectId' => $values['projectId'],
                'status' => $values['status'],
                'userId' => $values['userId'],
                'tags' => $values['tags'],
                'sprint' => $values['sprint'],
                'storypoints' => $values['storypoints'],
                'priority' => self::normalizePriority($values['priority'] ?? '') ?? '',
                'hourRemaining' => $values['hourRemaining'],
                'planHours' => $values['planHours'],
                'acceptanceCriteria' => $values['acceptanceCriteria'],
                'outcomeImpact' => $values['outcomeImpact'] ?? null,
                'editFrom' => $values['editFrom'],
                'editTo' => $values['editTo'],
                'editorId' => $values['editorId'],
                'dependingTicketId' => $values['dependingTicketId'] ?? null,
                'milestoneid' => $values['milestoneid'] ?? null,
                'sortindex' => $values['sortIndex'] ?? null,
                'kanbanSortIndex' => 0,
                'modified' => dtHelper()->userNow()->formatDateTimeForDb(),
            ]);

            $collaborators = $this->normalizeCollaborators($values['collaborators'] ?? [], $values['editorId'] ?? null);
            if ($collaborators !== []) {
                $this->addCollaborators($ticketId, $collaborators, $values['userId']);
            }

            if ($finishedNow) {
                $this->connection->table('zp_tickethistory')->insert([
                    'userId' => $values['userId'],
                    'ticketId' => $ticketId,
                    'changeType' => 'status',
                    'changeValue' => $values['status'],
                    'dateModified' => dtHelper()->dbNow()->formatDateTimeForDb(),
                ]);
            }

            return $ticketId;
        });
    }

    /**
     * Patchable columns on the zp_tickets table.
     * Only these fields will be included in patch UPDATE queries.
     *
     * @var array<string, true>
     */
    private const PATCHABLE_COLUMNS = [
        'headline' => true,
        'type' => true,
        'description' => true,
        'projectId' => true,
        'status' => true,
        'date' => true,
        'dateToFinish' => true,
        'sprint' => true,
        'storypoints' => true,
        'priority' => true,
        'hourRemaining' => true,
        'planHours' => true,
        'tags' => true,
        'editorId' => true,
        'userId' => true,
        'editFrom' => true,
        'editTo' => true,
        'acceptanceCriteria' => true,
        'outcomeImpact' => true,
        'dependingTicketId' => true,
        'milestoneid' => true,
        'sortindex' => true,
        'kanbanSortIndex' => true,
    ];

    /**
     * The canonical name of a patchable zp_tickets column for a submitted field name, matched
     * case-insensitively like patchTicket() does (e.g. "milestoneId" → "milestoneid").
     *
     * @param  string  $field  The submitted field name.
     * @return string|null The column name patchTicket() writes, or null when it would ignore the field.
     */
    public static function canonicalPatchField(string $field): ?string
    {
        $wanted = strtolower(DbCore::sanitizeToColumnString($field));

        foreach (array_keys(self::PATCHABLE_COLUMNS) as $column) {
            if (strtolower($column) === $wanted) {
                return $column;
            }
        }

        return null;
    }

    /**
     * Whether a patch field name maps to a patchable zp_tickets column (case-insensitive, same
     * matching as patchTicket()). Lets the service tell callers which fields would be ignored.
     *
     * @param  string  $field  The submitted field name.
     * @return bool True when patchTicket() would write the field.
     */
    public static function isPatchableField(string $field): bool
    {
        return self::canonicalPatchField($field) !== null;
    }

    /**
     * Canonical stored form of a priority, or null when the value is not a valid priority.
     *
     * Accepts only '' / null (no priority), an int 0-5, or a single digit string '0'-'5'.
     * Priority is rendered into css class names and used as a lookup key, so every
     * create/update/patch path stores the value returned here.
     */
    public static function normalizePriority(mixed $priority): ?string
    {
        if ($priority === '' || $priority === null) {
            return '';
        }

        if (is_int($priority)) {
            return ($priority >= 0 && $priority <= 5) ? (string) $priority : null;
        }

        if (is_string($priority) && preg_match('/^[0-5]$/', $priority) === 1) {
            return $priority;
        }

        return null;
    }

    /**
     * Change a to-do's tags inside a transaction that locks its row, so the list $change starts
     * from is still the stored one when the new list is written. A tag someone adds at the same
     * moment isn't lost.
     *
     * @param  int  $id  To-do id
     * @param  int  $projectId  The project the caller was authorized for; a to-do moved out of it
     *                          in the meantime counts as not found
     * @param  callable(string): string  $change  Gets the stored tags (comma-separated), returns the new ones
     * @return bool|null True when new tags were written, false when $change returned the stored
     *                   tags, null when the to-do doesn't exist (in that project) or is a milestone,
     *                   whose tags column holds its colour
     */
    public function changeTicketTags(int $id, int $projectId, callable $change): ?bool
    {
        return $this->connection->transaction(function () use ($id, $projectId, $change): ?bool {
            $row = $this->connection->table('zp_tickets')
                ->where('id', $id)
                ->where('projectId', $projectId)
                ->where(fn ($query) => $query->whereNull('type')->orWhere('type', '<>', 'milestone'))
                ->lockForUpdate()
                ->first(['tags']);

            if ($row === null) {
                return null;
            }

            $current = (string) ($row->tags ?? '');
            $new = $change($current);
            if ($new === $current) {
                return false;
            }

            $this->connection->table('zp_tickets')
                ->where('id', $id)
                ->update(['tags' => $new, 'modified' => dtHelper()->userNow()->formatDateTimeForDb()]);

            return true;
        });
    }

    /**
     * Patch specific fields on a ticket.
     *
     * Only fields present in PATCHABLE_COLUMNS are included in the update.
     * Non-column fields (e.g. request_parts, saveTicket) are silently ignored.
     *
     * @param  int|string  $id  The ticket ID.
     * @param  array  $params  The fields to update.
     * @return bool Whether any rows were affected.
     */
    public function patchTicket($id, array $params): bool
    {
        // Drop invalid priorities before anything is recorded, so history matches what is written.
        foreach ($params as $key => $value) {
            if (strtolower(DbCore::sanitizeToColumnString($key)) !== 'priority') {
                continue;
            }

            $normalizedPriority = self::normalizePriority($value);
            if ($normalizedPriority === null) {
                unset($params[$key]);
            } else {
                $params[$key] = $normalizedPriority;
            }
        }

        $this->addTicketChange(session('userdata.id'), $id, $params);

        // Match field names case-insensitively, then write the CANONICAL column name.
        // PATCHABLE_COLUMNS is mostly camelCase but 'milestoneid' and 'sortindex' match the real columns, so a
        // caller sending the documented 'milestoneId' fell through the case-sensitive isset()
        // and was silently dropped while the call still reported success (#3692). Resolving to
        // the canonical name (rather than aliasing) also keeps the UPDATE correct on
        // PostgreSQL, where a quoted "milestoneId" would not match the milestoneid column.
        $canonicalColumns = [];
        foreach (array_keys(self::PATCHABLE_COLUMNS) as $column) {
            $canonicalColumns[strtolower($column)] = $column;
        }

        $updates = [];
        foreach ($params as $key => $value) {
            $sanitizedKey = strtolower(DbCore::sanitizeToColumnString($key));

            if (! isset($canonicalColumns[$sanitizedKey])) {
                continue;
            }

            $updates[$canonicalColumns[$sanitizedKey]] = $value;

            if ($sanitizedKey === 'status') {
                TicketStatusUpdated::dispatch(ticketId: (int) $id, status: $value, legacyHook: __FUNCTION__);
            }
        }

        if ($updates === []) {
            return false;
        }

        $updates['modified'] = dtHelper()->userNow()->formatDateTimeForDb();

        return (bool) $this->connection->table('zp_tickets')
            ->where('id', $id)
            ->update($updates);
    }

    /**
     * updateTicket - Update Ticketinformation
     */
    public function updateTicket(array $values, $id): bool
    {
        // Normalize before recording history so the audit row matches the stored value.
        if (array_key_exists('priority', $values)) {
            $values['priority'] = self::normalizePriority($values['priority']) ?? '';
        }

        $updates = [
            'headline' => $values['headline'],
            'type' => $values['type'],
            'description' => $values['description'],
            'projectId' => $values['projectId'],
            'status' => $values['status'],
            'date' => $values['date'],
            'dateToFinish' => $values['dateToFinish'],
            'sprint' => $values['sprint'],
            'storypoints' => $values['storypoints'],
            'priority' => $values['priority'] ?? '',
            'hourRemaining' => $values['hourRemaining'],
            'planHours' => $values['planHours'],
            'tags' => $values['tags'],
            'editorId' => $values['editorId'],
            'editFrom' => $values['editFrom'],
            'editTo' => $values['editTo'],
            'acceptanceCriteria' => $values['acceptanceCriteria'],
            'dependingTicketId' => $values['dependingTicketId'],
            'milestoneid' => $values['milestoneid'],
            'modified' => dtHelper()->userNow()->formatDateTimeForDb(),
        ];

        // Only touch the outcome narrative when the caller sends it — callers that rebuild the
        // full value array (e.g. quickUpdateMilestone) must not wipe a saved outcome.
        if (array_key_exists('outcomeImpact', $values)) {
            $updates['outcomeImpact'] = $values['outcomeImpact'];
        }

        // Background jobs (cron, recurring tasks) have no session user; credit the ticket's author.
        $actingUserId = session('userdata.id') ?? $values['userId'] ?? null;
        $collaborators = $this->normalizeCollaborators($values['collaborators'] ?? [], $values['editorId'] ?? null);

        // One transaction: a failure after the update must not leave the ticket changed with its
        // collaborators deleted, or history rows for a change that never happened (a caller that
        // retries would then repeat the update every time).
        // update() throws on failure; zero affected rows (nothing changed) is still a success.
        $this->connection->transaction(function () use ($id, $values, $updates, $collaborators, $actingUserId): void {
            // History first: it diffs against the row as it was before this update.
            $this->addTicketChange($actingUserId, $id, $values);

            $this->connection->table('zp_tickets')
                ->where('id', $id)
                ->update($updates);

            $this->removeCollaborators($id);

            $this->addCollaborators($id, $collaborators, $actingUserId === null ? null : (int) $actingUserId);
        });

        return true;
    }

    /**
     * Sets a ticket's status (and optionally its kanban sort index).
     *
     * @param  int|string  $ticketId  The ticket id.
     * @param  int|string  $status  The new status key.
     * @param  int  $ticketSorting  Kanban sort index, or -1 to leave it unchanged.
     * @param  string|null  $handler  The kanban card handler (ticket_ID) that triggered the change.
     * @return bool True when a row was written; false when nothing changed.
     */
    public function updateTicketStatus($ticketId, $status, int $ticketSorting = -1, $handler = null): bool
    {
        $updates = [
            'status' => $status,
            'modified' => dtHelper()->userNow()->formatDateTimeForDb(),
        ];

        if ($ticketSorting > -1) {
            $updates['kanbanSortIndex'] = $ticketSorting;
        }

        // Record history and write in one transaction: history compares against the row's
        // pre-update values, and the row lock keeps an overlapping kanban request that is moving
        // the same card out (#3099).
        $written = $this->connection->transaction(function () use ($ticketId, $status, $updates): bool {
            $current = $this->connection->table('zp_tickets')
                ->where('id', $ticketId)
                ->lockForUpdate()
                ->first(['status']);

            if ($current === null) {
                return false;
            }

            $this->addTicketChange(session('userdata.id'), $ticketId, ['status' => $status]);

            return $this->connection->table('zp_tickets')
                ->where('id', $ticketId)
                ->update($updates) > 0;
        });

        if (! $written) {
            return false;
        }

        TicketStatusUpdated::dispatch(ticketId: (int) $ticketId, status: $status, handler: $handler, legacyHook: __FUNCTION__);

        return true;
    }

    /**
     * Finds the kanbanSortIndex that puts a dragged card between the cards it was dropped between.
     *
     * The page may show only part of the column, so the place is found in the whole stored column:
     * right after the nearest card above the drop that is still in it, else right before the nearest
     * one below. When there is no free number at that place, the column's other cards are numbered
     * again with room between them, in the order they already have.
     *
     * @param  int  $ticketId  The dragged card.
     * @param  int  $projectId  The project of the board.
     * @param  int  $status  The column it was dropped into.
     * @param  int[]  $cardsAbove  The cards above it on the page, top to bottom.
     * @param  int[]  $cardsBelow  The cards below it on the page, top to bottom.
     */
    public function makeRoomInKanbanColumn(int $ticketId, int $projectId, int $status, array $cardsAbove, array $cardsBelow): int
    {
        // In the order the board shows them (applySearchSort).
        $column = $this->connection->table('zp_tickets')
            ->where('projectId', $projectId)
            ->where('status', $status)
            ->where('id', '<>', $ticketId)
            ->orderBy('kanbanSortIndex', 'ASC')
            ->orderByDesc('id')
            ->pluck('kanbanSortIndex', 'id')
            ->all();
        $positions = array_flip(array_keys($column));
        $indexes = array_values($column);

        $position = 0;
        foreach (array_reverse($cardsAbove) as $cardId) {
            if (isset($positions[$cardId])) {
                $position = $positions[$cardId] + 1;
                break;
            }
        }
        if ($position === 0) {
            foreach ($cardsBelow as $cardId) {
                if (isset($positions[$cardId])) {
                    $position = $positions[$cardId];
                    break;
                }
            }
        }

        $numbered = ! in_array(null, $indexes, true);
        $above = $position > 0 ? (int) $indexes[$position - 1] : -1;
        if ($numbered && ! isset($indexes[$position])) {
            return $position > 0 ? $above + 100 : 0;
        }
        if ($numbered && $indexes[$position] - $above > 1) {
            return $above + intdiv($indexes[$position] - $above, 2);
        }

        $newIndexes = [];
        foreach ($positions as $cardId => $cardPosition) {
            $newIndex = ($cardPosition < $position ? $cardPosition + 1 : $cardPosition + 2) * 100;
            if ($column[$cardId] !== $newIndex) {
                $newIndexes[$cardId] = $newIndex;
            }
        }
        foreach (array_chunk($newIndexes, 500, true) as $chunk) {
            $cases = implode(' ', array_map(
                fn (int $cardId, int $newIndex): string => 'WHEN '.$cardId.' THEN '.$newIndex,
                array_keys($chunk),
                $chunk
            ));
            // Not a card someone moved to another column in the meantime.
            $this->connection->table('zp_tickets')
                ->whereIn('id', array_keys($chunk))
                ->where('projectId', $projectId)
                ->where('status', $status)
                ->update(['kanbanSortIndex' => $this->connection->raw('CASE id '.$cases.' END')]);
        }

        return ($position + 1) * 100;
    }

    /**
     * Records ticket field changes in the history table.
     * Uses a single batch insert instead of individual inserts per changed field.
     * Values longer than the changeValue column (e.g. a description) are cut to fit:
     * strict databases such as PostgreSQL reject an over-long value instead of truncating it.
     *
     * @param  int  $userId  The user making the change.
     * @param  int  $ticketId  The ticket being changed.
     * @param  array  $values  The new values being applied.
     */
    public function addTicketChange($userId, $ticketId, $values): void
    {
        if (empty($ticketId)) {
            return;
        }

        $fields = [
            'headline' => 'headline',
            'type' => 'type',
            'description' => 'description',
            'project' => 'projectId',
            'priority' => 'priority',
            'deadline' => 'dateToFinish',
            'editors' => 'editorId',
            'fromDate' => 'editFrom',
            'toDate' => 'editTo',
            'staging' => 'staging',
            'production' => 'production',
            'planHours' => 'planHours',
            'status' => 'status',
        ];

        // Only select the columns we actually need to compare, not the entire row
        $trackedColumns = array_unique(array_values($fields));
        $oldValues = $this->connection->table('zp_tickets')
            ->select($trackedColumns)
            ->where('id', $ticketId)
            ->first();

        if (! $oldValues) {
            return;
        }

        $oldValues = (array) $oldValues;
        $now = dtHelper()->dbNow()->formatDateTimeForDb();
        $historyRows = [];

        // Compare tracked fields
        foreach ($fields as $enum => $dbTable) {
            if (
                isset($values[$dbTable]) &&
                isset($oldValues[$dbTable]) &&
                ($oldValues[$dbTable] != $values[$dbTable]) &&
                // Skip genuine "cleared to empty" writes, but STRICTLY — a loose
                // `!= ''` also drops valid falsy values, most importantly
                // status 0 (Done). That silently kept ticket-closures out of
                // zp_tickethistory, so burndown/throughput and the mobile
                // Progress "closed on date" reflection never saw them.
                // (isset() above already excludes null.)
                $values[$dbTable] !== ''
            ) {
                $historyRows[] = [
                    'userId' => $userId,
                    'ticketId' => $ticketId,
                    'changeType' => $enum,
                    'changeValue' => $this->fitHistoryValue($values[$dbTable]),
                    'dateModified' => $now,
                ];
            }
        }

        // Single batch insert instead of N individual inserts
        if ($historyRows !== []) {
            $this->connection->table('zp_tickethistory')->insert($historyRows);
        }
    }

    /**
     * Cuts a history value to the length of the changeValue column, counting characters (not
     * bytes) so a multibyte character is never split. Non-string values (ids, numbers) are short
     * and pass through unchanged.
     *
     * @param  mixed  $value  The new value of a tracked field.
     * @return mixed The value, at most HISTORY_VALUE_MAX_LENGTH characters when it is a string.
     */
    private function fitHistoryValue(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        return mb_substr($value, 0, self::HISTORY_VALUE_MAX_LENGTH);
    }

    /**
     * Status-change history events for a set of tickets within a date range.
     *
     * A general reporting primitive. Every time a ticket's status changes,
     * addTicketChange() writes a zp_tickethistory row (changeType 'status',
     * changeValue = the new status id, userId = who made the change,
     * dateModified = UTC timestamp). This returns those rows for the given
     * tickets over [fromDate, toDate], newest first.
     *
     * Deliberately status-config-agnostic: callers resolve changeValue against
     * their project's status labels to decide which changes count as "to DONE",
     * "to in progress", etc. That keeps this one query reusable across mobile's
     * "done today" reflection, throughput/burndown reporting, and strategy-level
     * progress rollups.
     *
     * @param  int[]  $ticketIds
     * @param  string  $fromDate  inclusive, UTC: 'Y-m-d' (from the start of that day) or 'Y-m-d H:i:s'
     * @param  string  $toDate  inclusive, UTC: 'Y-m-d' (to the end of that day) or 'Y-m-d H:i:s'
     * @return array<int, array{ticketId:int, changeValue:string, userId:int, dateModified:string}>
     */
    public function getStatusChangeEvents(array $ticketIds, string $fromDate, string $toDate): array
    {
        if ($ticketIds === []) {
            return [];
        }

        // A bare date covers the whole day; a full timestamp is used as given.
        $from = strlen($fromDate) === 10 ? $fromDate.' 00:00:00' : $fromDate;
        $to = strlen($toDate) === 10 ? $toDate.' 23:59:59' : $toDate;

        $rows = $this->connection->table('zp_tickethistory')
            ->select('ticketId', 'changeValue', 'userId', 'dateModified')
            ->where('changeType', 'status')
            ->whereIn('ticketId', $ticketIds)
            ->whereBetween('dateModified', [$from, $to])
            ->orderBy('dateModified', 'desc')
            ->get();

        $events = [];
        foreach ($rows as $row) {
            $events[] = (array) $row;
        }

        return $events;
    }

    /**
     * Distinct ids of the tickets whose status changed within [from, to] (inclusive, UTC
     * 'Y-m-d H:i:s') and that could count as the user's work: the user made the change, or the
     * ticket is assigned to them. Starts from history, so it costs the same for someone with a
     * long backlog and returns nothing for an empty week. Access-agnostic on its own: callers load
     * the tickets through an access-scoped query before returning anything.
     *
     * @return array<int, int>
     */
    public function getTicketIdsWithStatusChangesFor(int $userId, string $fromDate, string $toDate): array
    {
        // Uses idx_tickethistory_userId_changeType_dateModified.
        $changedByUser = $this->connection->table('zp_tickethistory')
            ->select('ticketId')
            ->where('changeType', 'status')
            ->where('userId', $userId)
            ->whereBetween('dateModified', [$fromDate, $toDate]);

        // editorId is a varchar: compare it to a string, or MySQL skips idx_tickets_editorId.
        $assignedToUser = $this->connection->table('zp_tickethistory')
            ->select('zp_tickethistory.ticketId')
            ->join('zp_tickets', 'zp_tickets.id', '=', 'zp_tickethistory.ticketId')
            ->where('zp_tickets.editorId', (string) $userId)
            ->where('zp_tickethistory.changeType', 'status')
            ->whereBetween('zp_tickethistory.dateModified', [$fromDate, $toDate]);

        return $changedByUser->union($assignedToUser)
            ->pluck('ticketId')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * Distinct ticket ids the given user COMMENTED on within [from, to]
     * (inclusive, 'Y-m-d'). Access-agnostic on its own — callers must constrain
     * the result to an access-scoped set (e.g. the user's accessible projects)
     * before returning anything, so this never widens visibility. Used by
     * getMyCommentedTicketsForRange for Progress "Supported".
     */
    public function getTicketIdsCommentedByUser(int $userId, string $fromDate, string $toDate): array
    {
        return $this->connection->table('zp_comment')
            ->where('module', 'ticket')
            ->where('userId', $userId)
            ->whereBetween('date', [$fromDate.' 00:00:00', $toDate.' 23:59:59'])
            // moduleId is nullable in the schema; skip NULLs at the query level so
            // (int) NULL doesn't inject a bogus id 0 into the downstream whereIn().
            ->whereNotNull('moduleId')
            ->distinct()
            ->pluck('moduleId')
            ->map(fn ($id): int => (int) $id)
            ->filter() // belt-and-suspenders: drop any 0 (e.g. an empty-string id)
            ->values()
            ->all();
    }

    /**
     * The type and project of each of the given to-dos or milestones, read in batches of 1,000.
     *
     * @param  array<int, int>  $ticketIds
     * @return array<int, array{type: string, projectId: int}> Ticket id => its type and project; ids that don't exist are left out.
     */
    public function getTicketsTypeAndProject(array $ticketIds): array
    {
        $ticketIds = array_values(array_unique(array_filter(array_map(intval(...), $ticketIds), fn (int $id): bool => $id > 0)));
        $tickets = [];
        foreach (array_chunk($ticketIds, 1000) as $chunk) {
            foreach ($this->connection->table('zp_tickets')->whereIn('id', $chunk)->get(['id', 'type', 'projectId']) as $row) {
                $tickets[(int) $row->id] = ['type' => (string) $row->type, 'projectId' => (int) $row->projectId];
            }
        }

        return $tickets;
    }

    /**
     * The status and project of each of the given to-dos or milestones, read in batches of 1,000.
     *
     * @param  array<int, int>  $ticketIds
     * @return array<int, array{status: int, projectId: int}> Ticket id => its status and project; ids that don't exist are left out.
     */
    public function getTicketsStatusAndProject(array $ticketIds): array
    {
        $ticketIds = array_values(array_unique(array_filter(array_map(intval(...), $ticketIds), fn (int $id): bool => $id > 0)));
        $tickets = [];
        foreach (array_chunk($ticketIds, 1000) as $chunk) {
            foreach ($this->connection->table('zp_tickets')->whereIn('id', $chunk)->get(['id', 'status', 'projectId']) as $row) {
                $tickets[(int) $row->id] = ['status' => (int) $row->status, 'projectId' => (int) $row->projectId];
            }
        }

        return $tickets;
    }

    /**
     * The milestones of the given projects, archived ones included, by project. No access check:
     * the caller passes projects the person can open.
     *
     * @param  array<int, int>  $projectIds
     * @return array<int, array<int, string>> Project id => milestone id => its title; projects without milestones are left out.
     */
    public function getMilestoneNames(array $projectIds): array
    {
        $names = [];
        foreach (array_chunk($projectIds, 1000) as $chunk) {
            foreach ($this->connection->table('zp_tickets')->whereIn('projectId', $chunk)->where('type', 'milestone')->get(['id', 'headline', 'projectId']) as $row) {
                $names[(int) $row->projectId][(int) $row->id] = (string) $row->headline;
            }
        }

        return $names;
    }

    /**
     * The project of each of the given to-dos or milestones, read in batches of 1,000.
     *
     * @param  array<int, int>  $ticketIds
     * @return array<int, int> Ticket id => project id; ids that don't exist are left out.
     */
    public function getProjectIdsOfTickets(array $ticketIds): array
    {
        $ticketIds = array_values(array_unique(array_filter(array_map(intval(...), $ticketIds), fn (int $id): bool => $id > 0)));
        $projects = [];
        foreach (array_chunk($ticketIds, 1000) as $chunk) {
            foreach ($this->connection->table('zp_tickets')->whereIn('id', $chunk)->get(['id', 'projectId']) as $row) {
                $projects[(int) $row->id] = (int) $row->projectId;
            }
        }

        return $projects;
    }

    /**
     * Ticket rows for the given ids, constrained to the given projects (the
     * caller's access boundary). One row per ticket with the fields mobile
     * user-ticket consumers expect (id, headline, projectId, projectName,
     * editorId, userId, status, dateToFinish). Returns raw rows — no resolved
     * statusLabel/statusClass. Used by getMyCommentedTicketsForRange.
     */
    public function getTicketsByIdsWithinProjects(array $ticketIds, array $projectIds): array
    {
        if ($ticketIds === [] || $projectIds === []) {
            return [];
        }

        $rows = $this->connection->table('zp_tickets')
            ->leftJoin('zp_projects', 'zp_tickets.projectId', '=', 'zp_projects.id')
            ->select(
                'zp_tickets.id',
                'zp_tickets.headline',
                'zp_tickets.projectId',
                'zp_tickets.editorId',
                'zp_tickets.userId',
                'zp_tickets.status',
                'zp_tickets.dateToFinish',
                'zp_projects.name as projectName',
            )
            ->whereIn('zp_tickets.id', $ticketIds)
            ->whereIn('zp_tickets.projectId', $projectIds)
            // "Supported" is a task surface — exclude milestones the same way the
            // other mobile user-ticket queries do, so a comment on a milestone
            // doesn't surface a milestone row here.
            ->where('zp_tickets.type', '<>', 'milestone')
            // Stable, deterministic order (DB default order is unspecified).
            ->orderBy('zp_tickets.dateToFinish')
            ->orderBy('zp_tickets.id')
            ->get();

        return array_map(fn ($row): array => (array) $row, $rows->all());
    }

    /**
     * Get all tasks (and optionally subtasks) that belong to a milestone
    /**
     * Get all tasks (and optionally subtasks) that belong to a milestone
     *
     * @param  int  $milestoneId  The milestone ID
     * @param  int|null  $projectId  The project ID (defaults to current project)
     * @return array Array of tickets
     */
    public function getTasksByMilestone(int $milestoneId, ?int $projectId = null): array
    {
        $projectId ??= session('currentProject');

        $results = $this->connection->table('zp_tickets')
            ->where('milestoneid', $milestoneId)
            ->where('projectId', $projectId)
            ->orderBy('sortindex', 'ASC')
            ->orderBy('id', 'DESC')
            ->get();

        return array_map(fn ($item): array => (array) $item, $results->toArray());
    }

    /**
     * Get all subtasks that have a parent task
     *
     * @param  int  $parentTicketId  The parent ticket ID
     * @return array Array of subtasks
     */
    public function getSubtasksByParent(int $parentTicketId): array
    {
        $results = $this->connection->table('zp_tickets')
            ->where('dependingTicketId', $parentTicketId)
            ->orderBy('sortindex', 'ASC')
            ->orderBy('id', 'DESC')
            ->get();

        return array_map(fn ($item): array => (array) $item, $results->toArray());
    }

    /**
     * Run a write while holding the ticket locks shared by deletion and timesheet writes.
     *
     * @template T
     *
     * @param  non-empty-list<int>  $ticketIds
     * @param  Closure(): T  $write
     * @return T|null Null if any ticket no longer exists.
     */
    public function withLockedTickets(array $ticketIds, Closure $write): mixed
    {
        return $this->connection->transaction(function () use ($ticketIds, $write) {
            $locked = $this->connection->table('zp_tickets')
                ->whereIn('id', $ticketIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id']);

            return $locked->count() === count($ticketIds) ? $write() : null;
        });
    }

    /**
     * delTicket - delete a Ticket and all dependencies
     */
    public function delticket($id): bool
    {
        $this->removeCollaborators((int) $id);

        $this->connection->table('zp_tickets')
            ->where('id', $id)
            ->delete();

        return true;
    }

    /**
     * @return true
     */
    public function delMilestone($id): bool
    {
        // Clear milestoneid from tickets
        $this->connection->table('zp_tickets')
            ->where('milestoneid', $id)
            ->update([
                'milestoneid' => '',
                'modified' => dtHelper()->userNow()->formatDateTimeForDb(),
            ]);

        // Clear milestoneId from canvas items. It's a text column there, with a capital I.
        $this->connection->table('zp_canvas_items')
            ->where('milestoneId', (string) $id)
            ->update(['milestoneId' => '']);

        // Delete the milestone
        $this->connection->table('zp_tickets')
            ->where('id', $id)
            ->delete();

        return true;
    }

    /**
     * Adds collaborators to a ticket using a single batch insert.
     *
     * @param  int  $ticketId  The ID of the ticket.
     * @param  array  $collaborators  An array of user IDs to add as collaborators.
     * @param  int|null  $createdBy  The ID of the user adding the collaborators (null when no user is acting, e.g. cron).
     * @return bool Returns true if the operation is successful.
     */
    public function addCollaborators(int $ticketId, array $collaborators, ?int $createdBy): bool
    {
        $collaborators = $this->normalizeCollaborators($collaborators);

        if ($collaborators === []) {
            return true;
        }

        $now = dtHelper()->dbNow()->formatDateTimeForDb(); // UTC, not the request user's tz
        $rows = array_map(fn ($userId): array => [
            'entityA' => $ticketId,
            'entityAType' => 'Ticket',
            'entityB' => $userId,
            'entityBType' => 'User',
            'relationship' => EntityRelationshipEnum::Collaborator->value,
            'createdOn' => $now,
            'createdBy' => $createdBy,
        ], $collaborators);

        // Single batch insert instead of N individual inserts
        $this->connection->table('zp_entity_relationship')->insert($rows);

        return true;
    }

    /**
     * Retrieves all collaborators for a ticket.
     *
     * @param  int  $ticketId  The ID of the ticket.
     * @return array An array of user IDs who are collaborators.
     */
    public function getCollaborators(int $ticketId): array
    {
        return $this->connection->table('zp_entity_relationship')
            ->select('entityB AS userId')
            ->where('entityA', $ticketId)
            ->where('entityAType', 'Ticket')
            ->where('entityBType', 'User')
            ->where('relationship', EntityRelationshipEnum::Collaborator->value)
            ->pluck('userId')
            ->map(fn ($userId): int => (int) $userId)
            ->unique()
            ->values()
            ->toArray();
    }

    /**
     * Retrieves collaborators for multiple tickets in a single query.
     *
     * @param  array<int, int|string>  $ticketIds
     * @return array<int, array<int, int>>
     */
    public function getCollaboratorsByTicketIds(array $ticketIds): array
    {
        $ticketIds = array_values(array_filter(array_map(intval(...), $ticketIds)));

        if ($ticketIds === []) {
            return [];
        }

        $rows = $this->connection->table('zp_entity_relationship')
            ->select(['entityA', 'entityB'])
            ->whereIn('entityA', $ticketIds)
            ->where('entityAType', 'Ticket')
            ->where('entityBType', 'User')
            ->where('relationship', EntityRelationshipEnum::Collaborator->value)
            ->orderBy('entityA')
            ->orderBy('entityB')
            ->get();

        $collaboratorsByTicket = [];

        foreach ($rows as $row) {
            $ticketId = (int) $row->entityA;
            $userId = (int) $row->entityB;
            $collaboratorsByTicket[$ticketId] ??= [];
            if (! in_array($userId, $collaboratorsByTicket[$ticketId], true)) {
                $collaboratorsByTicket[$ticketId][] = $userId;
            }
        }

        return $collaboratorsByTicket;
    }

    /**
     * Removes all collaborators from a ticket.
     *
     * @param  int  $ticketId  The ID of the ticket.
     * @return bool Returns true if the operation is successful.
     */
    public function removeCollaborators(int $ticketId): bool
    {
        return $this->connection->table('zp_entity_relationship')
            ->where('entityA', $ticketId)
            ->where('entityAType', 'Ticket')
            ->where('entityBType', 'User')
            ->where('relationship', EntityRelationshipEnum::Collaborator->value)
            ->delete() > 0;
    }

    /**
     * Normalize collaborator user IDs before relationship reads/writes.
     *
     * @param  array<int, mixed>  $collaborators
     * @return array<int, int>
     */
    private function normalizeCollaborators(array $collaborators, mixed $editorId = null): array
    {
        $editorId = (int) $editorId;
        $normalized = [];

        foreach ($collaborators as $userId) {
            $userId = (int) $userId;

            if ($userId <= 0 || ($editorId > 0 && $userId === $editorId)) {
                continue;
            }

            $normalized[$userId] = $userId;
        }

        return array_values($normalized);
    }

    /**
     * Bulk update sortindex values for multiple tickets in a single transaction.
     *
     * @param  array<int, int>  $updates  Associative array of ticketId => sortIndex
     * @return bool True on success, false on failure
     */
    public function bulkUpdateSortIndex(array $updates): bool
    {
        if ($updates === []) {
            return true;
        }

        try {
            $this->connection->beginTransaction();

            foreach ($updates as $ticketId => $sortIndex) {
                $this->connection->table('zp_tickets')
                    ->where('id', (int) $ticketId)
                    ->update([
                        'sortindex' => (int) $sortIndex,
                        'modified' => dtHelper()->userNow()->formatDateTimeForDb(),
                    ]);
            }

            $this->connection->commit();

            return true;
        } catch (\Exception $e) {
            $this->connection->rollBack();
            \Illuminate\Support\Facades\Log::error($e);

            return false;
        }
    }
}

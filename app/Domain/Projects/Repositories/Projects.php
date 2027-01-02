<?php

namespace Leantime\Domain\Projects\Repositories;

use DateInterval;
use DatePeriod;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Leantime\Core\Auth\AccountStatus;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Configuration\Environment;
use Leantime\Core\Db\DatabaseHelper;
use Leantime\Core\Db\Db as DbCore;
use Leantime\Core\Events\DispatchesEvents as EventhelperCore;
use Leantime\Core\Modules\Contracts\StoresProjectModules;
use Leantime\Core\Support\Avatarcreator;
use Leantime\Domain\Auth\Models\Roles;
use Leantime\Domain\Comments\Enums\CommentKind;
use Leantime\Domain\Users\Repositories\Users as UserRepository;

class Projects implements StoresProjectModules
{
    use EventhelperCore;

    public string $name = '';

    public int $id = 0; // WAS: '';

    public int $clientId = 0;

    public object $result; // WAS: = '';

    /**
     * @var array state for projects
     */
    public array $state = [0 => 'OPEN', 1 => 'CLOSED', null => 'OPEN'];

    private ConnectionInterface $connection;

    public function __construct(
        protected Environment $config,
        protected DbCore $db,
        protected Avatarcreator $avatarcreator,
        protected DatabaseHelper $dbHelper
    ) {
        $this->config = $config;
        $this->db = $db;
        $this->connection = $db->getConnection();
    }

    /**
     * getAll - get all projects open and closed
     */
    public function getAll(bool $showClosedProjects = false): array
    {
        $query = $this->connection->table('zp_projects as project')
            ->select([
                'project.id',
                'project.name',
                'project.clientId',
                'project.hourBudget',
                'project.dollarBudget',
                'project.state',
                'project.type',
                'project.modified',
                'client.name as clientName',
                'client.id as clientId',
                'project.start',
                'project.end',
            ])
            ->leftJoin('zp_clients as client', 'project.clientId', '=', 'client.id');

        if ($showClosedProjects === false) {
            $query->where(function ($q): void {
                $q->whereNull('project.state')
                    ->orWhere('project.state', '<>', -1);
            });
        }

        $query->groupBy([
            'project.id',
            'project.name',
            'project.clientId',
            'project.hourBudget',
            'project.dollarBudget',
            'project.state',
            'project.type',
            'project.modified',
            'client.name',
            'client.id',
            'project.start',
            'project.end',
        ])
            ->orderBy('clientName')
            ->orderBy('project.name');

        $results = $query->get();

        // Get project IDs for fetching latest comment statuses
        $projectIds = $results->pluck('id')->toArray();

        // Fetch latest comment status per project using a separate query
        $latestComments = [];
        if (! empty($projectIds)) {
            $comments = $this->connection->table('zp_comment')
                ->select('moduleId', 'status', 'date')
                ->where('module', 'project')
                ->whereIn('moduleId', $projectIds)
                ->where(fn ($query) => CommentKind::excludeFrom($query, 'status'))
                ->orderByDesc('date')
                ->get();

            // Group by moduleId and take only the first (latest) per project
            foreach ($comments as $comment) {
                $latestComments[$comment->moduleId] ??= $comment->status;
            }
        }

        // Merge comment status into results
        return $results->map(function ($item) use ($latestComments): array {
            $arr = (array) $item;
            $arr['status'] = $latestComments[$arr['id']] ?? null;

            return $arr;
        })->toArray();
    }

    /**
     * Get projects by type
     *
     * @param  string  $type  The project type (project, strategy, program)
     * @return array Projects of the specified type
     */
    public function getProjectsByType(string $type): array
    {
        $query = $this->connection->table('zp_projects as project')
            ->select([
                'project.id',
                'project.name',
                'project.clientId',
                'project.hourBudget',
                'project.dollarBudget',
                'project.state',
                'project.type',
                'project.modified',
                'client.name as clientName',
                'client.id as clientId',
                'project.start',
                'project.end',
            ])
            ->leftJoin('zp_clients as client', 'project.clientId', '=', 'client.id')
            ->where('project.type', $type)
            ->groupBy([
                'project.id',
                'project.name',
                'project.clientId',
                'project.hourBudget',
                'project.dollarBudget',
                'project.state',
                'project.type',
                'project.modified',
                'client.name',
                'client.id',
                'project.start',
                'project.end',
            ])
            ->orderBy('clientName')
            ->orderBy('project.name');

        $results = $query->get();

        // Get project IDs for fetching latest comment statuses
        $projectIds = $results->pluck('id')->toArray();

        // Fetch latest comment status per project using a separate query
        $latestComments = [];
        if (! empty($projectIds)) {
            $comments = $this->connection->table('zp_comment')
                ->select('moduleId', 'status', 'date')
                ->where('module', 'project')
                ->whereIn('moduleId', $projectIds)
                ->where(fn ($query) => CommentKind::excludeFrom($query, 'status'))
                ->orderByDesc('date')
                ->get();

            foreach ($comments as $comment) {
                $latestComments[$comment->moduleId] ??= $comment->status;
            }
        }

        // Merge comment status into results
        return $results->map(function ($item) use ($latestComments): array {
            $arr = (array) $item;
            $arr['status'] = $latestComments[$arr['id']] ?? null;

            return $arr;
        })->toArray();
    }

    /**
     * The people a task or milestone belongs to, as stored: its creator and its assignee.
     * Both live in zp_tickets.
     *
     * @return array<int>
     */
    public function getTicketPeopleIds(int $ticketId): array
    {
        $row = $this->connection->table('zp_tickets')->where('id', $ticketId)->first(['userId', 'editorId']);

        return $row ? self::peopleIds([$row->userId ?? null, $row->editorId ?? null]) : [];
    }

    /**
     * The stored people of many tasks or milestones at once (creator and assignee), read in
     * batches, so a summary of a large import doesn't query once per item.
     *
     * @param  array<int, int>  $ticketIds
     * @return array<int, array<int>> Ticket id => people; tickets that don't exist are left out.
     */
    public function getTicketsPeopleIds(array $ticketIds): array
    {
        $people = [];
        $ticketIds = array_values(array_unique(array_filter(array_map(intval(...), $ticketIds), fn (int $id): bool => $id > 0)));

        foreach (array_chunk($ticketIds, 1000) as $chunk) {
            $rows = $this->connection->table('zp_tickets')->whereIn('id', $chunk)->get(['id', 'userId', 'editorId']);
            foreach ($rows as $row) {
                $people[(int) $row->id] = self::peopleIds([$row->userId ?? null, $row->editorId ?? null]);
            }
        }

        return $people;
    }

    /**
     * The assignee of many tasks or milestones at once, as stored, read in batches.
     *
     * @param  array<int, int>  $ticketIds
     * @return array<int, int> Ticket id => assignee id (0 when unassigned); tickets that don't exist are left out.
     */
    public function getTicketsAssignees(array $ticketIds): array
    {
        $assignees = [];
        $ticketIds = array_values(array_unique(array_filter(array_map(intval(...), $ticketIds), fn (int $id): bool => $id > 0)));

        foreach (array_chunk($ticketIds, 1000) as $chunk) {
            foreach ($this->connection->table('zp_tickets')->whereIn('id', $chunk)->get(['id', 'editorId']) as $row) {
                $assignees[(int) $row->id] = (int) ($row->editorId ?? 0);
            }
        }

        return $assignees;
    }

    /**
     * The people a board item belongs to, as stored: its author and, for goals, its
     * assignee. Items of every board (ideas, goals, blueprints) live in zp_canvas_items.
     *
     * @return array<int>
     */
    public function getBoardItemPeopleIds(int $itemId): array
    {
        $row = $this->connection->table('zp_canvas_items')->where('id', $itemId)->first(['author', 'assignedTo']);

        return $row ? self::peopleIds([$row->author ?? null, $row->assignedTo ?? null]) : [];
    }

    /**
     * @param  array<int, mixed>  $values  Stored user id columns ('', null or 0 when unset).
     * @return array<int>
     */
    private static function peopleIds(array $values): array
    {
        $ids = [];
        foreach ($values as $value) {
            $id = is_numeric($value) ? (int) $value : 0;
            if ($id > 0 && ! in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * Gets all users that have access to a project.
     * For direct access only set the teamOnly flag to true
     */
    public function getUsersAssignedToProject($id, $includeApiUsers = false): array|bool
    {
        $query = $this->connection->table('zp_relationuserproject')
            ->select([
                'zp_user.id',
                'zp_user.firstname',
                'zp_user.lastname',
                'zp_user.username',
                'zp_user.notifications',
                'zp_user.profileId',
                'zp_user.jobTitle',
                'zp_user.source',
                'zp_user.status',
                'zp_user.modified',
                'zp_user.role',
                'zp_relationuserproject.projectRole',
            ])
            ->distinct()
            ->leftJoin('zp_user', 'zp_relationuserproject.userId', '=', 'zp_user.id')
            ->leftJoin('zp_projects', 'zp_relationuserproject.projectId', '=', 'zp_projects.id')
            ->where('zp_relationuserproject.projectId', $id)
            ->whereNotNull('zp_user.id');

        if ($includeApiUsers === false) {
            $query->where(function ($q): void {
                $q->whereNull('zp_user.source')
                    ->orWhere('zp_user.source', '<>', 'api');
            });
        }

        $query->orderBy('zp_user.lastname');

        $results = $query->get();

        // Post-process to use firstname if available, otherwise username
        return $results->map(function ($item): array {
            $arr = (array) $item;
            $arr['firstname'] = $arr['firstname'] ?? $arr['username'];

            return $arr;
        })->toArray();
    }

    /**
     * Gets all users that can access a project, honoring the project's access level.
     *
     * Directly assigned users are always included. On top of that the project's
     * psettings widen the set: 'all' adds every active user, 'clients' adds the
     * active users of the project's client. This mirrors isUserAssignedToProject(),
     * which grants those users access — they must therefore also be offered in
     * assignee dropdowns (#3331).
     *
     * @param  int  $id  The ID of the project.
     * @param  bool  $includeApiUsers  Whether to include API service-account users.
     * @return array The users with access to the project.
     */
    public function getUsersWithAccessToProject($id, $includeApiUsers = false): array
    {
        $project = $this->getProject($id);
        if ($project === false) {
            return [];
        }

        $query = $this->connection->table('zp_user')
            ->select([
                'zp_user.id',
                'zp_user.firstname',
                'zp_user.lastname',
                'zp_user.username',
                'zp_user.notifications',
                'zp_user.profileId',
                'zp_user.jobTitle',
                'zp_user.source',
                'zp_user.status',
                'zp_user.modified',
                'zp_user.role',
                'zp_relationuserproject.projectRole',
            ])
            ->distinct()
            ->leftJoin('zp_relationuserproject', function ($join) use ($id): void {
                $join->on('zp_user.id', '=', 'zp_relationuserproject.userId')
                    ->where('zp_relationuserproject.projectId', '=', $id);
            })
            ->where(function ($q) use ($project): void {
                $q->whereNotNull('zp_relationuserproject.userId');

                if (($project['psettings'] ?? '') == 'all') {
                    $q->orWhereIn('zp_user.status', AccountStatus::ACTIVE_VALUES);
                } elseif (($project['psettings'] ?? '') == 'clients') {
                    $q->orWhere(function ($q2) use ($project): void {
                        $q2->whereIn('zp_user.status', AccountStatus::ACTIVE_VALUES)
                            ->where('zp_user.clientId', $project['clientId']);
                    });
                }
            });

        if ($includeApiUsers === false) {
            $query->where(function ($q): void {
                $q->whereNull('zp_user.source')
                    ->orWhere('zp_user.source', '<>', 'api');
            });
        }

        $results = $query->orderBy('zp_user.lastname')->get();

        return $results->map(function ($item): array {
            $arr = (array) $item;
            $arr['firstname'] = $arr['firstname'] ?? $arr['username'];

            return $arr;
        })->toArray();
    }

    /**
     * Retrieves the relationship of users assigned to a specific project.
     *
     * @param  int  $id  The ID of the project.
     * @param  bool  $includeApiUsers  Flag to determine whether to include API users. Default is false.
     * @return array|bool Returns an array of users assigned to the project or false on failure.
     *
     * @Deprecated
     */
    public function getProjectUserRelation($id, $includeApiUsers = false): array|bool
    {
        return $this->getUsersAssignedToProject($id, $includeApiUsers);
    }

    /**
     * The shared "user can reach this project" predicate used by both
     * getUserProjects('all') and getProjectsUserHasAccessTo(): the user is a
     * member, the project is public (psettings='all'), or the user is an
     * admin/owner (role that sees all projects, resolved via the requestingUser join each caller
     * already applies). The client-shared case differs between callers
     * (own-client column vs a passed client id), so each passes its own
     * $clientClause. Centralising this stops the two access paths from drifting
     * — the drift that previously left the sidebar empty while the switcher worked.
     *
     * @param  \Illuminate\Database\Query\Builder  $q  The where-group builder.
     * @param  int  $userId  The user whose access is being evaluated.
     * @param  callable  $clientClause  Applies the caller-specific psettings='clients' match.
     */
    private function accessibleProjectPredicate($q, int $userId, callable $clientClause): void
    {
        $q->where('relation.userId', $userId)
            ->orWhere('project.psettings', 'all')
            ->orWhere($clientClause)
            ->orWhereIn('requestingUser.role', Roles::keysThatSeeAllProjects());
    }

    /**
     * Ids of every project the user may access (same rule as getUserProjects with
     * accessStatus 'all'), without the joins and grouping the full project rows need.
     * Built for callers that only scope another query, such as global search.
     *
     * @param  int  $userId  The user whose access is evaluated.
     * @param  string  $projectStatus  'open' (default), 'closed' or 'all'.
     * @return int[] Project ids; empty when the user can access nothing.
     */
    public function getAccessibleProjectIds(int $userId, string $projectStatus = 'open'): array
    {
        $query = $this->connection->table('zp_projects as project')
            ->leftJoin('zp_relationuserproject as relation', function ($join) use ($userId): void {
                $join->on('project.id', '=', 'relation.projectId')
                    ->where('relation.userId', $userId);
            })
            ->leftJoin('zp_user as requestingUser', function ($join) use ($userId): void {
                $join->on('requestingUser.id', '=', $this->connection->raw((int) $userId));
            })
            ->where(function ($q): void {
                $q->where('project.active', '>', -1)
                    ->orWhereNull('project.active');
            })
            ->where(function ($q) use ($userId): void {
                $this->accessibleProjectPredicate($q, $userId, function ($q2): void {
                    $q2->where('project.psettings', 'clients')
                        ->whereColumn('project.clientId', 'requestingUser.clientId');
                });
            });

        if ($projectStatus === 'open') {
            $query->where(function ($q): void {
                $q->where('project.state', '<>', -1)
                    ->orWhereNull('project.state');
            });
        } elseif ($projectStatus === 'closed') {
            $query->where('project.state', -1);
        }

        return array_map(intval(...), $query->distinct()->pluck('project.id')->all());
    }

    public function getUserProjects(int $userId, string $projectStatus = 'all', ?int $clientId = null, string $accessStatus = 'assigned', string $projectTypes = 'all'): false|array
    {
        $query = $this->connection->table('zp_projects as project')
            ->select([
                'project.id',
                'project.name',
                'project.details',
                'project.clientId',
                'project.state',
                'project.hourBudget',
                'project.dollarBudget',
                'project.type',
                'project.parent',
                'project.modified',
                'project.start',
                'project.end',
                'client.name as clientName',
                'client.id as clientId',
                'parent.id as parentId',
                'parent.name as parentName',
            ])
            ->selectRaw('CASE WHEN favorite.id IS NULL THEN false ELSE true END as '.$this->dbHelper->wrapColumn('isFavorite'))
            // Only this person's membership. Joining every member multiplied the rows by the size of the team.
            ->leftJoin('zp_relationuserproject as relation', function ($join) use ($userId): void {
                $join->on('project.id', '=', 'relation.projectId')
                    ->where('relation.userId', $userId);
            })
            ->leftJoin('zp_projects as parent', 'parent.id', '=', 'project.parent')
            ->leftJoin('zp_clients as client', 'project.clientId', '=', 'client.id')
            ->leftJoin('zp_reactions as favorite', function ($join) use ($userId): void {
                $join->on('project.id', '=', 'favorite.moduleId')
                    ->where('favorite.module', 'project')
                    ->where('favorite.reaction', 'favorite')
                    ->where('favorite.userId', $userId);
            })
            ->leftJoin('zp_user as requestingUser', function ($join) use ($userId): void {
                $join->on('requestingUser.id', '=', $this->connection->raw((int) $userId));
            })
            ->where(function ($q): void {
                $q->where('project.active', '>', -1)
                    ->orWhereNull('project.active');
            });

        // All Projects this user has access to
        if ($accessStatus === 'all') {
            $query->where(function ($q) use ($userId): void {
                // Client-shared case here matches the requesting user's own client.
                $this->accessibleProjectPredicate($q, $userId, function ($q2): void {
                    $q2->where('project.psettings', 'clients')
                        ->whereColumn('project.clientId', 'requestingUser.clientId');
                });
            });
        } elseif ($accessStatus === 'clients') {
            $query->where(function ($q) use ($userId): void {
                $q->where('relation.userId', $userId)
                    ->orWhere(function ($q2): void {
                        $q2->where('project.psettings', 'clients')
                            ->whereColumn('project.clientId', 'requestingUser.clientId');
                    });
            });
        } else {
            $query->where('relation.userId', $userId);
        }

        if ($projectStatus === 'open') {
            $query->where(function ($q): void {
                $q->where('project.state', '<>', -1)
                    ->orWhereNull('project.state');
            });
        } elseif ($projectStatus === 'closed') {
            $query->where('project.state', -1);
        }

        if ($clientId != '' && $clientId != null && $clientId > 0) {
            $query->where('project.clientId', $clientId);
        }

        if ($projectTypes !== 'all' && $projectTypes !== 'project') {
            $types = explode(',', $projectTypes);
            $query->whereIn('project.type', $types);
        }

        if ($projectTypes === 'project') {
            $query->where(function ($q): void {
                $q->where('project.type', 'project')
                    ->orWhereNull('project.type');
            });
        }

        $query->groupBy([
            'project.id',
            'project.name',
            'project.details',
            'project.clientId',
            'project.state',
            'project.hourBudget',
            'project.dollarBudget',
            'project.type',
            'project.parent',
            'project.modified',
            'project.start',
            'project.end',
            'client.name',
            'client.id',
            'parent.id',
            'parent.name',
            'favorite.id',
        ])
            ->orderBy('clientName')
            ->orderBy('project.name');

        $results = $query->get();

        return array_map(fn ($item): array => (array) $item, $results->toArray());
    }

    // This populates the projects show all tab and shows users all the projects that they could access
    public function getProjectsUserHasAccessTo($userId, string $status = 'all', int $clientId = 0): false|array
    {
        $query = $this->connection->table('zp_projects as project')
            ->select([
                'project.id',
                'project.name',
                'project.clientId',
                'project.state',
                'project.hourBudget',
                'project.dollarBudget',
                'project.type',
                'project.parent',
                'project.modified',
                'client.name as clientName',
                'client.id as clientId',
            ])
            ->selectRaw('CASE WHEN favorite.id IS NULL THEN false ELSE true END as '.$this->dbHelper->wrapColumn('isFavorite'))
            // Only this person's membership. Joining every member multiplied the rows by the size of the team.
            ->leftJoin('zp_relationuserproject as relation', function ($join) use ($userId): void {
                $join->on('project.id', '=', 'relation.projectId')
                    ->where('relation.userId', $userId);
            })
            ->leftJoin('zp_clients as client', 'project.clientId', '=', 'client.id')
            ->leftJoin('zp_reactions as favorite', function ($join) use ($userId): void {
                $join->on('project.id', '=', 'favorite.moduleId')
                    ->where('favorite.module', 'project')
                    ->where('favorite.reaction', 'favorite')
                    ->where('favorite.userId', $userId);
            })
            // Join the requesting user so their role can grant blanket access
            // (admins/owners see every project), mirroring getUserProjects().
            ->leftJoin('zp_user as requestingUser', function ($join) use ($userId): void {
                $join->on('requestingUser.id', '=', $this->connection->raw((int) $userId));
            })
            ->where(function ($q) use ($userId, $clientId): void {
                // Client-shared case here matches a passed client id.
                $this->accessibleProjectPredicate($q, $userId, function ($q2) use ($clientId): void {
                    $q2->where('project.psettings', 'clients')
                        ->where('project.clientId', $clientId);
                });
            })
            ->where(function ($q): void {
                $q->where('project.active', '>', -1)
                    ->orWhereNull('project.active');
            });

        if ($status === 'open') {
            $query->where(function ($q): void {
                $q->where('project.state', '<>', -1)
                    ->orWhereNull('project.state');
            });
        } elseif ($status === 'closed') {
            $query->where('project.state', -1);
        }

        $query->groupBy([
            'project.id',
            'project.name',
            'project.clientId',
            'project.state',
            'project.hourBudget',
            'project.dollarBudget',
            'project.type',
            'project.parent',
            'project.modified',
            'client.name',
            'client.id',
            'favorite.id',
        ])
            ->orderBy('clientName')
            ->orderBy('project.name');

        $results = $query->get();

        return array_map(fn ($item): array => (array) $item, $results->toArray());
    }

    /**
     * @return int|mixed
     */
    public function getNumberOfProjects($clientId = null, $type = null): mixed
    {
        $query = $this->connection->table('zp_projects')
            ->where('id', '>', 0);

        if ($clientId != null && is_numeric($clientId)) {
            $query->where('clientId', $clientId);
        }

        if ($type != null) {
            $query->where('type', $type);
        }

        return $query->count();
    }

    /**
     * Every project of a client (id and name), whatever its state or active flag.
     *
     * Unlike getClientProjects(), this does not skip projects with active <= -1: deleting a client
     * must take all of its projects with it, so none is left pointing at a client that's gone.
     *
     * @param  int  $clientId  The client id
     * @return array<int, array{id: int, name: string}> The client's projects, by name
     */
    public function getAllProjectsOfClient(int $clientId): array
    {
        return $this->connection->table('zp_projects')
            ->select(['id', 'name'])
            ->where('clientId', $clientId)
            ->orderBy('name')
            ->get()
            ->map(fn ($project): array => ['id' => (int) $project->id, 'name' => (string) $project->name])
            ->all();
    }

    // Get all open user projects /param: open, closed, all

    public function getClientProjects($clientId): false|array
    {
        $results = $this->connection->table('zp_projects as project')
            ->select([
                'project.id',
                'project.name',
                'project.clientId',
                'project.hourBudget',
                'project.dollarBudget',
                'project.state',
                'project.modified',
                'project.type',
                'client.name as clientName',
                'client.id as clientId',
            ])
            ->leftJoin('zp_clients as client', 'project.clientId', '=', 'client.id')
            ->where(function ($q): void {
                $q->where('project.active', '>', -1)
                    ->orWhereNull('project.active');
            })
            ->where('clientId', $clientId)
            ->groupBy([
                'project.id',
                'project.name',
                'project.clientId',
                'project.hourBudget',
                'project.dollarBudget',
                'project.state',
                'project.modified',
                'project.type',
                'client.name',
                'client.id',
            ])
            ->orderBy('clientName')
            ->orderBy('project.name')
            ->get();

        return array_map(fn ($item): array => (array) $item, $results->toArray());
    }

    public function getProjectTickets($projectId): false|array
    {
        $results = $this->connection->table('zp_tickets')
            ->select([
                'zp_tickets.id',
                'zp_tickets.headline',
                'zp_tickets.editFrom',
                'zp_tickets.editTo',
                'zp_user.firstname',
                'zp_user.lastname',
            ])
            ->leftJoin('zp_user', function ($join): void {
                $join->on('zp_tickets.editorId', '=', $this->connection->raw($this->dbHelper->castAs($this->dbHelper->wrapColumn('zp_user.id'), 'text')));
            })
            ->where('projectId', $projectId)
            ->orderBy('zp_tickets.editFrom')
            ->get();

        return array_map(fn ($item): array => (array) $item, $results->toArray());
    }

    /**
     * getProject - get one project
     */
    public function getProject($id): array|bool
    {
        $userId = session('userdata.id');

        $result = $this->connection->table('zp_projects')
            ->select([
                'zp_projects.id',
                'zp_projects.name',
                'zp_projects.clientId',
                'zp_projects.details',
                'zp_projects.state',
                'zp_projects.hourBudget',
                'zp_projects.dollarBudget',
                'zp_projects.psettings',
                'zp_projects.avatar',
                'zp_projects.cover',
                'zp_projects.type',
                'zp_projects.parent',
                'zp_projects.modified',
                'zp_clients.name as clientName',
                'zp_projects.start',
                'zp_projects.end',
            ])
            ->selectRaw('CASE WHEN favorite.id IS NULL THEN false ELSE true END as '.$this->dbHelper->wrapColumn('isFavorite'))
            ->leftJoin('zp_clients', 'zp_projects.clientId', '=', 'zp_clients.id')
            ->leftJoin('zp_reactions as favorite', function ($join) use ($userId): void {
                $join->on('zp_projects.id', '=', 'favorite.moduleId')
                    ->where('favorite.module', 'project')
                    ->where('favorite.reaction', 'favorite')
                    ->where('favorite.userId', $userId);
            })
            ->leftJoin('zp_user as requestingUser', function ($join) use ($userId): void {
                $join->on('requestingUser.id', '=', $this->connection->raw((int) $userId));
            })
            ->where('zp_projects.id', $id)
            ->groupBy([
                'zp_projects.id',
                'zp_projects.name',
                'zp_projects.clientId',
                'zp_projects.details',
                'zp_projects.state',
                'zp_projects.hourBudget',
                'zp_projects.dollarBudget',
                'zp_projects.psettings',
                'zp_projects.avatar',
                'zp_projects.cover',
                'zp_projects.type',
                'zp_projects.parent',
                'zp_projects.modified',
                'zp_clients.name',
                'zp_projects.start',
                'zp_projects.end',
                'favorite.id',
            ])
            ->limit(1)
            ->first();

        return $result ? (array) $result : false;
    }

    public function getProjectBookedHours($id): array|bool
    {
        $result = $this->connection->table('zp_tickets')
            ->selectRaw($this->dbHelper->wrapColumn('zp_tickets.projectId').', SUM(zp_timesheets.hours) AS '.$this->dbHelper->wrapColumn('totalHours'))
            ->join('zp_timesheets', 'zp_timesheets.ticketId', '=', 'zp_tickets.id')
            ->where('projectId', $id)
            ->first();

        return $result ? (array) $result : false;
    }

    public function recursive_array_search($needle, $haystack): false|int|string
    {
        foreach ($haystack as $key => $value) {
            $current_key = $key;
            if ($needle === $value or (is_array($value) && $this->recursive_array_search($needle, $value) !== false)) {
                return $current_key;
            }
        }

        return false;
    }

    public function getProjectBookedHoursArray($id): array|bool
    {
        $wrappedWorkDate = $this->dbHelper->wrapColumn('workDate');
        $dateFormatSql = match ($this->dbHelper->getDriverName()) {
            'mysql' => "DATE_FORMAT(zp_timesheets.{$wrappedWorkDate}, '%Y-%m-%d')",
            'pgsql' => "TO_CHAR(zp_timesheets.{$wrappedWorkDate}, 'YYYY-MM-DD')",
            default => "DATE_FORMAT(zp_timesheets.{$wrappedWorkDate}, '%Y-%m-%d')",
        };

        $results = $this->connection->table('zp_tickets')
            ->select([
                'zp_tickets.projectId',
            ])
            ->selectRaw('SUM(zp_timesheets.hours) AS '.$this->dbHelper->wrapColumn('totalHours'))
            ->selectRaw("{$dateFormatSql} AS ".$this->dbHelper->wrapColumn('workDate'))
            ->join('zp_timesheets', 'zp_timesheets.ticketId', '=', 'zp_tickets.id')
            ->where('projectId', $id)
            ->groupByRaw($dateFormatSql)
            ->orderBy('workDate')
            ->get();

        $results = array_map(fn ($item): array => (array) $item, $results->toArray());

        $chartArr = [];

        if (count($results) > 0) {
            $begin = date_create($results[0]['workDate']);
            $begin->sub(new DateInterval('P1D'));

            $end = date_create($results[(count($results) - 1)]['workDate']);
            $end->add(new DateInterval('P1D'));

            $i = new DateInterval('P1D');

            $period = new DatePeriod($begin, $i, $end);

            $total = 0;

            foreach ($period as $d) {
                $day = $d->format('Y-m-d');
                $dayKey = $d->getTimestamp();

                $key = $this->recursive_array_search($day, $results);

                if ($key === false) {
                    $value = 0;
                } else {
                    $value = $results[$key]['totalHours'];
                }

                $total = $total + $value;
                $chartArr[$dayKey] = $total;
            }
        }

        return $chartArr;
    }

    public function getProjectBookedDollars($id): mixed
    {
        $result = $this->connection->table('zp_tickets')
            ->selectRaw($this->dbHelper->wrapColumn('zp_tickets.projectId').', SUM(zp_timesheets.hours * zp_timesheets.rate) AS '.$this->dbHelper->wrapColumn('totalDollars'))
            ->join('zp_timesheets', 'zp_timesheets.ticketId', '=', 'zp_tickets.id')
            ->where('projectId', $id)
            ->first();

        return $result ? (array) $result : false;
    }

    /**
     * addProject - add a project to a client
     *
     * @return int|bool returns new project id on success, false on failure.
     */
    public function addProject(bool|array $values): int|bool
    {
        $startDate = null;
        if (isset($values['start']) && $values['start'] !== false && $values['start'] != '') {
            $startDate = $values['start'];
        }

        $endDate = null;
        if (isset($values['end']) && $values['end'] !== false && $values['end'] != '') {
            $endDate = $values['end'];
        }

        $projectId = $this->connection->table('zp_projects')->insertGetId([
            'name' => $values['name'],
            'details' => $values['details'],
            'clientId' => $values['clientId'],
            'hourBudget' => $values['hourBudget'],
            'dollarBudget' => $values['dollarBudget'],
            'psettings' => $values['psettings'],
            'type' => $values['type'] ?? 'project',
            'parent' => $values['parent'] ?? null,
            'start' => $startDate,
            'end' => $endDate,
            'created' => date('Y-m-d H:i:s'),
            'modified' => date('Y-m-d H:i:s'),
        ]);

        // Add author to project
        if (session()->exists('userdata.id')) {
            $this->addProjectRelation(session('userdata.id'), $projectId, '');
        }

        // Add users to relation
        if (is_array($values['assignedUsers']) && count($values['assignedUsers']) > 0) {
            foreach ($values['assignedUsers'] as $user) {
                if (is_array($user) && isset($user['id']) && isset($user['projectRole'])) {
                    $this->addProjectRelation($user['id'], $projectId, $user['projectRole']);
                }
            }
        }

        return (int) $projectId;
    }

    /**
     * editProject - edit a project
     */
    public function editProject(array $values, $id): void
    {
        $oldProject = $this->getProject($id);

        $startDate = null;
        if (isset($values['start']) && $values['start'] !== false && $values['start'] != '') {
            $startDate = $values['start'];
        }

        $endDate = null;
        if (isset($values['end']) && $values['end'] !== false && $values['end'] != '') {
            $endDate = $values['end'];
        }

        // A field that is sent is saved as sent, NULL included (Projects::editProject() fills the
        // fields not sent from the stored project); a missing one keeps the old empty default.
        $field = fn (string $key): mixed => array_key_exists($key, $values) ? $values[$key] : '';

        $this->connection->table('zp_projects')
            ->where('id', $id)
            ->update([
                'name' => $values['name'],
                'details' => $field('details'),
                'clientId' => $field('clientId'),
                'state' => $field('state'),
                'hourBudget' => $field('hourBudget'),
                'dollarBudget' => $field('dollarBudget'),
                'psettings' => $field('psettings'),
                'type' => $values['type'] ?? 'project',
                'parent' => $values['parent'] ?? null,
                'start' => $startDate,
                'end' => $endDate,
                'modified' => date('Y-m-d H:i:s'),
            ]);

        static::dispatch_event('editProject', ['values' => $values, 'oldProject' => $oldProject]);

        PermissionService::projectAccessChanged();
    }

    /**
     * editProject - edit a project
     */
    public function editProjectRelations(array $values, $projectId): void
    {

        $this->deleteAllUserRelations($projectId);

        // Add users to relation
        if (is_array($values['assignedUsers']) && count($values['assignedUsers']) > 0) {
            // Roles that may be assigned as a per-project role: every role ranked below admin
            // (admin/owner are global-only and never scoped to a single project).
            $assignableRoles = Roles::getProjectAssignableRoles();

            foreach ($values['assignedUsers'] as $userId) {
                $roleValue = (string) ($values['projectRoles']['userProjectRole-'.$userId] ?? '');

                // Only persist a whitelisted, digit-only role key. "inherit", an empty selection,
                // or any value that isn't a known assignable role leaves the role null, so the user
                // falls back to their global role instead of being stored with an invalid key
                // (which would later resolve to "no role" and lock them out of the project).
                $projectRole = null;
                if (ctype_digit($roleValue) && isset($assignableRoles[(int) $roleValue])) {
                    $projectRole = (int) $roleValue;
                }

                $this->addProjectRelation($userId, $projectId, $projectRole);
            }
        }
    }

    /**
     * deleteProject - delete a project
     */
    public function deleteProject($id): void
    {
        $this->connection->table('zp_projects')
            ->where('id', $id)
            ->delete();

        $this->connection->table('zp_tickets')
            ->where('projectId', $id)
            ->delete();

        PermissionService::projectAccessChanged();
    }

    /**
     * hasTickets - check if there are Tickets related to a project
     */
    public function hasTickets($id): bool
    {
        return $this->connection->table('zp_tickets')
            ->where('projectId', $id)
            ->where('zp_tickets.type', '<>', 'subtask')
            ->where('zp_tickets.type', '<>', 'milestone')
            ->exists();
    }

    /**
     * getUserProjectRelation - get all projects related to a user
     *
     * @param  int|null  $projectId
     */
    public function getUserProjectRelation($id, $projectId = null): array
    {
        $query = $this->connection->table('zp_relationuserproject')
            ->select([
                'zp_relationuserproject.userId',
                'zp_relationuserproject.projectId',
                'zp_projects.name',
                'zp_projects.modified',
                'zp_relationuserproject.projectRole',
            ])
            ->join('zp_projects', 'zp_relationuserproject.projectId', '=', 'zp_projects.id')
            ->where('userId', $id);

        if ($projectId != null) {
            $query->where('zp_projects.id', $projectId);
        }

        $results = $query->get();

        return array_map(fn ($item): array => (array) $item, $results->toArray());
    }

    /**
     * @throws BindingResolutionException
     */
    /**
     * @throws BindingResolutionException
     */
    public function isUserAssignedToProject($userId, $projectId): bool
    {

        $userRepo = app()->make(UserRepository::class);
        $user = $userRepo->getUser($userId);

        if ($user === false) {
            return false;
        }

        // Roles that see all projects (admins and owners by default) can access everything
        if (Roles::seesAllProjects($user['role'])) {
            return true;
        }

        $project = $this->getProject($projectId);

        if ($project === false) {
            return false;
        }

        // Everyone in org is allowed to see the project
        if ($project['psettings'] == 'all') {
            return true;
        }

        // Everyone in client is allowed to see project
        if ($project['psettings'] === 'clients') {
            if ($user['clientId'] == $project['clientId']) {
                return true;
            }
        }

        // Select users are allowed to see project
        return $this->connection->table('zp_relationuserproject')
            ->join('zp_projects', 'zp_relationuserproject.projectId', '=', 'zp_projects.id')
            ->where('userId', $userId)
            ->where('zp_relationuserproject.projectId', $projectId)
            ->exists();
    }

    /**
     * @throws BindingResolutionException
     */
    /**
     * @throws BindingResolutionException
     */
    public function isUserMemberOfProject($userId, $projectId): bool
    {
        $userRepo = app()->make(UserRepository::class);
        $user = $userRepo->getUser($userId);

        if ($user === false) {
            return false;
        }

        // admins owners and managers can access everything

        $project = $this->getProject($projectId);

        if ($project === false) {
            return false;
        }

        // Select users are allowed to see project
        return $this->connection->table('zp_relationuserproject')
            ->join('zp_projects', 'zp_relationuserproject.projectId', '=', 'zp_projects.id')
            ->where('userId', $userId)
            ->where('zp_relationuserproject.projectId', $projectId)
            ->exists();
    }

    /**
     * getUserProjectRelation - get all projects related to a user
     */
    public function editUserProjectRelations($id, $projects): bool
    {
        $results = $this->connection->table('zp_relationuserproject')
            ->select(['id', 'userId', 'projectId', 'projectRole'])
            ->where('userId', $id)
            ->get();

        $values = array_map(fn ($item): array => (array) $item, $results->toArray());

        // Add relations that don't exist
        foreach ($projects as $project) {
            $exists = false;
            if (count($values)) {
                foreach ($values as $value) {
                    if ($project == $value['projectId']) {
                        $exists = true;
                    }
                }
            }
            if (! $exists) {
                $this->addProjectRelation($id, $project, '');
            }
        }

        // Delete relations that were removed in select
        if (count($values)) {
            foreach ($values as $value) {
                if (! in_array($value['projectId'], $projects)) {
                    $this->deleteProjectRelation($id, $value['projectId']);
                }
            }
        }

        return true;
    }

    public function deleteProjectRelation($userId, $projectId): void
    {
        $this->connection->table('zp_relationuserproject')
            ->where('projectId', $projectId)
            ->where('userId', $userId)
            ->delete();

        PermissionService::projectAccessChanged();
    }

    public function deleteAllProjectRelations($userId): void
    {
        $this->connection->table('zp_relationuserproject')
            ->where('userId', $userId)
            ->delete();

        PermissionService::projectAccessChanged();
    }

    public function deleteAllUserRelations($projectId): void
    {
        $this->connection->table('zp_relationuserproject')
            ->where('projectId', $projectId)
            ->delete();

        PermissionService::projectAccessChanged();
    }

    public function addProjectRelation($userId, $projectId, $projectRole): void
    {
        $oldProject = $this->getProject($projectId);

        $this->connection->table('zp_relationuserproject')->insert([
            'userId' => $userId,
            'projectId' => $projectId,
            'projectRole' => $projectRole,
        ]);

        static::dispatch_event('userAddedToProject', ['userId' => $userId, 'projectId' => $projectId, 'projectRole' => $projectRole, 'oldProject' => $oldProject]);

        PermissionService::projectAccessChanged();
    }

    public function patch($id, $params): bool
    {
        unset($params['act']);

        $updateData = [];
        foreach ($params as $key => $value) {
            $column = DbCore::sanitizeToColumnString($key);

            // Metadata holds structured settings (module switches) with their own save path.
            if (strtolower($column) === 'metadata') {
                continue;
            }

            $updateData[$column] = $value;
        }

        $updateData['modified'] = date('Y-m-d H:i:s');

        $this->connection->table('zp_projects')
            ->where('id', $id)
            ->update($updateData);

        PermissionService::projectAccessChanged();

        return true;
    }

    /**
     * The module switches stored in the project's metadata.
     *
     * @return array<string, bool> Module id => enabled.
     */
    public function getModuleOverrides(int $projectId): array
    {
        $metadata = $this->getMetadata($projectId);
        $modules = $metadata['modules'] ?? [];

        if (! is_array($modules)) {
            return [];
        }

        return array_map(fn ($enabled): bool => (bool) $enabled, $modules);
    }

    /**
     * Which of the given project ids exist, in one query.
     *
     * @param  array<int, int>  $projectIds
     * @return array<int, int> The ids from $projectIds that have a zp_projects row (unordered).
     */
    public function getExistingProjectIds(array $projectIds): array
    {
        if ($projectIds === []) {
            return [];
        }

        return $this->connection->table('zp_projects')
            ->whereIn('id', $projectIds)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * The module switches of several projects in one query.
     *
     * @param  array<int, int>  $projectIds
     * @return array<int, array<string, bool>> Project id => (module id => enabled), for every existing project asked for.
     */
    public function getModuleOverridesForProjects(array $projectIds): array
    {
        if ($projectIds === []) {
            return [];
        }

        try {
            $metadataByProject = $this->connection->table('zp_projects')
                ->whereIn('id', $projectIds)
                ->pluck('metadata', 'id');
        } catch (QueryException $e) {
            // The column arrives with db update 3.5.31; until then there are no module switches.
            Log::warning('Could not read project metadata: '.$e->getMessage());

            return [];
        }

        $overridesByProject = [];

        foreach ($metadataByProject as $projectId => $json) {
            $modules = $this->decodeMetadata($json)['modules'] ?? [];
            $overridesByProject[(int) $projectId] = is_array($modules) ? array_map(fn ($enabled): bool => (bool) $enabled, $modules) : [];
        }

        return $overridesByProject;
    }

    /**
     * The module switches of every project that stores any, in one query.
     *
     * @return array<int, array<string, bool>> Project id => (module id => enabled).
     */
    public function getAllModuleOverrides(): array
    {
        try {
            $metadataByProject = $this->connection->table('zp_projects')
                ->whereNotNull('metadata')
                ->pluck('metadata', 'id');
        } catch (QueryException $e) {
            // The column arrives with db update 3.5.31; until then there are no module switches.
            Log::warning('Could not read project metadata: '.$e->getMessage());

            return [];
        }

        $overridesByProject = [];

        foreach ($metadataByProject as $projectId => $json) {
            $modules = $this->decodeMetadata($json)['modules'] ?? [];

            if (is_array($modules) && $modules !== []) {
                $overridesByProject[(int) $projectId] = array_map(fn ($enabled): bool => (bool) $enabled, $modules);
            }
        }

        return $overridesByProject;
    }

    /**
     * Change the module switches in the project's metadata, keeping any other metadata keys. The
     * project row is locked from read to write, so concurrent saves can't undo each other.
     *
     * @param  callable(array<string, bool>): array<string, bool>  $change  Gets the stored switches, returns the new ones.
     */
    public function updateModuleOverrides(int $projectId, callable $change): void
    {
        $this->connection->transaction(function () use ($projectId, $change): void {
            $json = $this->connection->table('zp_projects')
                ->where('id', $projectId)
                ->lockForUpdate()
                ->value('metadata');

            $metadata = $this->decodeMetadata($json);
            $modules = is_array($metadata['modules'] ?? null) ? $metadata['modules'] : [];
            $metadata['modules'] = (object) $change(array_map(fn ($enabled): bool => (bool) $enabled, $modules));

            $this->connection->table('zp_projects')
                ->where('id', $projectId)
                ->update([
                    'metadata' => json_encode($metadata),
                    'modified' => date('Y-m-d H:i:s'),
                ]);
        });
    }

    /**
     * The decoded `metadata` JSON column of a project.
     *
     * @return array<string, mixed> Empty when the project has no metadata or doesn't exist.
     */
    private function getMetadata(int $projectId): array
    {
        try {
            $json = $this->connection->table('zp_projects')
                ->where('id', $projectId)
                ->value('metadata');
        } catch (QueryException $e) {
            // The column arrives with db update 3.5.31; until then there are no module switches.
            Log::warning('Could not read project metadata: '.$e->getMessage());

            return [];
        }

        return $this->decodeMetadata($json);
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeMetadata(mixed $json): array
    {
        if (! is_string($json) || $json === '') {
            return [];
        }

        $metadata = json_decode($json, true);

        return is_array($metadata) ? $metadata : [];
    }

    /**
     * Whether a project is closed, when it was created, and whether one of its to-dos was
     * finished since a date (and is still finished). Milestones don't count. Read from the status
     * history: it has to go from an open to a done status, so editing, importing, archiving or
     * restoring a finished to-do isn't finishing it.
     *
     * @param  int[]  $doneStatuses  The project's done statuses; none to leave the last part out
     * @param  string  $since  In database format (UTC)
     * @return array{closed: bool, created: string|null, finishedSince: bool}
     */
    public function getFinishActivity(int $projectId, array $doneStatuses, string $since): array
    {
        // changeValue is a text column.
        $doneValues = array_map(strval(...), $doneStatuses);

        $finished = $this->connection->table('zp_tickets')
            ->select('zp_tickets.id')
            ->join('zp_tickethistory as finished', 'finished.ticketId', '=', 'zp_tickets.id')
            ->where('zp_tickets.projectId', $projectId)
            ->where('zp_tickets.type', '<>', 'milestone')
            ->whereIn('zp_tickets.status', $doneStatuses)
            ->where('finished.changeType', 'status')
            ->whereIn('finished.changeValue', array_diff($doneValues, ['-1']))
            ->where('finished.dateModified', '>=', $since)
            ->whereNotExists(function (Builder $query) use ($doneValues): void {
                $query->select('before.id')
                    ->from('zp_tickethistory as before')
                    ->whereIn('before.changeValue', $doneValues)
                    ->where('before.id', function (Builder $query): void {
                        $query->selectRaw('MAX('.$this->dbHelper->wrapColumn('id').')')
                            ->from('zp_tickethistory')
                            ->whereColumn('zp_tickethistory.ticketId', 'finished.ticketId')
                            ->where('zp_tickethistory.changeType', 'status')
                            ->whereColumn('zp_tickethistory.id', '<', 'finished.id');
                    });
            })
            ->limit(1);

        $row = $this->connection->table('zp_projects')
            ->select(['created', 'state'])
            ->selectSub($finished, 'finishedId')
            ->where('id', $projectId)
            ->first();

        return [
            'closed' => $row !== null && (int) $row->state === -1,
            'created' => $row?->created,
            'finishedSince' => $row?->finishedId !== null,
        ];
    }

    /**
     * setPicture - set the profile picture for an individual
     *
     * @throws BindingResolutionException
     */
    public function setPicture($fileId, $id): bool
    {
        $this->connection->table('zp_projects')
            ->where('id', $id)
            ->update([
                'avatar' => $fileId,
                'modified' => date('Y-m-d H:i:s'),
            ]);

        return true;
    }

    /**
     * @throws BindingResolutionException
     */
    public function getProjectAvatar($id): array|false
    {
        if ($id === false) {
            return false;
        }

        $result = $this->connection->table('zp_projects')
            ->select(['avatar', 'name'])
            ->where('id', $id)
            ->limit(1)
            ->first();

        return $result ? (array) $result : false;
    }
}

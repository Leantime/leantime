<?php

namespace Leantime\Domain\Tickets\Services;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTime;
use Illuminate\Container\EntryNotFoundException;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Domains\BaseService;
use Leantime\Core\Events\DispatchesEvents;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Core\Exceptions\Contracts\LeantimeExceptionInterface;
use Leantime\Core\Exceptions\NotFoundException;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Core\Language as LanguageCore;
use Leantime\Core\Modules\ProjectModules;
use Leantime\Core\Support\DateTimeHelper;
use Leantime\Core\UI\UiState;
use Leantime\Domain\Clients\Services\Clients as ClientService;
use Leantime\Domain\Comments\Services\Comments as CommentService;
use Leantime\Domain\Goalcanvas\Services\Goalcanvas;
use Leantime\Domain\Notifications\Models\Notification as NotificationModel;
use Leantime\Domain\Notifications\Services\BulkNotifications;
use Leantime\Domain\Projects\Permissions\ProjectsPermissions;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Setting\Repositories\Setting as SettingRepository;
use Leantime\Domain\Sprints\Services\Sprints as SprintService;
use Leantime\Domain\Tickets\Events\MilestoneCreated;
use Leantime\Domain\Tickets\Events\MilestoneDeleted;
use Leantime\Domain\Tickets\Events\MilestoneUpdated;
use Leantime\Domain\Tickets\Events\StatusLabelsUpdated;
use Leantime\Domain\Tickets\Events\SubtasksUpdated;
use Leantime\Domain\Tickets\Events\TicketAssigned;
use Leantime\Domain\Tickets\Events\TicketCompleted;
use Leantime\Domain\Tickets\Events\TicketCreated;
use Leantime\Domain\Tickets\Events\TicketDeleted;
use Leantime\Domain\Tickets\Events\TicketListFilter;
use Leantime\Domain\Tickets\Events\TicketScheduled;
use Leantime\Domain\Tickets\Events\TicketUpdated;
use Leantime\Domain\Tickets\Events\TodoWidgetTasksFilter;
use Leantime\Domain\Tickets\Exceptions\AssigneeCannotSeeProjectException;
use Leantime\Domain\Tickets\Models\BoardSummary;
use Leantime\Domain\Tickets\Models\Tickets as TicketModel;
use Leantime\Domain\Tickets\Permissions\TicketsPermissions;
use Leantime\Domain\Tickets\Repositories\TicketHistory;
use Leantime\Domain\Tickets\Repositories\Tickets as TicketRepository;
use Leantime\Domain\Tickets\Support\DueDate;
use Leantime\Domain\Timesheets\Repositories\Timesheets as TimesheetRepository;
use Leantime\Domain\Timesheets\Services\Timesheets as TimesheetService;
use Leantime\Domain\Users\Repositories\Users as UserRepository;

/**
 * @api
 */
class Tickets extends BaseService
{
    /** The protected Archived status every project has. */
    public const ARCHIVED_STATUS = -1;

    /** How many to-dos a list to pick from starts with; typing searches all of them. */
    public const LIST_CHOICES = 100;

    /** Most to-dos bulkAddTickets() adds in one call (as many as one import file has rows). */
    public const MAX_BULK_TICKETS = 5000;

    /** Length of the tags column (all tags, comma-separated). */
    private const TAGS_MAX_LENGTH = 255;

    /** The most planned hours a to-do can have (the column is a single-precision FLOAT). */
    private const MAX_PLAN_HOURS = 100000;

    use DispatchesEvents;

    /**
     * Request-scoped memo for getAllStatusLabelsByUserId(), keyed by "userId|currentProject".
     *
     * @var array<string, array>
     */
    private array $statusLabelsByUserMemo = [];

    /**
     * Tickets that already fired TicketCompleted through this service instance, so one request
     * that writes the same status change twice (e.g. a wrapper calling patch()) reports it once.
     *
     * @var array<int, true>
     */
    private array $completedTicketIds = [];

    /**
     * Ticket id => the scheduling window / assignee already reported through this service
     * instance, so a request that persists the same change twice reports it once.
     *
     * @var array<int, string>
     */
    private array $reportedSchedules = [];

    /** @var array<int, int> */
    private array $reportedAssignees = [];

    /**
     * Constructor method for the class.
     *
     * @param  LanguageCore  $language  The language core instance.
     * @param  TicketRepository  $ticketRepository  The ticket repository instance.
     * @param  TimesheetRepository  $timesheetsRepo  The timesheet repository instance.
     * @param  SettingRepository  $settingsRepo  The setting repository instance.
     * @param  ProjectService  $projectService  The project service instance.
     * @param  TimesheetService  $timesheetService  The timesheet service instance.
     * @param  SprintService  $sprintService  The sprint service instance.
     * @param  TicketHistory  $ticketHistoryRepo  The ticket history repository instance.
     * @param  Goalcanvas  $goalcanvasService  The goal canvas service instance.
     * @param  DateTimeHelper  $dateTimeHelper  The date time helper instance.
     * @param  CommentService  $commentService  The comments service instance.
     * @param  ClientService  $clientService  The clients service instance.
     * @param  ProjectModules  $projectModules  Per-project module switches.
     */
    public function __construct(
        private LanguageCore $language,
        private TicketRepository $ticketRepository,
        private readonly TimesheetRepository $timesheetsRepo,
        private SettingRepository $settingsRepo,
        private ProjectService $projectService,
        private readonly TimesheetService $timesheetService,
        private readonly SprintService $sprintService,
        private readonly TicketHistory $ticketHistoryRepo,
        private readonly Goalcanvas $goalcanvasService,
        private readonly DateTimeHelper $dateTimeHelper,
        private readonly CommentService $commentService,
        private readonly ClientService $clientService,
        private ProjectModules $projectModules,
    ) {}

    /**
     * Gets all status labels for the current set project
     *
     * @param  int  $projectId  project id to get status labels for
     * @return array returns an array of status labels
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::VIEW, projectIdParam: 'projectId')]
    public function getStatusLabels($projectId = null): array
    {
        return $this->ticketRepository->getStateLabels($projectId);
    }

    /**
     * The statuses a new project starts with: the default set, in the person's language.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getDefaultStatusLabels(): array
    {
        return $this->ticketRepository->getDefaultStateLabels();
    }

    /**
     * A fingerprint of a status list, for the project settings form: saving is refused when
     * the stored statuses no longer have the fingerprint the form was rendered with.
     *
     * @param  array<int|string, mixed>  $labels  As returned by getStatusLabels().
     */
    public static function statusLabelsRevision(array $labels): string
    {
        return sha1(serialize($labels));
    }

    /**
     * getAllStatusLabelsByUserId - Gets all the status labels a specific user might encounter and groups them by project.
     * Used to get all the status dropdowns for user home dashboards
     *
     * @params int $userId The user id
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::VIEW)]
    public function getAllStatusLabelsByUserId($userId): array
    {
        // Request-scoped memo: this is called repeatedly within a single dashboard
        // load (e.g. twice inside getToDoWidgetHierarchicalAssignments, plus the
        // weekly/sprint queries) and the result is stable for the request.
        $memoKey = $userId.'|'.(session()->exists('currentProject') ? session('currentProject') : '');
        if (isset($this->statusLabelsByUserMemo[$memoKey])) {
            return $this->statusLabelsByUserMemo[$memoKey];
        }

        $statusLabelsByProject = [];

        $userProjects = $this->projectService->getProjectsAssignedToUser($userId);

        if ($userProjects) {
            foreach ($userProjects as $project) {
                $statusLabelsByProject[$project['id']] = $this->ticketRepository->getStateLabels($project['id']);
            }
        }

        if (session()->exists('currentProject')) {
            $statusLabelsByProject[session('currentProject')] = $this->ticketRepository->getStateLabels(session('currentProject'));
        }

        // There is a non zero chance that a user has tickets assigned to them without a project assignment.
        // Checking user assigned tickets to see if there are missing projects. We only need the
        // distinct project ids here, so skip the (expensive) comment/file/subtask count subqueries.
        $allTickets = $this->ticketRepository->getAllBySearchCriteria(['currentProject' => '', 'users' => $userId, 'status' => 'not_done', 'sprint' => ''], 'duedate', null, false);

        foreach ($allTickets as $row) {
            $statusLabelsByProject[$row['projectId']] ??= $this->ticketRepository->getStateLabels($row['projectId']);
        }

        return $this->statusLabelsByUserMemo[$memoKey] = $statusLabelsByProject;
    }

    /**
     * saveStatusLabels - Saves the description/label of a status
     *
     * Replaces the project's whole status list, under the project's status lock. When the
     * params carry the labelsRevision the form was rendered with, a list that changed since
     * is refused, so an outdated page can't undo another change.
     *
     * @params array $params label information
     *
     * @throws ValidationException When labelsRevision no longer matches the stored statuses.
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::EDIT)]
    public function saveStatusLabels($params): bool
    {
        if (isset($params['labelKeys']) && is_array($params['labelKeys']) && count($params['labelKeys']) > 0) {
            $statusArray = [];

            foreach ($params['labelKeys'] as $labelKey) {
                $labelKey = filter_var($labelKey, FILTER_SANITIZE_NUMBER_INT);

                // The class is rendered into class attributes; only accept a plain label-* css class.
                $labelClass = (string) ($params['labelClass-'.$labelKey] ?? '');
                if (! TicketRepository::isValidLabelClass($labelClass)) {
                    $labelClass = 'label-default';
                }

                $statusArray[$labelKey] = [
                    'name' => $params['label-'.$labelKey] ?? '',
                    'class' => $labelClass,
                    'statusType' => $params['labelType-'.$labelKey] ?? 'NEW',
                    'kanbanCol' => $params['labelKanbanCol-'.$labelKey] ?? false,
                    'sortKey' => $params['labelSort-'.$labelKey] ?? 99,
                ];
            }

            StatusLabelsUpdated::dispatch(
                projectId: session('currentProject') ? (int) session('currentProject') : null,
                legacyHook: __FUNCTION__
            );

            $projectId = (int) session('currentProject');

            // The same lock as addStatusLabel() and renaming, so the settings form can't
            // overwrite a status added a moment earlier with a stale list.
            return $this->ticketRepository->withStatusLabelsLock($projectId, function () use ($projectId, $statusArray, $params): bool {
                // The form replaces the whole list. A page opened before a status was added or
                // renamed elsewhere (addStatus, renameStatus, another tab) would undo that change.
                if (! empty($params['labelsRevision'])
                    && ! hash_equals(self::statusLabelsRevision($this->ticketRepository->getStateLabels($projectId, fresh: true)), (string) $params['labelsRevision'])) {
                    $message = $this->language->__('notification.statuses_changed_reload');

                    throw new ValidationException(['labelsRevision' => [$message]], $message);
                }

                return $this->ticketRepository->saveStateLabels($projectId, $statusArray);
            });
        }

        return false;
    }

    /**
     * The colours a status can have, by the names the project settings screen shows, mapped to
     * the label class that is stored.
     */
    public const STATUS_COLOURS = [
        'grey' => 'label-default',
        'blue' => 'label-blue',
        'dark-blue' => 'label-info',
        'darker-blue' => 'label-darker-blue',
        'yellow' => 'label-warning',
        'green' => 'label-success',
        'dark-green' => 'label-dark-green',
        'red' => 'label-important',
        'dark-red' => 'label-danger',
        'pink' => 'label-pink',
        'purple' => 'label-purple',
        'brown' => 'label-brown',
    ];

    /**
     * Adds one to-do status to a project, after its group's statuses and before the next group
     * (an in-progress status goes before Done), with Archived last. The project's other statuses
     * keep their names and order; they are numbered 1 to N again, as the settings screen does. Like the project settings screen, it needs the
     * right to edit projects; the caller must also be able to see this project.
     *
     * @param  int  $projectId  The project to add the status to.
     * @param  string  $name  What the status is called, e.g. "Awarded". Must not match an existing status.
     * @param  string  $statusType  Which group it counts in: NEW (not started), INPROGRESS (being
     *                              worked on, including blocked or waiting) or DONE (finished).
     * @param  string  $colour  One of the names in {@see self::STATUS_COLOURS}.
     * @param  bool  $showOnBoard  Whether it is a column on the kanban board.
     * @return int The new status's id.
     *
     * @throws ValidationException When the name is empty or taken, or the group or colour is unknown.
     * @throws \Leantime\Core\Exceptions\AuthorizationException When the caller may not edit projects or see this one.
     *
     * @api
     */
    #[RequiresPermission(ProjectsPermissions::EDIT, global: true)]
    public function addStatusLabel(int $projectId, string $name, string $statusType = 'NEW', string $colour = 'grey', bool $showOnBoard = true): int
    {
        if ($projectId <= 0) {
            $message = 'projectId must be the ID of a project, from getAllProjects.';

            throw new ValidationException(['projectId' => [$message]], $message);
        }

        // MCP tools call services directly, so authorize in-body as well.
        $this->authorize(ProjectsPermissions::EDIT, null, true);
        $this->authorize(ProjectsPermissions::VIEW, $projectId);

        // Admins pass the access check for any id, so make sure the project exists.
        if (! $this->projectService->getProject($projectId)) {
            throw new NotFoundException("Project {$projectId} was not found or you don't have access to it.");
        }

        $name = trim(strip_tags($name));
        if ($name === '' || mb_strlen($name) > 100) {
            $message = 'A status needs a name of 1 to 100 characters, for example "Awarded".';

            throw new ValidationException(['name' => [$message]], $message);
        }

        $statusType = strtoupper(trim($statusType));
        if (! in_array($statusType, ['NEW', 'INPROGRESS', 'DONE'], true)) {
            $message = 'statusType must be NEW (not started), INPROGRESS (being worked on) or DONE (finished).';

            throw new ValidationException(['statusType' => [$message]], $message);
        }

        $colour = strtolower(trim($colour));
        if (! isset(self::STATUS_COLOURS[$colour])) {
            $message = 'colour must be one of: '.implode(', ', array_keys(self::STATUS_COLOURS)).'.';

            throw new ValidationException(['colour' => [$message]], $message);
        }

        $class = self::STATUS_COLOURS[$colour];

        // Read, check and write under the project's status lock: two adds at once would
        // otherwise pick the same id and one would overwrite the other.
        return $this->ticketRepository->withStatusLabelsLock($projectId, function () use ($projectId, $name, $statusType, $class, $showOnBoard): int {
            $labels = $this->ticketRepository->getStateLabels($projectId, fresh: true);

            return $this->storeNewStatusLabel($projectId, $labels, $name, $statusType, $class, $showOnBoard);
        });
    }

    /**
     * Adds the status to the project's statuses and saves them. Runs under the status lock.
     *
     * @param  array<int, array<string, mixed>>  $labels  The project's stored statuses.
     * @return int The new status's id.
     *
     * @throws ValidationException When the project already has a status with that name.
     */
    private function storeNewStatusLabel(int $projectId, array $labels, string $name, string $statusType, string $class, bool $showOnBoard): int
    {
        $wanted = mb_strtolower(html_entity_decode($name, ENT_QUOTES));
        foreach ($labels as $id => $label) {
            if (mb_strtolower(html_entity_decode((string) ($label['name'] ?? ''), ENT_QUOTES)) === $wanted) {
                $message = "This project already has a status called \"{$name}\" (ID {$id}). Use that one, or pick another name.";

                throw new ValidationException(['name' => [$message]], $message);
            }
        }

        // New ids continue after the highest one, as the settings screen numbers them.
        $newId = max(array_map(intval(...), array_keys($labels))) + 1;

        // The new status goes before the next status of a later group after its own group starts,
        // so the board still reads not started, in progress, done: a board's "Review" lands
        // before "Done", and statuses added one after another keep their order. Without a later
        // group after it, it goes last. The statuses are numbered 1 to N in that order, as the
        // settings screen numbers them, and Archived stays last.
        $rank = ['NEW' => 0, 'INPROGRESS' => 1, 'DONE' => 2];
        $rankOf = fn (array $label): int => $rank[strtoupper((string) ($label['statusType'] ?? ''))] ?? 1;
        $mine = $rank[$statusType];
        $ids = self::boardOrder($labels);

        // Where its group starts: its first status, else the last status of a group before it.
        $from = -1;
        foreach ($ids as $index => $id) {
            if ($rankOf($labels[$id]) === $mine) {
                $from = $index;
                break;
            }
        }
        if ($from === -1) {
            foreach ($ids as $index => $id) {
                if ($rankOf($labels[$id]) < $mine) {
                    $from = $index;
                }
            }
        }
        $at = count($ids);
        foreach ($ids as $index => $id) {
            if ($index > $from && $rankOf($labels[$id]) > $mine) {
                $at = $index;
                break;
            }
        }
        array_splice($ids, $at, 0, [$newId]);
        foreach ($ids as $index => $id) {
            if ($id !== $newId) {
                $labels[$id]['sortKey'] = $index + 1;
            }
        }
        $sortKey = $at + 1;
        if (isset($labels[-1])) {
            $labels[-1]['sortKey'] = count($ids) + 1;
        }

        $labels[$newId] = [
            'name' => $name,
            'class' => $class,
            'statusType' => $statusType,
            'kanbanCol' => $showOnBoard,
            'sortKey' => $sortKey,
        ];

        $this->ticketRepository->saveStateLabels($projectId, $labels);

        StatusLabelsUpdated::dispatch(projectId: $projectId);

        return $newId;
    }

    /**
     * Shows or hides one of a project's to-do statuses on the kanban board, or moves it. Its name,
     * group and colour stay as they are, and nothing is deleted: to-dos in a hidden status keep it,
     * they just don't show on the board. A moved status can go anywhere, also after Done; the
     * statuses are then numbered 1 to N in their new order, as the settings screen numbers them,
     * and Archived stays last. Like adding a status, it needs the right to edit projects, and the
     * caller must be able to see this project.
     *
     * @param  int  $projectId  The project the status belongs to.
     * @param  mixed  $statusId  The status to change, from getStatusLabels. A whole number ("4" works,
     *                           "4.5", true or 4.5 are refused); Archived (-1) can't be changed.
     * @param  bool|null  $showOnBoard  Whether it is a column on the board. Null leaves it as it is.
     * @param  mixed  $afterStatusId  Move it to just after this status, a whole number like statusId. Null leaves it where it is.
     * @param  bool  $first  Move it before all other statuses. Can't be combined with $afterStatusId.
     * @return array<int, array{id: int, name: string, statusType: string, showOnBoard: bool}> The project's
     *                                                                                         statuses in board order, Archived last.
     *
     * @throws ValidationException When nothing would change, a status id is not one of the project's,
     *                             Archived is named, or the change would leave no status on the board.
     * @throws NotFoundException When the project doesn't exist.
     * @throws \Leantime\Core\Exceptions\AuthorizationException When the caller may not edit projects or see this one.
     * @throws \RuntimeException When the statuses could not be saved.
     *
     * @api
     */
    #[RequiresPermission(ProjectsPermissions::EDIT, global: true)]
    public function editStatusLabel(int $projectId, mixed $statusId, ?bool $showOnBoard = null, mixed $afterStatusId = null, bool $first = false): array
    {
        if ($projectId <= 0) {
            $message = 'projectId must be the ID of a project, from getAllProjects.';

            throw new ValidationException(['projectId' => [$message]], $message);
        }

        // MCP tools call services directly, so authorize in-body as well.
        $this->authorize(ProjectsPermissions::EDIT, null, true);
        $this->authorize(ProjectsPermissions::VIEW, $projectId);

        // Status ids are whole numbers: "not-a-status" must not be read as 0 (Done).
        $statusId = self::wholeStatusId($statusId, 'statusId');
        // Only null leaves the place as it is: an empty or other non-number anchor is refused.
        $afterStatusId = $afterStatusId === null ? null : self::wholeStatusId($afterStatusId, 'afterStatusId');

        if ($showOnBoard === null && $afterStatusId === null && ! $first) {
            $message = 'Nothing to change: give showOnBoard, afterStatusId or first.';

            throw new ValidationException(['statusId' => [$message]], $message);
        }

        if ($afterStatusId !== null && $first) {
            $message = 'Give afterStatusId or first, not both.';

            throw new ValidationException(['afterStatusId' => [$message]], $message);
        }

        if ($statusId === -1 || $afterStatusId === -1) {
            $message = 'Archived is built in: it stays last and off the board.';

            throw new ValidationException([$statusId === -1 ? 'statusId' : 'afterStatusId' => [$message]], $message);
        }

        if ($afterStatusId === $statusId) {
            $message = 'afterStatusId must be another status.';

            throw new ValidationException(['afterStatusId' => [$message]], $message);
        }

        // Admins pass the access check for any id, so make sure the project exists.
        if (! $this->projectService->getProject($projectId)) {
            throw new NotFoundException("Project {$projectId} was not found or you don't have access to it.");
        }

        // Read, check and write under the project's status lock, like adding or renaming one.
        return $this->ticketRepository->withStatusLabelsLock($projectId, function () use ($projectId, $statusId, $showOnBoard, $afterStatusId, $first): array {
            $labels = $this->ticketRepository->getStateLabels($projectId, fresh: true);

            foreach (array_filter([$statusId, $afterStatusId], fn ($id): bool => $id !== null) as $id) {
                if (! isset($labels[$id]) || ! is_array($labels[$id])) {
                    $field = $id === $statusId ? 'statusId' : 'afterStatusId';
                    $message = "This project has no status with ID {$id}. getStatusLabels lists its statuses.";

                    throw new ValidationException([$field => [$message]], $message);
                }
            }

            if ($showOnBoard !== null) {
                $labels[$statusId]['kanbanCol'] = $showOnBoard;

                $onBoard = array_filter(
                    array_diff_key($labels, [-1 => true]),
                    fn (array $label): bool => filter_var($label['kanbanCol'] ?? false, FILTER_VALIDATE_BOOLEAN),
                );
                if ($onBoard === []) {
                    $message = 'The board needs at least one status. Show another status first, then hide this one.';

                    throw new ValidationException(['showOnBoard' => [$message]], $message);
                }
            }

            if ($afterStatusId !== null || $first) {
                $ids = array_values(array_filter(self::boardOrder($labels), fn (int $id): bool => $id !== $statusId));
                $at = $first ? 0 : array_search($afterStatusId, $ids, true) + 1;
                array_splice($ids, $at, 0, [$statusId]);

                foreach ($ids as $index => $id) {
                    $labels[$id]['sortKey'] = $index + 1;
                }
                if (isset($labels[-1])) {
                    $labels[-1]['sortKey'] = count($ids) + 1;
                }
            }

            // False also means the stored statuses already were these (nothing to update), so
            // read them again: only a list that still differs is a failed save.
            if ($this->ticketRepository->saveStateLabels($projectId, $labels)) {
                StatusLabelsUpdated::dispatch(projectId: $projectId);
            } elseif ($this->ticketRepository->getStateLabels($projectId, fresh: true) != $labels) {
                throw new \RuntimeException("The statuses of project {$projectId} could not be saved.");
            }

            $ids = self::boardOrder($labels);
            if (isset($labels[-1])) {
                $ids[] = -1;
            }

            $board = [];
            foreach ($ids as $id) {
                $label = $labels[$id];
                $board[] = [
                    'id' => (int) $id,
                    'name' => (string) ($label['name'] ?? ''),
                    'statusType' => (string) ($label['statusType'] ?? ''),
                    'showOnBoard' => $id !== -1 && filter_var($label['kanbanCol'] ?? false, FILTER_VALIDATE_BOOLEAN),
                ];
            }

            return $board;
        });
    }

    /**
     * A project's status ids in board order: by sortKey, statuses with the same one in their
     * stored order. Archived (-1) is left out.
     *
     * @param  array<int, array<string, mixed>>  $labels  The project's statuses, keyed by id.
     * @return array<int, int>
     */
    private static function boardOrder(array $labels): array
    {
        $ids = array_keys(array_diff_key($labels, [-1 => true]));
        $stored = array_flip($ids);
        usort($ids, fn ($a, $b): int => [(int) ($labels[$a]['sortKey'] ?? 0), $stored[$a]] <=> [(int) ($labels[$b]['sortKey'] ?? 0), $stored[$b]]);

        return $ids;
    }

    /**
     * A status id given as a whole number, or as text holding one.
     *
     * @throws ValidationException When it is anything else, such as "not-a-status", 4.5, true or a list.
     */
    private static function wholeStatusId(mixed $id, string $field): int
    {
        // Only a number or text: true must not be read as status 1, nor 4.5 as 4.
        $whole = is_int($id) || is_string($id) ? filter_var(is_string($id) ? trim($id) : $id, FILTER_VALIDATE_INT) : false;
        if ($whole === false) {
            $shown = is_scalar($id) ? var_export($id, true) : get_debug_type($id);
            $message = "This project has no status with ID {$shown}. getStatusLabels lists its statuses.";

            throw new ValidationException([$field => [$message]], $message);
        }

        return $whole;
    }

    /**
     * @api
     */
    #[RequiresPermission(TicketsPermissions::VIEW)]
    public function getKanbanColumns(): array
    {

        $statusList = $this->ticketRepository->getStateLabels();

        $visibleCols = [];

        foreach ($statusList as $key => $status) {
            if ($status['kanbanCol']) {
                $visibleCols[$key] = $status;
            }
        }

        return $visibleCols;
    }

    /**
     * @return array|string[]
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::VIEW)]
    public function getTypeIcons(): array
    {

        return $this->ticketRepository->typeIcons;
    }

    /**
     * @return array|string[]
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::VIEW)]
    public function getEffortLabels(): array
    {

        return $this->ticketRepository->efforts;
    }

    /**
     * @return array|string[]
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::VIEW)]
    public function getTicketTypes(): array
    {

        return $this->ticketRepository->type;
    }

    /**
     * @return array|string[]
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::VIEW)]
    public function getPriorityLabels(): array
    {

        return $this->ticketRepository->priority;
    }

    /**
     * Prepares the ticket search criteria array based on provided search parameters
     * and default session values.
     *
     * @param  array  $searchParams  An associative array containing search parameters such as
     *                               'currentProject', 'currentUser', 'users', 'status', 'term',
     *                               'effort', 'excludeType', 'type', 'milestone', 'groupBy',
     *                               'orderBy', 'orderDirection', 'priority', 'clients', and 'sprint'.
     *                               These values are used to filter the search results.
     * @return array An associative array containing the prepared search criteria. If specific
     *               parameters are not provided, default values (often based on session data)
     *               are used.
     */
    public function prepareTicketSearchArray(array $searchParams): array
    {
        // users[]=2 and users=2 filter the same way; the views and the search read the string form.
        $searchParams = TicketRepository::normalizeListFilters($searchParams);

        $searchCriteria = [
            'currentProject' => session('currentProject') ?? '',
            'currentUser' => session('userdata.id') ?? '',
            'currentClient' => session('userdata.clientId') ?? '',
            'sprint' => session('currentSprint') ?? '',
            'users' => '',
            'clients' => '',
            'projects' => '',
            'status' => '',
            'term' => '',
            'effort' => '',
            'type' => '',
            'excludeType' => 'milestone',
            'milestone' => '',
            'priority' => '',
            'orderBy' => 'sortIndex',
            'orderDirection' => 'DESC',
            'groupBy' => '',
        ];

        // Isset is all we want to do since empty values are valid
        if (isset($searchParams['currentProject'])) {
            $searchCriteria['currentProject'] = $searchParams['currentProject'];
        }

        // currentUser/currentClient are deliberately NOT taken from $searchParams: they define the
        // project-membership scope of the query and must always be the session user/client.

        if (isset($searchParams['users'])) {
            $searchCriteria['users'] = $searchParams['users'];
        }

        if (isset($searchParams['status'])) {
            $searchCriteria['status'] = $searchParams['status'];
        }

        if (isset($searchParams['term'])) {
            $searchCriteria['term'] = $searchParams['term'];
        }

        if (isset($searchParams['effort'])) {
            $searchCriteria['effort'] = $searchParams['effort'];
        }

        if (isset($searchParams['excludeType'])) {
            $searchCriteria['excludeType'] = $searchParams['excludeType'];
        }

        if (isset($searchParams['type'])) {
            $searchCriteria['type'] = $searchParams['type'];

            // Give inclusion higher priority than exclusion for now
            $typeIn = explode(',', $searchCriteria['type']);
            $typeOut = explode(',', $searchCriteria['excludeType']);

            $typeOutFiltered = array_diff($typeOut, $typeIn);
            $searchCriteria['excludeType'] = implode(',', $typeOutFiltered);
        }

        if (isset($searchParams['milestone'])) {
            $searchCriteria['milestone'] = $searchParams['milestone'];
        }

        if (isset($searchParams['ids'])) {
            $searchCriteria['ids'] = $searchParams['ids'];
        }

        if (isset($searchParams['groupBy'])) {
            $searchCriteria['groupBy'] = $searchParams['groupBy'];
        }

        if (isset($searchParams['orderBy'])) {
            $searchCriteria['orderBy'] = $searchParams['orderBy'];
        }

        if (isset($searchParams['orderDirection'])) {
            $searchCriteria['orderDirection'] = $searchParams['orderDirection'];
        }

        if (isset($searchParams['priority'])) {
            $searchCriteria['priority'] = $searchParams['priority'];
        }

        if (isset($searchParams['clients'])) {
            $searchCriteria['clients'] = $searchParams['clients'];
        }

        // Multi-project filter (comma separated project ids). Used by program-level
        // cross-project task views. When set it takes precedence over the single
        // currentProject filter in the repository (see getAllBySearchCriteria).
        if (isset($searchParams['projects'])) {
            $searchCriteria['projects'] = $searchParams['projects'];
        }

        // The sprint selector is just a filter but remains in place across the session. Setting session here when it's selected
        if (isset($searchParams['sprint'])) {
            $searchCriteria['sprint'] = $searchParams['sprint'];
            session(['currentSprint' => $searchCriteria['sprint']]);
        }

        return $searchCriteria;
    }

    /**
     * Counts the filters shown on the Filter button.
     *
     * @param  array  $searchCriteria  Result of prepareTicketSearchArray().
     * @param  array  $defaults  The view's own defaults (e.g. the milestone views' type=milestone).
     *                           A filter that still has its default value was not set by the
     *                           person, so it is not counted.
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::VIEW)]
    public function countSetFilters(array $searchCriteria, array $defaults = []): int
    {
        $searchCriteria = array_filter(
            $searchCriteria,
            fn ($value, $key): bool => ! array_key_exists($key, $defaults) || (string) $defaults[$key] !== (string) $value,
            ARRAY_FILTER_USE_BOTH
        );

        $count = 0;
        $setFilters = [];
        foreach ($searchCriteria as $key => $value) {
            // excludeType is the built-in "hide milestones" default, not something the person
            // picked in the Filter panel, so it must not show up in the Filter count.
            if (
                $key != 'groupBy'
                && $key != 'currentProject'
                && $key != 'orderBy'
                && $key != 'currentUser'
                && $key != 'currentClient'
                && $key != 'sprint'
                && $key != 'orderDirection'
                && $key != 'excludeType'
            ) {
                if ($value != '') {
                    $count++;
                    $setFilters[$key] = $value;
                }
            }
        }

        return $count;
    }

    /**
     * @api
     */
    #[RequiresPermission(TicketsPermissions::VIEW)]
    public function getSetFilters(array $searchCriteria, bool $includeGroup = false): array
    {
        $setFilters = [];
        foreach ($searchCriteria as $key => $value) {
            if (
                $key != 'currentProject'
                && $key != 'orderBy'
                && $key != 'currentUser'
                && $key != 'clients'
                && $key != 'sprint'
                && $key != 'orderDirection'
            ) {
                if ($includeGroup && $key == 'groupBy' && $value != '') {
                    $setFilters[$key] = $value;
                } elseif ($value != '') {
                    $setFilters[$key] = $value;
                }
            }
        }

        return $setFilters;
    }

    /**
     * Retrieves all tickets based on the provided search criteria.
     *
     * @param  array|null  $searchCriteria  An associative array containing search parameters such as
     *                                      'currentProject', 'currentUser', 'users', 'status', 'term',
     *                                      'effort', 'excludeType', 'type', 'milestone', 'groupBy',
     *                                      'orderBy', 'orderDirection', 'priority', 'clients', and 'sprint'.
     *                                      These values are used to filter the search results.
     *                                      Server-side filters for API watchers (#3700), all optional and
     *                                      usable without a project (results stay limited to projects
     *                                      the caller can access):
     *                                      - 'modifiedAfter' / 'modifiedBefore': ISO 8601 datetime; matches
     *                                      the ticket's last modification (creation date if never modified).
     *                                      - 'statusType': comma list of NEW, INPROGRESS, DONE, NOT_DONE,
     *                                      resolved against each ticket's own project status labels.
     *                                      - 'tags': comma-separated whole tags, matching any tag case-insensitively.
     *                                      - 'dueBefore': ISO 8601 datetime; to-dos due before it. To-dos
     *                                      without a due date never match.
     *                                      - 'overdue': true for to-dos whose due day is over in the person's
     *                                      timezone and that aren't done (the app's overdue rule). Without a
     *                                      statusType it adds NOT_DONE.
     * @return array|false An array of tickets matching the search criteria, or false on failure.
     *
     * @throws ValidationException When modifiedAfter/modifiedBefore/dueBefore is not a date, overdue is not
     *                             true or false, statusType is unknown, or overdue is asked with DONE.
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::VIEW)]
    public function getAll(?array $searchCriteria = null, ?int $limit = null): array|false
    {
        if ($searchCriteria !== null) {
            $searchCriteria = $this->normalizeApiTicketFilters($searchCriteria);
        }

        if (isset($searchCriteria['dateFrom'])) {
            try {
                $searchCriteria['dateFrom'] = dtHelper()->parseUserDateTime($searchCriteria['dateFrom']);
            } catch (\Exception) {
                Log::warning('Tickets::getAll: Could not parse dateFrom: '.$searchCriteria['dateFrom'].'');
            }
        }

        if (isset($searchCriteria['dateTo'])) {
            try {
                $searchCriteria['dateTo'] = dtHelper()->parseUserDateTime($searchCriteria['dateTo']);
            } catch (\Exception) {
                Log::warning('Tickets::getAll: Could not parse dateTo: '.$searchCriteria['dateTo'].'');
            }
        }

        $tickets = $this->ticketRepository->getAllBySearchCriteria(
            searchCriteria: $searchCriteria ?? [],
            sort: $searchCriteria['orderBy'] ?? 'date',
            includeCounts: false,
            limit: $limit
        );

        if (is_array($tickets)) {
            $tickets = $this->decorateWithFriendlyStatusLabels($tickets);
        }

        return $tickets;
    }

    /**
     * Compact ticket discovery for API/agent watchers (#3703).
     *
     * Returns status counts for every ticket in scope plus a slim list of the "active" tickets
     * (by default everything in an INPROGRESS-type status), so a watcher does not have to pull and
     * filter the full getAll() payload. Only projects the caller can access are counted.
     *
     * @param  int|null  $projectId  Limit to one project (null = every accessible, non-closed project).
     * @param  string|null  $statusType  Which tickets to list as active: NEW, INPROGRESS, DONE, NOT_DONE (comma list). Default INPROGRESS.
     * @param  string|null  $modifiedAfter  ISO 8601 datetime; only count/list tickets changed since then.
     * @param  bool  $includeSubtasks  Include subtasks (default true). Milestones are never included.
     * @param  int  $activeLimit  Maximum active tickets returned, most recently modified first (1-500, default 50).
     * @return array{total: int, notCounted: int, countsByType: array<string, int>, countsByStatus: array<int, array<string, mixed>>, active: array<int, array<string, mixed>>, activeTotal: int, activeTruncated: bool} `notCounted` is the part of total in "Not counted" statuses, which progress leaves out.
     *
     * @throws ValidationException When a filter value is invalid.
     * @throws \Leantime\Core\Exceptions\AuthorizationException When the caller may not view the project.
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::VIEW, projectIdParam: 'projectId')]
    public function getStatusSummary(?int $projectId = null, ?string $statusType = 'INPROGRESS', ?string $modifiedAfter = null, bool $includeSubtasks = true, int $activeLimit = 50): array
    {
        // MCP tools call services directly, so authorize in-body as well.
        if ($projectId !== null && $projectId > 0) {
            $this->authorize(TicketsPermissions::VIEW, $projectId);
        }

        $filters = $this->normalizeApiTicketFilters([
            'modifiedAfter' => $modifiedAfter ?? '',
            'statusType' => ($statusType === null || $statusType === '') ? 'INPROGRESS' : $statusType,
        ]);
        $activeLimit = max(1, min(500, $activeLimit));

        $scopedProjectId = ($projectId !== null && $projectId > 0) ? $projectId : null;

        // Both queries run in the database: grouped counts, and a separately ordered + limited
        // slim list, so cost does not grow with every ticket in scope.
        $statusCounts = $this->ticketRepository->countTicketsByProjectAndStatus($scopedProjectId, $filters['modifiedAfter'], $includeSubtasks);
        $activeTickets = $this->ticketRepository->getActiveTicketSummaries($scopedProjectId, $filters['modifiedAfter'], $includeSubtasks, $filters['statusType'], $activeLimit);

        $countsByType = ['NEW' => 0, 'INPROGRESS' => 0, 'DONE' => 0];
        $countsByStatus = [];
        $labelsByProject = [];
        $total = 0;
        $notCounted = 0;

        $statusTypeOf = function (int $ticketProjectId, ?int $status) use (&$labelsByProject): array {
            $labelsByProject[$ticketProjectId] ??= $this->ticketRepository->getStateLabels($ticketProjectId);
            $label = $status === null ? null : ($labelsByProject[$ticketProjectId][$status] ?? null);

            // No status, or one the project no longer has, is reported as NONE, but those to-dos still count.
            return [$label === null ? 'NONE' : (TicketRepository::progressStatusType((int) $status, $label) ?: 'NONE'), $label];
        };

        foreach ($statusCounts as $statusCount) {
            [$statusTypeName, $label] = $statusTypeOf($statusCount['projectId'], $statusCount['status']);

            $total += $statusCount['count'];
            $notCounted += $label !== null && $statusTypeName === 'NONE' ? $statusCount['count'] : 0;
            $countsByType[$statusTypeName] = ($countsByType[$statusTypeName] ?? 0) + $statusCount['count'];
            $countsByStatus[] = [
                'projectId' => $statusCount['projectId'],
                'status' => $statusCount['status'],
                'statusType' => $statusTypeName,
                'label' => $label !== null ? $this->language->__((string) ($label['name'] ?? '')) : '',
                'count' => $statusCount['count'],
            ];
        }

        $active = [];
        foreach ($activeTickets['rows'] as $ticket) {
            $ticketProjectId = (int) $ticket['projectId'];
            [$statusTypeName] = $statusTypeOf($ticketProjectId, (int) $ticket['status']);

            $active[] = [
                'id' => (int) $ticket['id'],
                'headline' => $ticket['headline'],
                'type' => ($ticket['type'] ?? '') !== '' ? $ticket['type'] : 'task',
                'projectId' => $ticketProjectId,
                'projectName' => $ticket['projectName'] ?? '',
                'status' => (int) $ticket['status'],
                'statusType' => $statusTypeName,
                'editorId' => $ticket['editorId'] !== null && $ticket['editorId'] !== '' ? (int) $ticket['editorId'] : null,
                'dependingTicketId' => (int) ($ticket['dependingTicketId'] ?? 0) > 0 ? (int) $ticket['dependingTicketId'] : null,
                'milestoneid' => (int) ($ticket['milestoneid'] ?? 0) > 0 ? (int) $ticket['milestoneid'] : null,
                'dateToFinish' => $ticket['dateToFinish'] ?? null,
                'modified' => $ticket['lastModified'] ?? null,
                'commentCount' => (int) ($ticket['commentCount'] ?? 0),
            ];
        }

        return [
            'total' => $total,
            'notCounted' => $notCounted,
            'countsByType' => $countsByType,
            'countsByStatus' => $countsByStatus,
            'active' => $active,
            'activeTotal' => $activeTickets['total'],
            'activeTruncated' => $activeTickets['total'] > count($active),
        ];
    }

    /**
     * What to work on next: open to-dos in a fixed order, built only from what Leantime already
     * holds. To-dos in a milestone that is in progress come first, then to-dos that are
     * themselves in progress, then the rest; within each, by priority (Critical first), effort
     * (smallest first) and due date (soonest first). Done to-dos and to-dos whose Work Start date
     * is still ahead are left out. To-dos in the "Blocked" status go last: in a project with the
     * default statuses that is the default Blocked status whatever the language; in a project
     * with its own statuses, the one named Blocked.
     *
     * Due dates come back as ISO 8601 in the caller's timezone, like TicketFormatter's.
     *
     * Results stay limited to projects the caller can access (the search behind it scopes them),
     * and to projects where the caller has tickets.view: a named project is checked up front,
     * otherwise each project's to-dos are checked as they're read (no session-project fallback).
     * Every open to-do in scope is read before filtering and ordering, so the total is exact.
     *
     * @param  int|null  $projectId  Limit to one project; null for every project the caller can access.
     * @param  string|null  $tag  Only to-dos with this tag (one tag, or several comma-separated: any of them),
     *                            matched as a whole tag, ignoring case. An agent's tag is its queue.
     * @param  int|null  $userId  Only to-dos assigned to this user (the assignee, not collaborators); 0 for the caller.
     * @param  int  $limit  How many to return (1-50, default 10).
     * @return array{items: array<int, array<string, mixed>>, total: int}
     *
     * @throws \Leantime\Core\Exceptions\AuthorizationException When the caller may not view the project.
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::VIEW, entityScoped: true)]
    public function getNextWork(?int $projectId = null, ?string $tag = null, ?int $userId = null, int $limit = 10): array
    {
        $projectId = $projectId !== null && $projectId > 0 ? $projectId : null;
        if ($projectId !== null) {
            // MCP tools call services directly, so authorize in-body as well.
            $this->authorize(TicketsPermissions::VIEW, $projectId);
        }

        $limit = max(1, min(50, $limit));
        $scope = $projectId !== null ? ['currentProject' => $projectId] : [];

        // Which milestones are in progress, whoever they are assigned to. Every candidate is read
        // before filtering and ordering, so nothing older drops out and the total is exact.
        $milestonesInProgress = [];
        foreach ($this->getAll($scope + ['type' => 'milestone', 'statusType' => 'INPROGRESS']) ?: [] as $milestone) {
            $milestonesInProgress[(int) $milestone['id']] = true;
        }

        $criteria = $scope + ['statusType' => 'NOT_DONE', 'excludeType' => 'milestone'];
        if ($userId !== null) {
            $criteria['users'] = (string) ($userId === 0 ? session('userdata.id') : $userId);
        }

        // The repository matches whole tags, any of them, ignoring case (the findTasks filter).
        $tags = self::tagList($tag);
        if ($tags !== '') {
            $criteria['tags'] = $tags;
        }

        $now = dtHelper()->dbNow();
        $labels = [];
        $work = [];

        // Projects with their own saved statuses are matched by name; the rest by the default
        // Blocked status's id, since cached default names are translated in whichever language
        // read them first.
        $blockedNames = ['status.blocked', $this->language->__('status.blocked')];
        $defaultBlocked = array_keys(array_filter($this->ticketRepository->statusListSeed, fn (array $status): bool => $status['name'] === 'status.blocked'));
        $ownStatuses = [];

        $canView = [];

        foreach ($this->getAll($criteria) ?: [] as $row) {
            // The users filter also matches collaborators; this filter means the assignee.
            if ($userId !== null && (string) ($row['editorId'] ?? '') !== $criteria['users']) {
                continue;
            }

            // getAll() checks project access, not this permission: without a projectId, each
            // project's to-dos still need tickets.view there, like a call that names the project.
            $rowProjectId = (int) $row['projectId'];
            $canView[$rowProjectId] ??= $projectId !== null || $this->can(TicketsPermissions::VIEW, $rowProjectId);
            if (! $canView[$rowProjectId]) {
                continue;
            }

            $labels[$rowProjectId] ??= $this->ticketRepository->getStateLabels($rowProjectId);
            $ownStatuses[$rowProjectId] ??= $this->ticketRepository->hasStoredStateLabels($rowProjectId);
            $label = $labels[$rowProjectId][(int) $row['status']] ?? [];
            $statusType = strtoupper((string) ($label['statusType'] ?? 'NEW'));

            $start = (string) ($row['editFrom'] ?? '');
            if ($statusType === 'DONE' || (dtHelper()->isValidDateString($start) && dtHelper()->parseDbDateTime($start)->greaterThan($now))) {
                continue;
            }

            $milestoneId = (int) ($row['milestoneid'] ?? 0);
            $due = (string) ($row['dateToFinish'] ?? '');
            $item = [
                'id' => (int) $row['id'],
                'headline' => (string) $row['headline'],
                'projectId' => $rowProjectId,
                'projectName' => (string) ($row['projectName'] ?? ''),
                'status' => $this->language->__((string) ($label['name'] ?? '')),
                'statusType' => $statusType,
                'blocked' => $ownStatuses[$rowProjectId]
                    ? in_array($label['name'] ?? '', $blockedNames, true)
                    : in_array((int) $row['status'], $defaultBlocked, true),
                'milestone' => $milestoneId > 0 ? [
                    'id' => $milestoneId,
                    'headline' => (string) ($row['milestoneHeadline'] ?? ''),
                    'inProgress' => isset($milestonesInProgress[$milestoneId]),
                ] : null,
                'priority' => (int) ($row['priority'] ?? 0) > 0 ? (int) $row['priority'] : null,
                'effort' => (float) ($row['storypoints'] ?? 0) > 0 ? (float) $row['storypoints'] : null,
                'dueDate' => self::nextWorkDueDate($due),
                'tags' => self::tagList($row['tags'] ?? ''),
            ];
            $item['reason'] = match (true) {
                $item['blocked'] => 'Blocked',
                $item['milestone'] !== null && $item['milestone']['inProgress'] => 'In a milestone that is in progress',
                $statusType === 'INPROGRESS' => 'In progress',
                default => 'Not started',
            };
            $work[] = $item;
        }

        // Each item's sort key is worked out once, not on every comparison.
        $ranked = array_map(fn (array $item): array => [self::nextWorkRank($item), $item], $work);
        usort($ranked, fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return ['items' => array_slice(array_column($ranked, 1), 0, $limit), 'total' => count($ranked)];
    }

    /**
     * A getNextWork() due date as TicketFormatter shows it: the stored UTC date as ISO 8601 in the
     * caller's timezone.
     *
     * @param  string  $due  The stored dateToFinish.
     * @return string|null The due date, or null when none is set.
     */
    private static function nextWorkDueDate(string $due): ?string
    {
        if (! dtHelper()->isValidDateString($due)) {
            return null;
        }

        return dtHelper()->parseDbDateTime($due)->setToUserTimezone()->toIso8601String();
    }

    /**
     * The sort key of one getNextWork() item: its group (in a milestone that is in progress, in
     * progress, the rest, blocked), then priority, effort, due date and id within the group.
     *
     * @param  array<string, mixed>  $item  A getNextWork() item.
     * @return array<int, int|float>
     */
    private static function nextWorkRank(array $item): array
    {
        $group = match (true) {
            $item['blocked'] => 3,
            $item['milestone'] !== null && $item['milestone']['inProgress'] => 0,
            $item['statusType'] === 'INPROGRESS' => 1,
            default => 2,
        };

        return [
            $group,
            $item['priority'] ?? 6,
            $item['effort'] ?? PHP_INT_MAX,
            $item['dueDate'] !== null ? strtotime($item['dueDate']) : PHP_INT_MAX,
            $item['id'],
        ];
    }

    /**
     * Validate and normalize the API watcher filters of a ticket search (#3700).
     *
     * modifiedAfter/modifiedBefore are parsed (ISO 8601, or the user's date format) and converted
     * to UTC database datetimes; statusType is upper-cased and checked against the known types.
     *
     * @param  array<string, mixed>  $searchCriteria  The raw search criteria.
     * @return array<string, mixed> The criteria with normalized filter values.
     *
     * @throws ValidationException When a filter value is invalid.
     */
    private function normalizeApiTicketFilters(array $searchCriteria): array
    {
        $searchCriteria = TicketRepository::normalizeListFilters($searchCriteria);

        foreach (['modifiedAfter', 'modifiedBefore'] as $dateFilter) {
            if (! isset($searchCriteria[$dateFilter]) || $searchCriteria[$dateFilter] === '') {
                continue;
            }

            try {
                $searchCriteria[$dateFilter] = dtHelper()->parseUserDateTime((string) $searchCriteria[$dateFilter])->formatDateTimeForDb();
            } catch (\Throwable $e) {
                $message = "{$dateFilter} must be an ISO 8601 datetime (e.g. 2026-07-27T00:00:00Z).";

                throw new ValidationException([$dateFilter => [$message]], $message, $e);
            }
        }

        // Overdue as the app decides it (DueDate::isOverdue): the due day is over where the person
        // is, and the to-do isn't done. So due before the start of their today, in UTC.
        $overdue = filter_var($searchCriteria['overdue'] ?? false, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
        unset($searchCriteria['overdue']);
        if ($overdue === null) {
            $message = 'overdue must be true or false.';

            throw new ValidationException(['overdue' => [$message]], $message);
        }

        if (isset($searchCriteria['dueBefore']) && $searchCriteria['dueBefore'] !== '') {
            try {
                // Parsing rolls an impossible day or time over (Feb 30 → Mar 2, 25:00 → 01:00 the next
                // day), which would widen the search.
                $parsed = date_parse((string) $searchCriteria['dueBefore']);
                if (dtHelper()->isImpossibleDay((string) $searchCriteria['dueBefore']) || $parsed['error_count'] > 0 || $parsed['warning_count'] > 0) {
                    throw new \InvalidArgumentException('Impossible day');
                }
                $searchCriteria['dueBefore'] = dtHelper()->parseUserDateTime((string) $searchCriteria['dueBefore'])->formatDateTimeForDb();
            } catch (\Throwable $e) {
                $message = 'dueBefore must be an ISO 8601 datetime (e.g. 2026-07-27T00:00:00Z).';

                throw new ValidationException(['dueBefore' => [$message]], $message, $e);
            }
        }

        if ($overdue) {
            $startOfToday = dtHelper()->userNow()->startOfDay()->formatDateTimeForDb();
            $dueBefore = (string) ($searchCriteria['dueBefore'] ?? '');
            $searchCriteria['dueBefore'] = $dueBefore !== '' && $dueBefore < $startOfToday ? $dueBefore : $startOfToday;
            if (($searchCriteria['statusType'] ?? '') === '') {
                $searchCriteria['statusType'] = 'NOT_DONE';
            }
        }

        if (isset($searchCriteria['statusType']) && $searchCriteria['statusType'] !== '') {
            $allowedTypes = ['NEW' => 'NEW', 'INPROGRESS' => 'INPROGRESS', 'DONE' => 'DONE', 'NOTDONE' => 'NOT_DONE'];
            $statusTypes = [];
            foreach (explode(',', (string) $searchCriteria['statusType']) as $statusType) {
                $compactType = strtoupper(str_replace([' ', '_', '-'], '', trim($statusType)));

                if (! isset($allowedTypes[$compactType])) {
                    $message = 'statusType must be a comma separated list of: NEW, INPROGRESS, DONE, NOT_DONE.';

                    throw new ValidationException(['statusType' => [$message]], $message);
                }

                $statusTypes[] = $allowedTypes[$compactType];
            }

            $searchCriteria['statusType'] = implode(',', array_unique($statusTypes));

            if ($overdue && in_array('DONE', $statusTypes, true)) {
                $message = 'A done to-do is never overdue: leave out DONE, or leave out overdue.';

                throw new ValidationException(['overdue' => [$message]], $message);
            }
        }

        return $searchCriteria;
    }

    private function decorateWithFriendlyStatusLabels(array $tickets): array
    {

        $ticketCounter = 0;
        $projectStatusLabels = [];

        foreach ($tickets as &$ticket) {

            $projectStatusLabels[$ticket['projectId']] ??= $this->ticketRepository->getStateLabels($ticket['projectId']);

            if (isset($projectStatusLabels[$ticket['projectId']][$ticket['status']]) &&
                $projectStatusLabels[$ticket['projectId']][$ticket['status']]['statusType'] !== 'DONE') {
                $ticket['statusLabel'] = $projectStatusLabels[$ticket['projectId']][$ticket['status']]['name'];
            }

        }

        return $tickets;

    }

    public function simpleTicketCounter(?int $userId = null, ?int $project = null, string $status = '', array $types = []): int
    {

        $tickets = $this->ticketRepository->countTicketGroups($userId, $project, $types);

        if ($status != '') {
            $ticketCounter = 0;
            $projectStatusLabels = [];
            // Each row counts the to-dos of one project with one status.
            foreach ($tickets as $ticket) {
                $projectStatusLabels[$ticket['projectId']] ??= $this->ticketRepository->getStateLabels($ticket['projectId']);

                if (
                    $status == 'not_done' &&
                    (int) $ticket['status'] !== self::ARCHIVED_STATUS &&
                    (
                        ! isset($projectStatusLabels[$ticket['projectId']][$ticket['status']]) ||
                        $projectStatusLabels[$ticket['projectId']][$ticket['status']]['statusType'] !== 'DONE'
                    )
                ) {
                    $ticketCounter += $ticket['count'];

                    continue;
                }

                if (
                    isset($projectStatusLabels[$ticket['projectId']][$ticket['status']]['statusType']) && $projectStatusLabels[$ticket['projectId']][$ticket['status']]['statusType'] == $status
                ) {
                    $ticketCounter += $ticket['count'];
                }
            }

            return $ticketCounter;
        }

        return array_sum(array_column($tickets, 'count'));
    }

    /**
     * Retrieves all open user tickets, optionally filtered by user ID and project.
     *
     * @param  int|null  $userId  The user ID to filter tickets. If null, tickets are not filtered by user.
     * @param  int|null  $project  The project ID to filter tickets. If null, tickets are not filtered by project.
     * @return array An array of open user tickets with relevant details such as status labels.
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::VIEW)]
    public function getAllOpenUserTickets(?int $userId = null, ?int $project = null): array
    {

        // Exclude closed projects (state === -1) at the SQL level — "My open
        // tickets" shouldn't surface work from projects that are no longer
        // active (they were padding the mobile task list).
        //
        // Which statuses are open is up to each project. Find the projects first, from the counts, so
        // the finished to-dos (often most of them) aren't read with their text just to be left out.
        $projectStatusLabels = [];
        $openStatuses = [];
        foreach ($this->ticketRepository->countTicketGroups($userId, $project, excludeClosedProjects: true) as $group) {
            $projectId = $group['projectId'] ?? '';
            if (isset($projectStatusLabels[$projectId])) {
                continue;
            }
            $projectStatusLabels[$projectId] = $this->ticketRepository->getStateLabels($group['projectId']);
            // All of its open statuses, not only the ones in use: someone can move a to-do meanwhile.
            $openStatuses[$projectId] = array_keys(array_filter(
                $projectStatusLabels[$projectId],
                fn (array $label) => $label['statusType'] !== 'DONE',
            ));
        }

        $tickets = $this->ticketRepository->simpleTicketQuery($userId, $project, excludeClosedProjects: true, statusesByProject: $openStatuses);

        $ticketArray = [];

        if (is_array($tickets)) {
            $ticketCounter = 0;

            foreach ($tickets as $ticket) {

                if ($ticket['type'] !== 'milestone' && (int) $ticket['status'] !== self::ARCHIVED_STATUS) {
                    $projectStatusLabels[$ticket['projectId']] ??= $this->ticketRepository->getStateLabels($ticket['projectId']);

                    if (isset($projectStatusLabels[$ticket['projectId']][$ticket['status']]) &&
                        $projectStatusLabels[$ticket['projectId']][$ticket['status']]['statusType'] !== 'DONE') {
                        // Ship the resolved status label, class, and type
                        // so mobile (which doesn't preload each project's
                        // status config) can render the correct label
                        // and colour without an extra round trip per
                        // project. Web doesn't need these because it
                        // already has the project config loaded
                        // server-side at render time.
                        $statusConfig = $projectStatusLabels[$ticket['projectId']][$ticket['status']];
                        $ticket['statusLabel'] = $statusConfig['name'];
                        $ticket['statusClass'] = $statusConfig['class'] ?? '';
                        $ticket['statusType'] = $statusConfig['statusType'] ?? '';
                        $ticketArray[] = $ticket;
                    }
                }
            }
        }

        return $ticketArray;
    }

    /**
     * Retrieves scheduled tasks within a given date range and optionally filters by user ID.
     *
     * @param  CarbonImmutable  $dateFrom  The start date and time, expected in UTC.
     * @param  CarbonImmutable  $dateTo  The end date and time, expected in UTC.
     * @param  int|null  $userId  Optional user ID to filter the tasks.
     * @return array Returns an associative array containing the following keys:
     *               - 'totalTasks': An array of all scheduled tasks within the date range.
     *               - 'doneTasks': An array of tasks marked as completed (DONE status).
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::VIEW)]
    public function getScheduledTasks(CarbonImmutable|string $dateFrom, CarbonImmutable|string $dateTo, ?int $userId)
    {
        // Reachable over JSON-RPC: only the authenticated user's own schedule. Every in-app caller
        // already passes the session user; a caller-supplied id would expose another user's tasks.
        $userId = (int) session('userdata.id');

        if (is_string($dateFrom) && dtHelper()->isValidDateString($dateFrom)) {
            $dateFrom = dtHelper()->parseUserDateTime($dateFrom);
        }
        if (is_string($dateTo) && dtHelper()->isValidDateString($dateTo)) {
            $dateTo = dtHelper()->parseUserDateTime($dateTo);
        }

        $totalTasks = $this->ticketRepository->getScheduledTasks($dateFrom, $dateTo, $userId);

        $statusLabels = [];
        $doneTasks = [];

        foreach ($totalTasks as &$ticket) {
            $statusLabels[$ticket['projectId']] ??= $this->ticketRepository->getStateLabels($ticket['projectId']);

            if (isset($statusLabels[$ticket['projectId']][$ticket['status']])) {
                $ticket['statusLabel'] = $statusLabels[$ticket['projectId']][$ticket['status']]['name'];
            } else {
                $ticket['statusLabel'] = 'Unknown';
            }

            if (isset($statusLabels[$ticket['projectId']][$ticket['status']]) && $statusLabels[$ticket['projectId']][$ticket['status']]['statusType'] == 'DONE') {
                $doneTasks[] = $ticket;
            }
        }

        return ['totalTasks' => $totalTasks, 'doneTasks' => $doneTasks];
    }

    /**
     * @throws BindingResolutionException
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::VIEW)]
    public function getAllGrouped($searchCriteria): array
    {
        $ticketGroups = [];

        $tickets = $this->ticketRepository->getAllBySearchCriteria(
            $searchCriteria,
            $searchCriteria['orderBy'] ?? 'date'
        );

        if (
            $searchCriteria['groupBy'] == null
            || $searchCriteria['groupBy'] == ''
            || $searchCriteria['groupBy'] == 'all'
        ) {
            $ticketGroups['all'] = [
                'label' => 'all',
                'id' => 'all',
                'value' => '',
                'class' => '',
                'items' => $tickets,
            ];

            return $ticketGroups;
        }

        // Special handling for due date grouping (computed buckets, not direct field values)
        if ($searchCriteria['groupBy'] == 'dueDate') {
            return $this->groupTicketsByDueDate($tickets);
        }

        // Resolve root parents so sub-tasks of sub-tasks group under the top-level parent
        if ($searchCriteria['groupBy'] === 'dependingTicketId') {
            $tickets = $this->resolveRootParents($tickets);
        }

        $groupByOptions = $this->getGroupByFieldOptions();

        // Sort key of each milestone lane (keyed like $ticketGroups): lanes are keyed by milestone
        // id but ordered by name.
        $milestoneSortKeys = [];

        foreach ($tickets as $ticket) {
            $class = '';
            $moreInfo = '';
            $groupColor = '';
            $sortId = null; // Custom sort ID, defaults to groupedFieldValue if null

            // A to-do without a milestone may store NULL instead of 0 (e.g. one added without
            // picking a milestone); it belongs in the "No Milestone" lane, not off the board.
            if (isset($ticket[$searchCriteria['groupBy']])
                || (in_array($searchCriteria['groupBy'], ['dependingTicketId', 'priority', 'storypoints', 'milestoneid'], true)
                    && array_key_exists($searchCriteria['groupBy'], $ticket))
            ) {
                $groupedFieldValue = strtolower((string) ($ticket[$searchCriteria['groupBy']] ?? '0'));
                // Imports and older records use both empty strings and zero for unset values.
                // Normalize the grouping key as well as the label/id, without changing the ticket.
                if (in_array($searchCriteria['groupBy'], ['priority', 'storypoints'], true) && $groupedFieldValue === '') {
                    $groupedFieldValue = '0';
                }

                if (isset($ticketGroups[$groupedFieldValue])) {
                    $ticketGroups[$groupedFieldValue]['items'][] = $ticket;
                } else {
                    // 'label' is rendered RAW by every consumer (kanban swimlane header,
                    // table/list accordion headers) because some groups embed markup — a type
                    // icon, the assignee avatar. So this switch is the escaping boundary:
                    // every branch must htmlspecialchars any user-controlled text it embeds.
                    switch ($searchCriteria['groupBy']) {
                        case 'status':
                            $status = $this->getStatusLabels();

                            if (isset($status[$groupedFieldValue])) {
                                $label = htmlspecialchars((string) $status[$groupedFieldValue]['name'], ENT_QUOTES, 'UTF-8');
                                $class = $status[$groupedFieldValue]['class'];
                            } else {
                                $label = 'New';
                            }

                            break;
                        case 'priority':
                            $priorities = $this->getPriorityLabels();
                            if (isset($priorities[$groupedFieldValue])) {
                                $label = $priorities[$groupedFieldValue];
                                $class = 'priority-text-'.$groupedFieldValue;
                            } else {
                                $label = 'No Priority Set';
                                $sortId = '999'; // Sort "No Priority" after Lowest (5)
                            }
                            break;
                        case 'storypoints':
                            $efforts = $this->getEffortLabels();
                            $label = $efforts[$groupedFieldValue] ?? 'No Effort Set';
                            // For descending sort: subtract from 100 so higher values sort first
                            // No effort (0 or empty) gets 999 to sort last
                            if (empty($groupedFieldValue) || $groupedFieldValue == '0') {
                                $sortId = '999';
                            } else {
                                $sortId = str_pad((string) (100 - (float) $groupedFieldValue), 6, '0', STR_PAD_LEFT);
                            }
                            break;
                        case 'milestoneid':
                            $label = 'No Milestone Set';
                            $sortId = 'zzz_no_milestone'; // Sort "No Milestone" last alphabetically
                            // getTicket() returns false when the current user can't access the
                            // milestone's project (e.g. a cross-project milestone linked to a goal).
                            // Fall back to the "No Milestone Set" default rather than dereferencing false.
                            $milestone = $ticket['milestoneid'] > 0 ? $this->getTicket($ticket['milestoneid']) : false;
                            if ($milestone) {
                                $color = $milestone->tags;
                                $class = '';
                                $groupColor = $color;

                                try {
                                    $startDate = dtHelper()->parseDbDateTime($milestone->editFrom)->formatDateForUser();
                                } catch (\Exception) {
                                    $startDate = $this->language->__('text.no_date_defined');
                                }

                                try {
                                    $endDate = dtHelper()->parseDbDateTime($milestone->editTo)->formatDateForUser();
                                } catch (\Exception) {
                                    $endDate = $this->language->__('text.no_date_defined');
                                }

                                $statusLabels = $this->getStatusLabels($milestone->projectId);
                                $status = htmlspecialchars((string) ($statusLabels[$milestone->status]['name'] ?? ''), ENT_QUOTES, 'UTF-8');
                                $moreInfo = $this->language->__('label.start').': '.$startDate.' • '.$this->language->__('label.end').': '.$endDate.' • '.$this->language->__('label.status_lowercase').': '.$status;
                                $label = htmlspecialchars((string) $ticket['milestoneHeadline'], ENT_QUOTES, 'UTF-8');
                                $sortId = 'a_'.preg_replace('/[^a-zA-Z0-9_-]/', '_', $ticket['milestoneHeadline']); // Named milestones sort first alphabetically
                            }

                            // The lane id is the milestone id, never its name: two milestones can
                            // share a name, and the id keys the lane's fold state, its counts and
                            // the milestone a card gets when it is dragged into the lane.
                            $milestoneSortKeys[$groupedFieldValue] = $sortId;
                            $sortId = null;

                            break;
                        case 'editorId':
                            $editorName = htmlspecialchars(trim($ticket['editorFirstname'].' '.$ticket['editorLastname']), ENT_QUOTES, 'UTF-8');
                            $label = "<div class='profileImage'><img alt='' src='".BASE_URL.'/api/users?profileImage='.(int) $ticket['editorId']."' /></div> ".$editorName;

                            if ($ticket['editorFirstname'] == '' && $ticket['editorLastname'] == '') {
                                $label = 'Not Assigned to Anyone';
                            }

                            break;
                        case 'sprint':
                            // Rendered raw ({!! !!}) in the kanban swimlane header, so escape the
                            // user-controlled sprint name to prevent stored XSS.
                            $label = htmlspecialchars((string) $ticket['sprintName'], ENT_QUOTES, 'UTF-8');
                            if ($label == '') {
                                $label = 'Not assigned to a sprint';
                            }
                            break;
                        case 'type':
                            $icon = $this->getTypeIcons();
                            $label = "<i class='fa ".($icon[strtolower($ticket['type'])] ?? '')."'></i>".htmlspecialchars((string) $ticket['type'], ENT_QUOTES, 'UTF-8');
                            break;
                        case 'dependingTicketId':
                            if ($ticket['dependingTicketId'] > 0 && ! empty($ticket['parentHeadline'])) {
                                // Rendered raw in the swimlane header — escape the user headline.
                                $label = htmlspecialchars((string) $ticket['parentHeadline'], ENT_QUOTES, 'UTF-8');
                                $sortId = 'a_'.preg_replace('/[^a-zA-Z0-9_-]/', '_', strtolower((string) $ticket['parentHeadline']));
                            } else {
                                $label = $this->language->__('label.no_parent_task');
                                $sortId = 'zzz_no_parent';
                            }
                            break;
                        case 'projectId':
                            // Program cross-project board: group by the ticket's project.
                            $label = htmlspecialchars((string) ($ticket['projectName'] ?? ('Project #'.$groupedFieldValue)), ENT_QUOTES, 'UTF-8');
                            // Becomes $group['id'], which templates interpolate into inline
                            // onclick JS string literals — sanitize like the milestone and
                            // parent-task branches already do.
                            $sortId = 'a_'.preg_replace('/[^a-zA-Z0-9_-]/', '_', strtolower((string) ($ticket['projectName'] ?? $groupedFieldValue)));
                            break;
                        default:
                            $label = htmlspecialchars((string) $groupedFieldValue, ENT_QUOTES, 'UTF-8');
                            break;
                    }

                    $ticketGroups[$groupedFieldValue] = [
                        'label' => $label,
                        'more-info' => $moreInfo,
                        'id' => $sortId ?? strtolower($groupedFieldValue),
                        'value' => $groupedFieldValue,
                        'laneValue' => $this->laneValue($searchCriteria['groupBy'], $groupedFieldValue),
                        'class' => $class,
                        'color' => $groupColor,
                        'items' => [$ticket],
                    ];
                }
            }
        }

        // Sort main groups by appropriate field
        switch ($searchCriteria['groupBy']) {
            case 'milestoneid':
                // Named milestones first, alphabetically; "No Milestone" last
                $ticketGroups = collect($ticketGroups)
                    ->sortBy(fn (array $group, string|int $key) => $milestoneSortKeys[$key] ?? '', SORT_NATURAL)
                    ->values()
                    ->all();
                break;
            case 'status':
            case 'priority':
            case 'storypoints':
            case 'dependingTicketId':
                // Sort by ID for ordered fields
                $ticketGroups = array_sort($ticketGroups, 'id');
                break;
            default:
                // Sort alphabetically by label for other groupings
                $ticketGroups = array_sort($ticketGroups, 'label');
                break;
        }

        return $ticketGroups;
    }

    /**
     * The value a card dropped into a board lane gets, in the form the field takes.
     *
     * A lane's id is only its key (and, for effort and priority, its sort order), so it can't be
     * saved. Lanes without a value save "nothing" the way the field's own picker does: '' for
     * priority and effort, 0 for milestone, user and sprint. An effort or priority the field
     * doesn't know (e.g. 97, saved by an older board) also saves "nothing".
     *
     * @param  string  $groupBy  The grouped field (getAllGrouped()'s groupBy).
     * @param  string  $groupedFieldValue  The lane's grouping value.
     */
    private function laneValue(string $groupBy, string $groupedFieldValue): string
    {
        return match ($groupBy) {
            'priority' => isset($this->getPriorityLabels()[$groupedFieldValue]) ? $groupedFieldValue : '',
            'storypoints' => isset($this->getEffortLabels()[$groupedFieldValue]) ? $groupedFieldValue : '',
            'milestoneid', 'editorId', 'sprint' => $groupedFieldValue === '' ? '0' : $groupedFieldValue,
            default => $groupedFieldValue,
        };
    }

    /**
     * Resolve root parents for each ticket by walking up the parent chain.
     *
     * Ensures sub-tasks of sub-tasks are grouped under the top-level parent
     * rather than their immediate parent. For example, if C -> B -> A,
     * both B and C will have their dependingTicketId set to A's id.
     *
     * @param  array<int, array<string, mixed>>  $tickets
     * @return array<int, array<string, mixed>>
     */
    private function resolveRootParents(array $tickets): array
    {
        // Build a lookup map of ticket IDs to their parent and headline
        $ticketMap = [];
        foreach ($tickets as $ticket) {
            $ticketMap[(int) $ticket['id']] = [
                'dependingTicketId' => $ticket['dependingTicketId'] ?? null,
                'headline' => $ticket['headline'] ?? '',
            ];
        }

        foreach ($tickets as $key => $ticket) {
            if (empty($ticket['dependingTicketId']) || $ticket['dependingTicketId'] <= 0) {
                continue;
            }

            $currentId = (int) $ticket['dependingTicketId'];
            $visited = [(int) $ticket['id']];

            while (true) {
                if (in_array($currentId, $visited)) {
                    break; // Stop walking if we detect a circular reference
                }
                $visited[] = $currentId;

                // Check if this parent also has a parent of its own
                $parentInfo = null;
                if (isset($ticketMap[$currentId])) {
                    $parentInfo = $ticketMap[$currentId];
                } else {
                    $parentTicket = $this->getTicket($currentId);
                    if ($parentTicket !== false) {
                        $parentInfo = [
                            'dependingTicketId' => $parentTicket->dependingTicketId,
                            'headline' => $parentTicket->headline,
                        ];
                        $ticketMap[$currentId] = $parentInfo;
                    }
                }

                if ($parentInfo && ! empty($parentInfo['dependingTicketId']) && (int) $parentInfo['dependingTicketId'] > 0) {
                    $currentId = (int) $parentInfo['dependingTicketId'];

                    continue;
                }

                // This ticket has no parent so it is the root
                break;
            }

            // Point the ticket at the root parent instead of its immediate parent
            if ($currentId !== (int) $ticket['dependingTicketId']) {
                $tickets[$key]['dependingTicketId'] = $currentId;
                $tickets[$key]['parentHeadline'] = $ticketMap[$currentId]['headline'] ?? '';
            }
        }

        return $tickets;
    }

    /**
     * Group tickets by due date into time-based buckets
     *
     * Buckets (in order):
     * 1. Overdue - due_date < today
     * 2. Due This Week - 0-6 days from today (includes today)
     * 3. Due Next Week - 7-13 days from today
     * 4. Due Later - 14+ days from today
     * 5. No Due Date - null/empty due date
     *
     * @param  array  $tickets  Array of ticket data
     * @return array Grouped tickets by due date bucket
     */
    private function groupTicketsByDueDate(array $tickets): array
    {
        // Define buckets in display order with sort IDs
        $bucketDefinitions = [
            'overdue' => [
                'label' => 'Overdue',
                'id' => '0',
                'class' => '',
            ],
            'due-this-week' => [
                'label' => 'Due This Week',
                'id' => '1',
                'class' => '',
            ],
            'due-next-week' => [
                'label' => 'Due Next Week',
                'id' => '2',
                'class' => '',
            ],
            'due-later' => [
                'label' => 'Due Later',
                'id' => '3',
                'class' => '',
            ],
            'no-due-date' => [
                'label' => 'No Due Date',
                'id' => '4',
                'class' => '',
            ],
        ];

        // Initialize all buckets with empty items (so empty buckets still display)
        $ticketGroups = [];
        foreach ($bucketDefinitions as $bucketKey => $bucketDef) {
            $ticketGroups[$bucketKey] = [
                'label' => $bucketDef['label'],
                'id' => $bucketDef['id'],
                'value' => $bucketKey,
                'class' => $bucketDef['class'],
                'more-info' => '',
                'items' => [],
            ];
        }

        // Get today's date at midnight in user's timezone
        $today = dtHelper()->userNow()->startOfDay();

        // Assign each ticket to appropriate bucket
        foreach ($tickets as $ticket) {
            $bucketKey = $this->getDueDateBucket($ticket['dateToFinish'] ?? null, $today);
            $ticketGroups[$bucketKey]['items'][] = $ticket;
        }

        // Sort tickets within each bucket by due date (earliest first)
        // For "No Due Date" bucket, sort by creation date (oldest first)
        foreach ($ticketGroups as $bucketKey => &$group) {
            if ($bucketKey === 'no-due-date') {
                // Sort by creation date (oldest first)
                usort($group['items'], function ($a, $b): int {
                    $dateA = $a['date'] ?? '';
                    $dateB = $b['date'] ?? '';

                    return strcmp($dateA, $dateB);
                });
            } else {
                // Sort by due date (earliest first)
                usort($group['items'], function ($a, $b): int {
                    $dateA = $a['dateToFinish'] ?? '';
                    $dateB = $b['dateToFinish'] ?? '';

                    return strcmp($dateA, $dateB);
                });
            }
        }
        unset($group);

        return $ticketGroups;
    }

    /**
     * Determine which due date bucket a ticket belongs to
     *
     * @param  string|null  $dateToFinish  The ticket's due date
     * @param  CarbonImmutable  $today  Today's date at midnight
     * @return string The bucket key
     */
    private function getDueDateBucket(?string $dateToFinish, CarbonImmutable $today): string
    {
        // Stored in UTC (a user's end-of-day); compare on the user's calendar day (DueDate).
        $dueDate = DueDate::day($dateToFinish, $today->getTimezone());
        if ($dueDate === null) {
            return 'no-due-date';
        }

        $diffDays = $today->diffInDays($dueDate, false); // false = signed difference

        if ($diffDays < 0) {
            return 'overdue';
        }
        if ($diffDays <= 6) {
            return 'due-this-week'; // 0-6 days (includes today)
        }
        if ($diffDays <= 13) {
            return 'due-next-week'; // 7-13 days
        }

        return 'due-later'; // 14+ days
    }

    /**
     * Get status breakdown counts for grouped tickets
     *
     * Calculates ticket counts per status column for each swimlane group.
     * This is used to populate status breakdown visualizations like progress bars.
     *
     * @param  array  $groupedTickets  - Result from getAllGrouped()
     * @param  array  $statusColumns  - Result from getKanbanColumns()
     * @return array Status counts per swimlane with structure:
     *               [
     *               'groupId' => [
     *               'statusCounts' => ['status_id' => count, ...],
     *               'totalCount' => int,
     *               'label' => string,
     *               'id' => string,
     *               'class' => string,
     *               'moreInfo' => string
     *               ]
     *               ]
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::VIEW)]
    public function getStatusBreakdownBySwimlane(array $groupedTickets, array $statusColumns, string $statusField = 'status'): array
    {
        $breakdown = [];

        foreach ($groupedTickets as $groupId => $group) {
            $statusCounts = [];
            $totalCount = 0;

            // Initialize all status columns to 0 (use string keys for consistency)
            foreach ($statusColumns as $statusId => $statusLabel) {
                $statusCounts[(string) $statusId] = 0;
            }

            // Count tickets by status and determine time alert
            $hasOverdue = false;
            $hasDueSoon = false;
            $allStale = true;
            $now = CarbonImmutable::now('UTC');
            $userNow = dtHelper()->userNow();

            foreach ($group['items'] as $ticket) {
                // $statusField is 'statusType' on the program (cross-project) kanban, where
                // columns are semantic status types rather than per-project status keys.
                $status = (string) ($ticket[$statusField] ?? '');
                if (isset($statusCounts[$status])) {
                    $statusCounts[$status]++;
                    $totalCount++;
                }

                // Time alert logic
                // Check for overdue (highest priority): the person's own day, and a done to-do
                // never counts (DueDate). Done to-dos aren't "due soon" either.
                // The legacy no-date values ('0000-00-00 ...', '1969-12-31 00:00:00') mean "no deadline", not a past date.
                // Program boards annotate rows with a lowercase type; a status hidden from the
                // board has no column, so read its type from the ticket's own project.
                $statusType = $ticket['statusType'] ?? (is_array($statusColumns[$status] ?? null) ? ($statusColumns[$status]['statusType'] ?? null) : null);
                if (($statusType === null || $statusType === '') && isset($ticket['projectId'])) {
                    $statusType = $this->statusTypeOf($ticket['status'] ?? null, (int) $ticket['projectId']);
                }
                $isDone = strtoupper((string) $statusType) === 'DONE';
                $dueDate = $this->parseDbDateTimeOrNull($ticket['dateToFinish'] ?? null);
                if ($dueDate !== null && ! $isDone) {
                    if (DueDate::isOverdue($ticket['dateToFinish'], $userNow)) {
                        $hasOverdue = true;
                    } elseif ($now->diffInDays($dueDate) <= 3) {
                        $hasDueSoon = true;
                    }
                }

                // Check for stale (no activity for 14+ days)
                $lastActivity = $this->parseDbDateTimeOrNull($ticket['modified'] ?? null)
                    ?? $this->parseDbDateTimeOrNull($ticket['date'] ?? null);
                if ($lastActivity === null || $lastActivity->diffInDays($now) < 14) {
                    $allStale = false;
                }
            }

            // Determine which time alert to show (priority: overdue > dueSoon > stale)
            $timeAlert = null;
            if ($hasOverdue) {
                $timeAlert = 'overdue';
            } elseif ($hasDueSoon) {
                $timeAlert = 'dueSoon';
            } elseif ($allStale && $totalCount > 0) {
                $timeAlert = 'stale';
            }

            // Use string version of group['id'] as key for consistent lookup in template
            $breakdown[(string) $group['id']] = [
                'statusCounts' => $statusCounts,
                'totalCount' => $totalCount,
                'label' => $group['label'],
                'id' => $group['id'],
                'class' => $group['class'] ?? '',
                'moreInfo' => $group['more-info'] ?? '',
                'timeAlert' => $timeAlert,
            ];
        }

        return $breakdown;
    }

    /**
     * Tickets of a project that may serve as the parent of $ticket.
     *
     * The project defaults to the session project. Whatever it resolves to, the caller must hold
     * tickets.view in THAT project; an unresolvable/non-positive project or a denied one yields
     * an empty list (never the unscoped all-projects query).
     *
     * @param  TicketModel  $ticket  The ticket whose possible parents are listed.
     * @param  string  $projectId  Project id, or 'currentProject' for the session project.
     * @return array<int, TicketModel>
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::VIEW)]
    public function getAllPossibleParents(TicketModel $ticket, string $projectId = 'currentProject'): array
    {
        $rawProjectId = $projectId === 'currentProject' ? session('currentProject') : $projectId;

        $resolvedProjectId = filter_var($rawProjectId, FILTER_VALIDATE_INT);
        if ($resolvedProjectId === false || $resolvedProjectId <= 0) {
            return [];
        }

        if (! $this->can(TicketsPermissions::VIEW, $resolvedProjectId)) {
            return [];
        }

        $results = $this->ticketRepository->getAllPossibleParents($ticket, $resolvedProjectId);

        if (is_array($results)) {
            return $results;
        } else {
            return [];
        }
    }

    /**
     * The first to-dos to offer as the parent of $ticket, newest first, or the ones matching a term.
     * Same rules as getAllPossibleParents(), with only what a list shows.
     *
     * @param  TicketModel  $ticket  The to-do; one without an id is new.
     * @param  string  $term  Part of the title or the id, '' for every to-do.
     * @return array{choices: array<int, object{id: int, headline: string}>, more: bool}
     */
    #[RequiresPermission(TicketsPermissions::VIEW)]
    public function getParentChoices(TicketModel $ticket, int $projectId, string $term = ''): array
    {
        if ($projectId <= 0 || ! $this->can(TicketsPermissions::VIEW, $projectId)) {
            return ['choices' => [], 'more' => false];
        }

        $choices = $this->ticketRepository->getParentChoices((int) $ticket->id, $projectId, $term, self::LIST_CHOICES + 1);
        $more = count($choices) > self::LIST_CHOICES;
        $choices = array_slice($choices, 0, self::LIST_CHOICES);

        // The list must hold the current parent, or saving would clear it.
        $parentId = (int) $ticket->dependingTicketId;
        if ($term === '' && $more && $parentId > 0 && ! in_array($parentId, array_map(intval(...), array_column($choices, 'id')), true)) {
            array_unshift($choices, ...$this->ticketRepository->getParentChoices((int) $ticket->id, $projectId, '', 1, $parentId));
        }

        return ['choices' => $choices, 'more' => $more];
    }

    /**
     * Retrieves a ticket based on its ID if the user has access to the associated project.
     *
     * @param  int|string  $id  The ID of the ticket to retrieve.
     * @return TicketModel|bool The ticket object if found and accessible, or false otherwise.
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::VIEW)]
    public function getTicket($id): TicketModel|bool
    {

        $ticket = $this->ticketRepository->getTicket($id);

        // Check if user is allowed to see ticket
        if ($ticket && $this->projectService->isUserAssignedToProject(session('userdata.id'), $ticket->projectId)) {
            return $ticket;
        }

        return false;
    }

    /**
     * @api
     */
    #[RequiresPermission(TicketsPermissions::VIEW, projectIdParam: 'projectId')]
    public function getLastTickets($projectId, int $limit = 5): bool|array
    {

        $searchCriteria = $this->prepareTicketSearchArray(['currentProject' => $projectId, 'users' => '', 'status' => 'not_done', 'sprint' => '', 'limit' => $limit]);
        $allTickets = $this->ticketRepository->getAllBySearchCriteria($searchCriteria, 'date', $limit);

        // Get status labels for the project
        $statusLabels = $this->getStatusLabels($projectId);

        // Add status label to each ticket
        if (is_array($allTickets)) {
            foreach ($allTickets as &$ticket) {
                if (isset($statusLabels[$ticket['status']])) {
                    $ticket['statusLabel'] = $statusLabels[$ticket['status']]['name'];
                } else {
                    $ticket['statusLabel'] = 'Unknown';
                }
            }
        }

        return $allTickets;
    }

    /**
     * Retrieves the open tickets assigned to a user that are due this week and later, optionally
     * narrowed to a single project, with optional inclusion of completed tickets and milestones.
     *
     * This is a "my work" view (filtered by $userId). $projectId is optional: pass a project id to
     * narrow to it (the dispatch gate then runs the per-project membership check), or omit it / pass
     * 0 for the cross-project view mobile's Tasks tab uses. When no concrete project resolves, the
     * enforcer has no project to scope to (the session project is null on Bearer), so tickets.view
     * is evaluated against the user's global role — a user can always see their own assigned
     * tickets. A mandatory $projectId here previously fail-closed (-32001 on 0, -32602 when omitted)
     * for every role, breaking the mobile Tasks tab.
     *
     * @param  int  $userId  The ID of the user whose tickets are to be retrieved.
     * @param  int|string|null  $projectId  Optional project to narrow to; null/0/'' = across all the user's projects.
     * @param  bool  $includeDoneTickets  Whether to include tickets marked as done. Default is false.
     * @param  bool  $includeMilestones  Whether to include milestones in the results. Default is false.
     * @param  array{from?: string|null, until?: string|null}|null  $onCalendar  Only what a calendar shows between two UTC times
     *                                                                           (TicketRepository::applyCalendarFilter()).
     * @return array Returns an array of grouped tickets categorized by their due date (e.g.,
     *               overdue, this week, later).
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::VIEW, projectIdParam: 'projectId')]
    public function getOpenUserTicketsThisWeekAndLater($userId, $projectId = null, bool $includeDoneTickets = false, bool $includeMilestones = false, ?int $limit = null, ?int $offset = null, ?string $group = null, ?array $onCalendar = null): array
    {

        if ($includeDoneTickets) {
            $searchStatus = 'all';
        } else {
            $searchStatus = 'not_done';
        }
        $searchCriteria = $this->prepareTicketSearchArray(['currentProject' => $projectId, 'currentUser' => $userId, 'users' => $userId, 'status' => $searchStatus, 'sprint' => '']);
        if ($includeMilestones) {
            $searchCriteria['excludeType'] = '';
        }
        if ($onCalendar !== null) {
            $searchCriteria['onCalendar'] = $onCalendar;
        }
        $allTickets = $this->ticketRepository->getAllBySearchCriteria(
            searchCriteria: $searchCriteria,
            sort: 'duedate',
            limit: $limit,
            includeCounts: false,
            offset: $offset);

        // A calendar needs only the projects it shows, and the loop below loads those.
        $statusLabels = $onCalendar === null ? $this->getAllStatusLabelsByUserId($userId) : [];

        $tickets = [];

        foreach ($allTickets as $row) {
            // There is a non zero chance that a user has tasks assigned to them while not being part of the project
            // Need to get those status labels as well
            $statusLabels[$row['projectId']] ??= $this->ticketRepository->getStateLabels($row['projectId']);

            // There is a chance that the status was removed after it was assigned to a ticket
            if (isset($statusLabels[$row['projectId']][$row['status']]) && ($statusLabels[$row['projectId']][$row['status']]['statusType'] != 'DONE' || $includeDoneTickets)) {
                if ($row['dateToFinish'] == '0000-00-00 00:00:00' || $row['dateToFinish'] == '1969-12-31 00:00:00' || $row['dateToFinish'] == null) {
                    if (isset($tickets['later']['tickets'])) {
                        $tickets['later']['tickets'][] = $row;
                    } else {
                        $tickets['later'] = [
                            'labelName' => 'subtitles.due_later',
                            'groupValue' => '',
                            'tickets' => [$row],
                            'order' => 3,
                        ];
                    }
                } else {
                    $today = dtHelper()->userNow()->setToDbTimezone();

                    try {
                        $dbDueDate = dtHelper()->parseDbDateTime($row['dateToFinish']);
                    } catch (\Exception $e) {
                        Log::warning('Error in DB Due date parsing: '.$e->getMessage());
                        $dbDueDate = dtHelper()->userNow()->addYears();
                    }

                    $nextFriday = dtHelper()->userNow()->endOfWeek(CarbonInterface::FRIDAY)->setToDbTimezone();

                    if ($dbDueDate <= $nextFriday && $dbDueDate >= $today) {
                        if (isset($tickets['thisWeek']['tickets'])) {
                            $tickets['thisWeek']['tickets'][] = $row;
                        } else {
                            $tickets['thisWeek'] = [
                                'labelName' => 'subtitles.due_this_week',
                                'tickets' => [$row],
                                'groupValue' => $dbDueDate->formatDateTimeForDb(),
                                'order' => 2,
                            ];
                        }
                    } elseif ($dbDueDate <= $today) {
                        if (isset($tickets['overdue']['tickets'])) {
                            $tickets['overdue']['tickets'][] = $row;
                        } else {
                            $tickets['overdue'] = [
                                'labelName' => 'subtitles.overdue',
                                'tickets' => [$row],
                                'groupValue' => $dbDueDate->formatDateTimeForDb(),
                                'order' => 1,
                            ];
                        }
                    } else {
                        if (isset($tickets['later']['tickets'])) {
                            $tickets['later']['tickets'][] = $row;
                        } else {
                            $tickets['later'] = [
                                'labelName' => 'subtitles.due_later',
                                'tickets' => [$row],
                                'groupValue' => '',
                                'order' => 3,
                            ];
                        }
                    }
                }
            }
        }

        // $ticketsSorted = array_sort($tickets, 'order');

        return $tickets;
    }

    /**
     * @api
     */
    #[RequiresPermission(TicketsPermissions::VIEW, projectIdParam: 'projectId')]
    public function getOpenUserTicketsByProject($userId, $projectId = null, bool $includeMilestones = false, ?int $limit = null, ?int $offset = null, ?string $group = null): array
    {

        $searchCriteria = $this->prepareTicketSearchArray(['currentProject' => $projectId, 'users' => $userId, 'status' => '', 'sprint' => '']);
        if ($includeMilestones) {
            $searchCriteria['excludeType'] = '';
        }
        $allTickets = $this->ticketRepository->getAllBySearchCriteria(
            searchCriteria: $searchCriteria,
            sort: 'duedate',
            limit: $limit,
            includeCounts: false,
            offset: $offset);

        $statusLabels = $this->getAllStatusLabelsByUserId($userId);

        $tickets = [];

        foreach ($allTickets as $row) {
            // Only include todos that are not done
            if (
                isset($statusLabels[$row['projectId']]) &&
                isset($statusLabels[$row['projectId']][$row['status']]) &&
                $statusLabels[$row['projectId']][$row['status']]['statusType'] != 'DONE'
            ) {
                if (isset($tickets[$row['projectId']])) {
                    $tickets[$row['projectId']]['tickets'][] = $row;
                } else {
                    $tickets[$row['projectId']] = [
                        'labelName' => $row['clientName'].' / '.$row['projectName'],
                        'tickets' => [$row],
                        'groupValue' => $row['projectId'],
                    ];
                }
            }
        }

        return $tickets;
    }

    /**
     * @api
     */
    #[RequiresPermission(TicketsPermissions::VIEW, projectIdParam: 'projectId')]
    public function getOpenUserTicketsByPriority($userId, $projectId = null, bool $includeMilestones = false, ?int $limit = null, ?int $offset = null, ?string $group = null): array
    {

        $searchCriteria = $this->prepareTicketSearchArray(['currentProject' => $projectId, 'users' => $userId, 'status' => '', 'sprint' => '']);
        if ($includeMilestones) {
            $searchCriteria['excludeType'] = '';
        }

        $allTickets = $this->ticketRepository->getAllBySearchCriteria(
            searchCriteria: $searchCriteria,
            sort: 'priority',
            limit: $limit,
            includeCounts: false,
            offset: $offset);
        $statusLabels = $this->getAllStatusLabelsByUserId($userId);

        $tickets = [];

        foreach ($allTickets as $row) {
            // Only include todos that are not done
            if (
                isset($statusLabels[$row['projectId']]) &&
                isset($statusLabels[$row['projectId']][$row['status']]) &&
                $statusLabels[$row['projectId']][$row['status']]['statusType'] != 'DONE'
            ) {

                if (empty($row['priority'])) {
                    $row['priority'] = 999;
                    $label = 'Unset';
                } else {
                    $label = $this->ticketRepository->priority[$row['priority']];
                }

                if (isset($tickets[$row['priority']])) {
                    $tickets[$row['priority']]['tickets'][] = $row;
                } else {
                    // If the priority is not set, the label for priority not defined is used.
                    if (empty($this->ticketRepository->priority[$row['priority']])) {
                        $label = $this->language->__('label.priority_not_defined');
                    }
                    $tickets[$row['priority']] = [
                        'labelName' => $label,
                        'tickets' => [$row],
                        'groupValue' => $row['priority'],
                    ];
                }
            }
        }

        // Sort by group keys which are priority integers
        ksort($tickets);

        return $tickets;
    }

    /**
     * @api
     */
    #[RequiresPermission(TicketsPermissions::VIEW, projectIdParam: 'projectId')]
    public function getOpenUserTicketsBySprint($userId, $projectId = null, bool $includeMilestones = false, ?int $limit = null, ?int $offset = null, ?string $group = null): array
    {

        $searchCriteria = $this->prepareTicketSearchArray(['currentProject' => $projectId, 'users' => $userId, 'status' => '', 'sprint' => '']);
        if ($includeMilestones) {
            $searchCriteria['excludeType'] = '';
        }
        $allTickets = $this->ticketRepository->getAllBySearchCriteria(
            searchCriteria: $searchCriteria,
            sort: 'duedate',
            limit: $limit,
            includeCounts: false,
            offset: $offset);

        $statusLabels = $this->getAllStatusLabelsByUserId($userId);

        $tickets = [];

        foreach ($allTickets as $row) {
            $sprint = $row['sprint'] ?? 'backlog';
            $sprintName = empty($row['sprintName']) ? $this->language->__('label.not_assigned_to_sprint') : $row['sprintName'];

            // Only include todos that are not done
            if (
                isset($statusLabels[$row['projectId'] ?? '']) &&
                isset($statusLabels[$row['projectId']][$row['status']]) &&
                $statusLabels[$row['projectId']][$row['status']]['statusType'] != 'DONE'
            ) {
                if (isset($tickets[$sprint])) {
                    $tickets[$sprint]['tickets'][] = $row;
                } else {
                    $tickets[$sprint] = [
                        'labelName' => $row['projectName'].' / '.$sprintName,
                        'tickets' => [$row],
                        'groupValue' => $row['sprint'].'-'.$row['projectId'],
                    ];
                }
            }
        }

        return $tickets;
    }

    /**
     * Retrieves all milestones based on the provided search criteria and sort option.
     *
     * @param  mixed  $searchCriteria  Search parameters (array). Must be scoped to a project — either a single
     *                                 'currentProject' id (> 0) or a non-empty comma-separated 'projects'
     *                                 set (used by program/cross-project boards).
     * @param  string  $sortBy  The sorting option for the milestones. Defaults to 'standard'.
     * @return array Milestones sorted hierarchically; an empty array when the criteria are not project-scoped.
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::VIEW)]
    public function getAllMilestones($searchCriteria, string $sortBy = 'standard'): array
    {
        // Proceed when scoped to a single project (currentProject) OR to a set of projects
        // (the multi-project `projects` filter used by program boards). The currentProject
        // access is null-coalesced so a projects-only criteria array doesn't warn.
        $isScoped = is_array($searchCriteria)
            && ((($searchCriteria['currentProject'] ?? 0) > 0) || ! empty($searchCriteria['projects']));

        if ($isScoped) {
            $items = $this->ticketRepository->getAllMilestones($searchCriteria, $sortBy) ?: [];

            return $this->sortItemsHierarchically($items);
        }

        return [];
    }

    /**
     * Logged hours of the milestones in a project's milestone table: their own and those of their
     * to-dos, as the reports count them. Other rows are left out, so a to-do keeps its own hours.
     *
     * @internal Not for JSON-RPC: pass only rows the person can see.
     *
     * @param  iterable<array<string, mixed>>  $rows  Milestones and to-dos with id and type
     * @return array<int, string> Hours by milestone id, as "137.50"
     */
    public function getLoggedHoursOfMilestones(iterable $rows): array
    {
        $milestoneIds = collect($rows)->filter(fn ($row): bool => strtolower((string) ($row['type'] ?? '')) === 'milestone')
            ->map(fn ($row): int => (int) $row['id'])->unique()->values()->all();
        $hours = $this->ticketRepository->sumLoggedHoursByMilestone($milestoneIds);

        return array_map(
            fn (int $id): string => number_format($hours[$id] ?? 0, 2, '.', ''),
            array_combine($milestoneIds, $milestoneIds)
        );
    }

    private function buildTicketTree(array $elements, $parentId = 0): array
    {

        $branch = [];

        foreach ($elements as $element) {

            $elementParentId = null;
            if ($element->type === 'milestone') {
                $elementParentId = $element->milestoneid;
            } elseif ($element->dependingTicketId > 0) {
                $elementParentId = $element->dependingTicketId;
            } elseif ($element->milestoneid > 0) {
                $elementParentId = $element->milestoneid;
            }

            $elementParentId ??= 0;

            if ($elementParentId === $parentId) {
                $children = $this->buildTicketTree($elements, $element->id);
                if ($children) {
                    usort($children, function ($a, $b): int {

                        if ($a->sortIndex > 0 && $b->sortIndex > 0) {
                            return $a->sortIndex > $b->sortIndex ? 1 : -1;
                        }

                        // Otherwise compare dates
                        if (dtHelper()->isValidDateString($a->editFrom) && dtHelper()->isValidDateString($b->editFrom)) {
                            if (dtHelper()->parseDbDateTime($a->editFrom) > dtHelper()->parseDbDateTime($b->editFrom)) {
                                return 1;
                            } elseif (dtHelper()->parseDbDateTime($a->editFrom) < dtHelper()->parseDbDateTime($b->editFrom)) {
                                return -1;
                            }
                        }

                        return 0;
                    });

                    $element->children = $children;
                }
                $branch[] = $element;
            }
        }

        return $branch;
    }

    private function flattenTree($items, &$r): void
    {
        foreach ($items as $item) {
            $c = isset($item->children) ? $item->children : null;
            unset($item->children);
            $r[] = $item;
            if ($c) {
                $this->flattenTree($c, $r);
            }
        }
    }

    private function sortItemsHierarchically($items): array
    {
        $tree = [];
        $lookup = [];

        $tree = $this->buildTicketTree($items);

        $flattened = [];
        $this->flattenTree($tree, $flattened);
        $final = $flattened;
        $sortKey = 0;
        foreach ($flattened as &$item) {
            $sortKey++;
            $item->sortIndex = $sortKey;
        }

        return $flattened;
    }

    private function sortTicketsWithinMilestone($tickets): array
    {
        usort($tickets, function ($a, $b) {
            // First priority: Dependencies
            if ($a->dependingTicketId == $b->id) {
                return 1;
            }
            if ($b->dependingTicketId == $a->id) {
                return -1;
            }

            // Second priority: sortIndex
            if ($a->sortIndex !== '' && $b->sortIndex !== '') {
                if ($a->sortIndex != $b->sortIndex) {
                    return $a->sortIndex - $b->sortIndex;
                }
            }

            // Third priority: editFrom date
            if ($a->editFrom && $b->editFrom) {
                return strtotime($a->editFrom) - strtotime($b->editFrom);
            }

            return $a->id - $b->id;
        });

        return $tickets;
    }

    /**
     * @api
     */
    #[RequiresPermission(TicketsPermissions::VIEW)]
    public function getAllMilestonesOverview(bool $includeArchived = false, string $sortBy = 'duedate', bool $includeTasks = false, int $clientId = 0, array $searchCriteria = []): false|array
    {

        $searchParams = ['sprint' => '', 'type' => 'milestone', 'clients' => $clientId];

        // Apply search criteria if provided
        if ($searchCriteria !== []) {
            // Map search criteria to repository parameters
            if (isset($searchCriteria['status']) && $searchCriteria['status'] !== '') {
                $searchParams['status'] = $searchCriteria['status'];
            }
            if (isset($searchCriteria['users']) && $searchCriteria['users'] !== '') {
                $searchParams['users'] = $searchCriteria['users'];
            }
            if (isset($searchCriteria['milestone']) && $searchCriteria['milestone'] !== '') {
                $searchParams['milestone'] = $searchCriteria['milestone'];
            }
            if (isset($searchCriteria['term']) && $searchCriteria['term'] !== '') {
                $searchParams['term'] = $searchCriteria['term'];
            }
            if (isset($searchCriteria['priority']) && $searchCriteria['priority'] !== '') {
                $searchParams['priority'] = $searchCriteria['priority'];
            }
            if (isset($searchCriteria['currentProject']) && $searchCriteria['currentProject'] !== '') {
                $searchParams['currentProject'] = $searchCriteria['currentProject'];
            }
        }

        $allProjectMilestones = $this->ticketRepository->getAllMilestones($searchParams);

        return $allProjectMilestones;
    }

    /**
     * @api
     */
    #[RequiresPermission(TicketsPermissions::VIEW)]
    public function getAllMilestonesByUserProjects($userId): array
    {

        $milestones = [];

        $userProjects = $this->projectService->getProjectsAssignedToUser($userId);
        if ($userProjects) {
            foreach ($userProjects as $project) {
                $allProjectMilestones = $this->getAllMilestones(['sprint' => '', 'type' => 'milestone', 'currentProject' => $project['id']]);
                $milestones[$project['id']] = $allProjectMilestones;
            }
        }

        if (session()->exists('currentProject')) {
            $allProjectMilestones = $this->getAllMilestones(['sprint' => '', 'type' => 'milestone', 'currentProject' => session('currentProject')]);
            $milestones[session('currentProject')] = $allProjectMilestones;
        }

        // There is a non zero chance that a user has tickets assigned to them without a project assignment.
        // Checking user assigned tickets to see if there are missing projects.
        $allTickets = $this->ticketRepository->getAllBySearchCriteria(['currentProject' => '', 'users' => $userId, 'status' => 'not_done', 'sprint' => ''], 'duedate');

        foreach ($allTickets as $row) {
            if (! isset($milestones[$row['projectId']])) {
                $allProjectMilestones = $this->getAllMilestones(['sprint' => '', 'type' => 'milestone', 'currentProject' => session('currentProject')]);

                $milestones[$row['projectId']] = $allProjectMilestones;
            }
        }

        return $milestones;
    }

    /**
     * Calculate the progress of a milestone based on the tickets associated with it.
     *
     * @param  int|string  $milestoneId  ID of the milestone.
     * @return float The progress of the milestone as a percentage.
     *
     * @throws EntryNotFoundException If the milestone with the given ID is not found.
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::VIEW)]
    public function getMilestoneProgress(int|string $milestoneId): float
    {

        if (is_numeric($milestoneId)) {
            $milestoneId = (int) $milestoneId;
        }

        $milestone = $this->getTicket($milestoneId);
        if (! $milestone) {
            throw new EntryNotFoundException("Can't find milestone");
        }

        $tickets = $this->ticketRepository->getAllBySearchCriteria($this->milestoneProgressSearch((int) $milestone->projectId, [$milestoneId]));

        return self::progressOf($tickets ?: [], $this->getStatusLabels($milestone->projectId));
    }

    /**
     * The search for the to-dos that count towards the progress of these milestones, whatever sprint is open.
     *
     * @param  array<int, int|string>  $milestoneIds  Milestones of this project.
     * @return array<string, mixed>
     */
    private function milestoneProgressSearch(int $projectId, array $milestoneIds): array
    {
        // Status "all": archived to-dos count too, as done unless the archived status is "Not counted".
        $search = $this->prepareTicketSearchArray(['milestone' => implode(',', $milestoneIds), 'currentProject' => $projectId, 'status' => 'all']);
        $search['sprint'] = '';

        return $search;
    }

    /**
     * The progress of each milestone in the list, as getMilestoneProgress() works it out, with one
     * query per project for the to-dos of all its milestones.
     *
     * @param  array<int, object>  $milestones  Rows with id, type and projectId.
     * @return array<int, float> Percent done (0-100) by milestone id.
     *
     * @throws EntryNotFoundException When the person can't see a milestone's project.
     */
    private function milestoneProgressById(array $milestones): array
    {
        $idsByProject = [];
        foreach ($milestones as $milestone) {
            if ($milestone->type == 'milestone') {
                $idsByProject[(int) $milestone->projectId][] = (int) $milestone->id;
            }
        }

        $progress = [];
        foreach ($idsByProject as $projectId => $ids) {
            if (! $this->projectService->isUserAssignedToProject(session('userdata.id'), $projectId)) {
                throw new EntryNotFoundException("Can't find milestone");
            }

            $todos = array_fill_keys($ids, []);
            foreach ($this->ticketRepository->getAllBySearchCriteria($this->milestoneProgressSearch($projectId, $ids)) ?: [] as $ticket) {
                $todos[(int) $ticket['milestoneid']][] = $ticket;
            }

            $statusLabels = $this->getStatusLabels($projectId);
            foreach ($ids as $id) {
                $progress[$id] = self::progressOf($todos[$id], $statusLabels);
            }
        }

        return $progress;
    }

    /**
     * Percent done (0-100) of a set of to-dos: each to-do weighs its effort (default 3) times a
     * priority factor (priority 1 weighs 2, 5 weighs 1), and the done ones' share of the total is
     * the progress. To-dos in a "Not counted" status are left out. Milestone progress uses it.
     *
     * @param  iterable<array<string, mixed>>  $tickets  To-do rows with storypoints, priority and status, archived ones included.
     * @param  array<int|string, array<string, mixed>>  $statusLabels  The project's status labels, with statusType.
     */
    public static function progressOf(iterable $tickets, array $statusLabels): float
    {
        $defaultEffort = 3;
        $defaultPriority = 3; // low number high priority high priority 1-5 low priority

        // We want to take priority into consideration but not make it the main driver.
        $priorityFactor = [
            1 => 2,
            2 => 1.75,
            3 => 1.5,
            4 => 1.25,
            5 => 1,
        ];

        $totalScore = 0;
        $doneScore = 0;
        $notCounted = TicketRepository::notCountedStatusIds($statusLabels);

        foreach ($tickets as $ticket) {
            if (is_numeric($ticket['status']) && in_array((int) $ticket['status'], $notCounted, true)) {
                continue;
            }

            $effort = empty($ticket['storypoints']) ? $defaultEffort : $ticket['storypoints'];
            $priority = empty($ticket['priority']) ? $defaultPriority : $ticket['priority'];

            $ticketScore = $effort * ($priorityFactor[$priority] ?? 1);

            $totalScore += $ticketScore;

            if (
                isset($statusLabels[$ticket['status']])
                && TicketRepository::progressStatusType($ticket['status'], $statusLabels[$ticket['status']]) === 'DONE'
            ) {
                $doneScore += $ticketScore;
            }
        }

        if ($totalScore == 0) {
            return (float) 0;
        }

        return (float) ($doneScore / $totalScore * 100);
    }

    public function getBulkMilestoneProgress(array $milestones)
    {
        if ($milestones === []) {
            return $milestones;
        }

        $progress = $this->milestoneProgressById($milestones);

        foreach ($milestones as &$milestone) {
            if ($milestone->type == 'milestone') {
                $milestone->percentDone = $progress[(int) $milestone->id];

                // Handle associated tickets
                if (isset($milestone->tickets)) {
                    $milestone->tickets = $this->sortTicketsWithinMilestone($milestone->tickets);
                }
            }
        }

        return $milestones;
    }

    /**
     * The person's to-dos that are done and were set to a Done status in the last week, each once.
     *
     * @param  int  $userId  The person.
     * @param  int|null  $projectId  One project, or null for all of the person's projects.
     * @return array<int, array<string, mixed>> The to-dos.
     *
     * @internal Not exposed over JSON-RPC: $userId is caller-supplied and unverified, so it would
     *           expose another user's work. The Welcome widget calls it for the session user.
     */
    public function getRecentlyCompletedTicketsByUser(int $userId, ?int $projectId = null): array
    {

        // Get status labels
        $statusLabelsByProject = [];

        if ($projectId === null) {
            $userProjects = $this->projectService->getProjectsAssignedToUser($userId);

            if ($userProjects) {
                foreach ($userProjects as $project) {
                    $statusLabelsByProject[$project['id']] = $this->ticketRepository->getStateLabels($project['id']);
                }
            }
        } else {
            $statusLabelsByProject[$projectId] = $this->ticketRepository->getStateLabels($projectId);
        }

        // Get tickets recently set to done (history table)

        $dateTime = new DateTime;
        $dateTime->modify('-1 week');

        // Which to-dos changed at all first: that is a handful, all done to-dos can be thousands.
        $changedIds = $this->ticketHistoryRepo->getIdsWithRecentStatusChange($dateTime, $userId);
        if ($changedIds === []) {
            return [];
        }

        $searchCriteria = $this->prepareTicketSearchArray(['currentProject' => '', 'users' => $userId, 'status' => 'done', 'sprint' => '', 'limit' => null, 'ids' => implode(',', $changedIds)]);
        $myCompletedTasks = $this->getAll($searchCriteria) ?: [];

        $recentStatusChanges = $this->ticketHistoryRepo->getRecentStatusChanges(
            $dateTime,
            array_map(intval(...), array_column($myCompletedTasks, 'id'))
        );

        $doneTasks = [];
        foreach ($myCompletedTasks as $ticket) {
            foreach ($recentStatusChanges[(int) $ticket['id']] ?? [] as $status) {
                if (($statusLabelsByProject[$ticket['projectId']][$status]['statusType'] ?? '') === 'DONE') {
                    $doneTasks[] = $ticket;
                    break; // Once per to-do, however often it was done or then archived.
                }
            }
        }

        return $doneTasks;
    }

    /**
     * @internal Not exposed over JSON-RPC: $userId is caller-supplied and unverified, so it would
     *           expose another user's work. The Welcome widget calls it for the session user.
     */
    public function goalsRelatedToWork(int $userId, $projectId = null)
    {
        $milestoneIds = [];
        $statusLabels = [];
        foreach ($this->ticketRepository->countTicketGroups($userId, null, excludeClosedProjects: true) as $group) {
            if ($group['milestoneid'] <= 0 || strtolower($group['type']) === 'milestone' || (int) $group['status'] === -1) {
                continue;
            }

            $statusLabels[$group['projectId']] ??= $this->ticketRepository->getStateLabels($group['projectId']);
            $status = $statusLabels[$group['projectId']][$group['status']] ?? null;
            if ($status !== null && strtoupper((string) $status['statusType']) !== 'DONE') {
                $milestoneIds[] = $group['milestoneid'];
            }
        }

        return array_column($this->goalcanvasService->getGoalsByMilestones(array_values(array_unique($milestoneIds))), null, 'id');
    }

    /**
     * @api
     */
    #[RequiresPermission(TicketsPermissions::VIEW)]
    public function getAllSubtasks(int $ticketId): false|array
    {
        // Subtasks are read by parent id only, so fence on the parent: a caller who cannot see the
        // parent ticket (or whose id names nothing) gets no children from another project.
        if (! $this->getTicket($ticketId)) {
            return [];
        }

        // TODO: Refactor to be recursive
        return $this->ticketRepository->getAllSubtasks($ticketId);
    }

    /**
     * Planned and logged hours of a To-Do's direct subtasks, so the parent can show totals
     * "including subtasks" (#1798). Time logged on a subtask is booked against the subtask's own
     * id, never the parent's, so adding these to the parent's own figures cannot double count.
     *
     * Only subtasks the current user may view are counted (a subtask can live in another project
     * than its parent, e.g. after the parent was moved); subtaskCount is the number actually
     * included. Logged hours come from one SUM query over the included ids.
     *
     * Internal (no RPC exposure): callers have already loaded and authorized the parent.
     *
     * @param  int  $ticketId  Parent To-Do id
     * @return array{subtaskCount: int, planHours: float, loggedHours: float}
     */
    public function getSubtaskHourTotals(int $ticketId): array
    {
        $subtasks = $this->getAllSubtasks($ticketId) ?: [];

        $canViewProject = [];
        $includedIds = [];
        $planHours = 0.0;
        foreach ($subtasks as $subtask) {
            $projectId = (int) ($subtask['projectId'] ?? 0);
            $canViewProject[$projectId] ??= $this->can(TicketsPermissions::VIEW, $projectId);

            if (! $canViewProject[$projectId]) {
                continue;
            }

            $includedIds[] = (int) $subtask['id'];
            $planHours += (float) ($subtask['planHours'] ?? 0);
        }

        return [
            'subtaskCount' => count($includedIds),
            'planHours' => $planHours,
            'loggedHours' => $this->ticketRepository->sumLoggedHoursForTickets($includedIds),
        ];
    }

    /**
     * Planned hours as given by a caller, fractions kept: 0.25 is 15 minutes. The column is a
     * float; the old (int) cast stored 0.5 as 0. Empty means "not set".
     *
     * @param  mixed  $value  A number or numeric string, or null/'' for not set.
     * @return float|string The hours, or '' when not set.
     *
     * @throws ValidationException When the value isn't a number of hours from 0 to 100,000.
     */
    private function planHoursFromInput(mixed $value): float|string
    {
        if ($value === null || $value === '') {
            return '';
        }

        // The column is a single-precision FLOAT: "1e39" (or "1e309", which PHP reads as INF) would
        // fail in the database. No plan needs more than 100,000 hours, so anything above is refused.
        // is_finite() also rules out NAN, which a PHP caller can pass and which compares false both ways.
        $hours = is_numeric($value) ? (float) $value : NAN;
        if (! is_finite($hours) || $hours < 0 || $hours > self::MAX_PLAN_HOURS) {
            $message = 'planHours must be a number of hours from 0 to '.self::MAX_PLAN_HOURS.' (for example 0.5 for 30 minutes).';

            throw new ValidationException(['planHours' => [$message]], $message);
        }

        return $hours;
    }

    /**
     * Tags as stored: comma-separated, each trimmed, empty ones dropped.
     *
     * @param  mixed  $tags  A comma-separated string, or a list of tag strings.
     *
     * @throws ValidationException When $tags is neither, so a batch reports it instead of stopping.
     */
    private static function tagList(mixed $tags): string
    {
        return implode(',', self::tagNames($tags));
    }

    /**
     * Tag names from a comma-separated string or a list of strings: trimmed, empty ones dropped.
     * The one place tags given by a caller or read from a to-do are split (tagList() joins them).
     *
     * @param  mixed  $tags  The tags as given.
     * @param  string  $field  The argument name, for the error message.
     * @return array<int, string>
     *
     * @throws ValidationException When $tags is neither a string nor a list of strings.
     */
    private static function tagNames(mixed $tags, string $field = 'tags'): array
    {
        if ($tags === null || $tags === '') {
            return [];
        }

        if (is_string($tags)) {
            $tags = explode(',', $tags);
        } elseif (! is_array($tags) || array_filter($tags, fn ($tag): bool => ! is_string($tag)) !== []) {
            $message = "{$field} must be a comma-separated string or a list of strings.";

            throw new ValidationException([$field => [$message]], $message);
        }

        return array_values(array_filter(array_map(trim(...), $tags), fn (string $tag): bool => $tag !== ''));
    }

    /**
     * Adds a new ticket quickly based on the provided parameters.
     *
     * @param  array  $params  An associative array of ticket details which may include:
     *                         - headline (string)        : The title of the ticket (required).
     *                         - description (string)     : The description of the task.
     *                         - projectId (int)          : The ID of the project to which the ticket belongs.
     *                         - editorId (int)           : The ID of the user editing/creating the ticket.
     *                         - userId (int)             : The ID of the user assigned to the ticket.
     *                         - dateToFinish (string)    : The due date for completion of the ticket. In user date format or ISO8601
     *                         - status (int)             : The status of the ticket (default: 3).
     *                         - sprint (int)             : The sprint associated with the ticket.
     *                         - editFrom (string)        : Start time for the edit period. In user date format or ISO8601
     *                         - editTo (string)          : End time for the edit period. In user date format or ISO8601
     *                         - milestone (int)          : The ID of the associated milestone (milestoneId and
     *                         milestoneid are read too).
     *                         - tags (string|string[])   : Comma-separated tags, or a list of tags.
     *                         - priority (int)           : The priority of the ticket.
     *                         - storypoints (float)      : The effort of the ticket.
     *                         - planHours (float)        : Planned hours; fractions are kept (0.5 = 30 minutes).
     * @return array|bool|int Returns the ticket ID on success or false on failure.
     *                        If 'headline' is missing in $params or ticket creation fails, an error array will be returned with a status and message.
     *
     * @throws AuthorizationException When the caller may not create to-dos in the project.
     * @throws ValidationException When the project is a strategy or program (#4015), or the milestone isn't a milestone ID.
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::CREATE, entityScoped: true)]
    public function quickAddTicket($params): array|bool|int
    {

        $projectId = $params['projectId'] ?? session('currentProject');

        $this->authorize(TicketsPermissions::CREATE, $projectId !== null ? (int) $projectId : null);

        $this->assertProjectCanHoldTodos((int) $projectId);

        $this->assertParentTicketIsVisible($params['dependingTicketId'] ?? null, (int) $projectId);

        // Status ids, label names ("New") and status types ("inprogress") are all accepted;
        // anything unknown is rejected instead of being cast to 0 (= Done) (#3702).
        $status = $this->resolveStatusInput($params['status'] ?? null, (int) $projectId, fallBackOnUnknownId: true)
            ?? $this->defaultNewStatus((int) $projectId);

        $tags = self::tagList($params['tags'] ?? '');

        $values = [
            'headline' => $params['headline'],
            'type' => $params['type'] ?? 'task',
            // Plain text from JSON-RPC or MCP keeps its line breaks; editor HTML passes through.
            'description' => Str::textToHtml($params['description'] ?? ''),
            'projectId' => $projectId,
            'editorId' => $params['editorId'] ?? session('userdata.id'),
            'userId' => session('userdata.id') ?? $params['userId'] ?? null,
            'date' => dtHelper()->dbNow()->formatDateTimeForDb(),
            'dateToFinish' => isset($params['dateToFinish']) ? strip_tags($params['dateToFinish']) : '',
            'status' => $status,
            'storypoints' => isset($params['storypoints']) ? (float) $params['storypoints'] : '',
            'hourRemaining' => '',
            'planHours' => $this->planHoursFromInput($params['planHours'] ?? null),
            'sprint' => isset($params['sprint']) ? (int) $params['sprint'] : '',
            'acceptanceCriteria' => '',
            'priority' => isset($params['priority']) ? (int) $params['priority'] : '',
            'tags' => $tags,
            'editFrom' => $params['editFrom'] ?? '',
            'editTo' => $params['editTo'] ?? '',
            'milestoneid' => self::milestoneFromInput($params),
            'dependingTicketId' => isset($params['dependingTicketId']) ? (int) $params['dependingTicketId'] : '',
            'sortIndex' => $params['sortIndex'] ?? '',
            'collaborators' => $params['collaborators'] ?? [],
        ];

        if ($values['headline'] == '') {
            return ['status' => 'error', 'message' => 'Headline Missing'];
        }

        $values['collaborators'] = $this->assertAssigneesCanSeeProject((int) $projectId, $values['editorId'], $values['collaborators']) ?? [];

        $values = $this->prepareTicketDates($values);

        $origin = $this->resolveTicketOrigin($params['origin'] ?? null, 'quickadd');
        $result = $this->ticketRepository->addTicket($values, $this->isFinishedNow($values, $origin));

        $this->dispatchTicketCreated($result, $values, $origin, __FUNCTION__);

        if ($result > 0) {
            $values['id'] = $result;
            $actual_link = BASE_URL.'/dashboard/home#/tickets/showTicket/'.$result;
            $message = sprintf($this->language->__('email_notifications.new_todo_message'), session('userdata.name'), strip_tags($params['headline']));
            $subject = $this->language->__('email_notifications.new_todo_subject');

            $notification = new NotificationModel;
            $notification->url = [
                'url' => $actual_link,
                'text' => $this->language->__('email_notifications.new_todo_cta'),
            ];
            $notification->entity = $values;
            $notification->module = 'tickets';
            $notification->action = 'created';
            $notification->projectId = $values['projectId'] ?? session('currentProject') ?? -1;
            $notification->subject = $subject;
            $notification->authorId = session('userdata.id') ?? -1;
            $notification->message = $message;

            $this->projectService->notifyProjectUsers($notification);

            return $result;
        }

        return false;
    }

    /**
     * Whether a submitted value is a project ID: a whole number above 0, or that number as text.
     *
     * Not an @api method: MCP tools use it before they add a to-do.
     */
    public static function isProjectId(mixed $value): bool
    {
        // Only numbers and text: FILTER_VALIDATE_INT reads true as project 1.
        return (is_int($value) || is_string($value))
            && filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false;
    }

    /**
     * Adds several to-dos in one go, each as quickAddTicket() adds one.
     *
     * Each to-do is checked and saved on its own: one that can't be added is reported and the
     * others are still added. The project team gets one summary per project ("Ada added 20 open
     * to-dos to Website Redesign") instead of a notification per to-do.
     *
     * Each to-do has to name its project: unlike quickAddTicket(), a batch doesn't fall back on the
     * project the person has open.
     *
     * @param  array<int, mixed>  $tickets  The to-dos, each an array with the fields of quickAddTicket(),
     *                                      projectId required. An entry that isn't an array or has no
     *                                      valid projectId is reported as not added. At most
     *                                      MAX_BULK_TICKETS per call.
     * @return array<int, array<string, mixed>> One result per to-do, in order: headline and status
     *                                          "success" with the new id, or status "error" with a
     *                                          message. When the assignee or a collaborator isn't on
     *                                          the project team, "notOnTeam" says who and where.
     *
     * @throws ValidationException When there are more than MAX_BULK_TICKETS to-dos.
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::CREATE, entityScoped: true)]
    public function bulkAddTickets(array $tickets): array
    {
        if (count($tickets) > self::MAX_BULK_TICKETS) {
            $message = sprintf('At most %d to-dos can be added at once; this batch has %d. Send them in smaller batches.', self::MAX_BULK_TICKETS, count($tickets));

            throw new ValidationException(['tickets' => [$message]], $message);
        }

        return app()->make(BulkNotifications::class)->hold(function () use ($tickets): array {
            $results = [];
            foreach ($tickets as $ticket) {
                // Read without converting: a list as headline would otherwise fail before the try below.
                $headline = is_array($ticket) && is_scalar($ticket['headline'] ?? null) ? (string) $ticket['headline'] : '';
                if (is_array($ticket) && ! self::isProjectId($ticket['projectId'] ?? null)) {
                    $results[] = ['headline' => $headline, 'status' => 'error', 'message' => 'projectId must be the ID of the project to add the to-do to.'];

                    continue;
                }
                try {
                    $id = is_array($ticket) ? $this->quickAddTicket($ticket) : false;
                } catch (LeantimeExceptionInterface $e) {
                    $results[] = ['headline' => $headline, 'status' => 'error', 'message' => $e->getClientMessage()]
                        + ($e instanceof AssigneeCannotSeeProjectException ? ['notOnTeam' => $e->details()] : []);

                    continue;
                } catch (\Throwable $e) {
                    // Also a TypeError from a malformed entry: logged, and the other to-dos are still added.
                    // Only the class and code: a database error's message carries the to-do's text.
                    Log::error('A to-do of a batch could not be added ('.$e::class.($e->getCode() ? ' '.$e->getCode() : '').')');
                    $id = false;
                }

                // quickAddTicket() reports a validation failure (e.g. a missing headline) as an array.
                // Only a real id counts as added: a bare true would report to-do #1.
                $results[] = is_int($id) && $id > 0
                    ? ['headline' => $headline, 'status' => 'success', 'id' => $id]
                    : ['headline' => $headline, 'status' => 'error', 'message' => (is_array($id) ? trim((string) ($id['message'] ?? $id['msg'] ?? '')) : '') ?: 'Failed to create task'];
            }

            return $results;
        }, BulkNotifications::ADDED);
    }

    /**
     * Adds a milestone quickly with the given parameters.
     *
     * @param  array  $params  An associative array of milestone details, which includes:
     *                         - 'headline': string, The title or headline of the milestone.
     *                         - 'projectId': int|null, The ID of the project associated with the milestone (optional).
     *                         - 'editorId': int|null, The user ID of the editor creating the milestone (optional).
     *                         - 'userId': int|null, The user ID associated with the milestone (optional).
     *                         - 'dependentMilestone': int|null, The ID of a milestone it depends on (optional).
     *                         - 'tags': string|null, Tags related to the milestone (optional).
     *                         - 'editFrom': string|null, Start time of editing (optional).
     *                         - 'editTo': string|null, End time of editing (optional).
     * @return array|bool|int Returns the ticket creation result. If an error occurs, an array with 'status' and 'message' keys is returned.
     *
     * @throws AuthorizationException When the caller may not create to-dos in the project.
     * @throws ValidationException When the project is a strategy or program (#4015).
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::CREATE, entityScoped: true)]
    public function quickAddMilestone(array $params): array|bool|int
    {
        // One whole number for the check, the save and the notification.
        $projectId = $params['projectId'] ?? session('currentProject');
        $projectId = $projectId !== null ? (int) $projectId : null;

        $this->authorize(TicketsPermissions::CREATE, $projectId);

        $this->assertProjectCanHoldTodos((int) $projectId);

        $values = [
            'headline' => $params['headline'],
            'type' => 'milestone',
            'description' => '',
            'projectId' => $projectId,
            'editorId' => $params['editorId'] ?? session('userdata.id'),
            'userId' => session('userdata.id') ?? $params['userId'] ?? null,
            'date' => dtHelper()->userNow()->formatDateTimeForDb(),
            'dateToFinish' => '',
            'status' => 3,
            'storypoints' => '',
            'hourRemaining' => '',
            'planHours' => '',
            'sprint' => '',
            'priority' => 3,
            'dependingTicketId' => '',
            'milestoneid' => $params['dependentMilestone'] ?? '',
            'acceptanceCriteria' => '',
            'outcomeImpact' => $params['outcomeImpact'] ?? '',
            'tags' => $params['tags'] ?? '',
            'editFrom' => $params['editFrom'] ?? '',
            'editTo' => $params['editTo'] ?? '',
        ];

        $this->assertAssigneesCanSeeProject((int) $projectId, $values['editorId'], null);

        $values = $this->prepareTicketDates($values);

        if ($values['headline'] == '') {
            $error = ['status' => 'error', 'message' => 'Headline Missing'];

            return $error;
        }

        // $params is an array of field names. Exclude id
        $result = $this->ticketRepository->addTicket($values);

        MilestoneCreated::dispatch(
            milestoneId: is_int($result) && $result > 0 ? $result : null,
            origin: $this->resolveTicketOrigin($params['origin'] ?? null, 'quickadd'),
            projectId: is_numeric($projectId) ? (int) $projectId : null,
            legacyHook: __FUNCTION__
        );

        return $result;
    }

    /**
     * Adds a ticket to the system.
     *
     * @param  array  $values  An array of ticket data.
     *                         - id (optional): The ID of the ticket.
     *                         - headline (optional): The headline of the ticket.
     *                         - type (optional): The type of the ticket. Default is "task".
     *                         - description (optional): The description of the ticket.
     *                         - projectId (optional): The ID of the project the ticket belongs to. Default is the current project.
     *                         - editorId (optional): The ID of the editor of the ticket.
     *                         - userId: The ID of the user creating the ticket.
     *                         - date: The date when the ticket is created.
     *                         - dateToFinish (optional): The date to finish the ticket.
     *                         - timeToFinish (optional): The time to finish the ticket.
     *                         - status (optional): The status of the ticket. Default is 3.
     *                         - planHours (optional): The planned hours for the ticket.
     *                         - tags (optional): The tags associated with the ticket.
     *                         - sprint (optional): The sprint the ticket belongs to.
     *                         - storypoints (optional): The story points assigned to the ticket.
     *                         - hourRemaining (optional): The remaining hours for the ticket.
     *                         - priority (optional): The priority of the ticket.
     *                         - acceptanceCriteria (optional): The acceptance criteria of the ticket.
     *                         - editFrom (optional): The edit from date of the ticket.
     *                         - timeFrom (optional): The edit from time of the ticket.
     *                         - editTo (optional): The edit to date of the ticket.
     *                         - timeTo (optional): The edit to time of the ticket.
     *                         - dependingTicketId (optional): The ID of the depending ticket.
     *                         - milestoneid (optional): The ID of the milestone the ticket belongs to
     *                         (milestoneId and milestone are read too).
     * @return array|int|bool If the ticket is successfully added, returns the ID of the ticket.
     *                        If the user does not have access to the project, returns an error message and type array.
     *                        If the headline is missing, returns an error message and type array.
     *
     * @throws AuthorizationException When the caller may not create to-dos in the project.
     * @throws ValidationException When the project is a strategy or program (#4015), or the milestone isn't a milestone ID.
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::CREATE, entityScoped: true)]
    public function addTicket($values): array|int|bool
    {
        $origin = $this->resolveTicketOrigin($values['origin'] ?? null, 'modal');

        $values = [
            'id' => '',
            'headline' => $values['headline'] ?? '',
            'type' => $values['type'] ?? 'task',
            'description' => $values['description'] ?? '',
            'projectId' => $values['projectId'] ?? session('currentProject'),
            'editorId' => $values['editorId'] ?? '',
            'userId' => session('userdata.id'),
            'date' => $this->createdOn($values, $origin),
            'dateToFinish' => $values['dateToFinish'] ?? '',
            'timeToFinish' => $values['timeToFinish'] ?? '',
            'status' => $values['status'] ?? null,
            'planHours' => $values['planHours'] ?? '',
            'tags' => $values['tags'] ?? '',
            'sprint' => $values['sprint'] ?? '',
            'storypoints' => $values['storypoints'] ?? '',
            'hourRemaining' => $values['hourRemaining'] ?? '',
            'priority' => $values['priority'] ?? '',
            'acceptanceCriteria' => $values['acceptanceCriteria'] ?? '',
            'outcomeImpact' => $values['outcomeImpact'] ?? '',
            'editFrom' => $values['editFrom'] ?? '',
            'timeFrom' => $values['timeFrom'] ?? '',
            'editTo' => $values['editTo'] ?? '',
            'timeTo' => $values['timeTo'] ?? '',
            'dependingTicketId' => $values['dependingTicketId'] ?? '',
            'milestoneid' => self::milestoneFromInput($values),
            'collaborators' => $values['collaborators'] ?? [],
        ];

        // Editor+ role in the target project AND access to it (engine combines capability +
        // project membership). Replaces the previous access-only check, which let any
        // assigned role create via RPC.
        $this->authorize(TicketsPermissions::CREATE, (int) $values['projectId']);

        $this->assertProjectCanHoldTodos((int) $values['projectId']);

        $this->assertParentTicketIsVisible($values['dependingTicketId'], (int) $values['projectId']);

        $values['collaborators'] = $this->assertAssigneesCanSeeProject((int) $values['projectId'], $values['editorId'], $values['collaborators']) ?? [];

        // New work defaults to the project's NEW status; label names and status types are
        // resolved, unknown strings are rejected instead of becoming 0 (= Done) (#3702).
        $values['status'] = $this->resolveStatusInput($values['status'], (int) $values['projectId'], fallBackOnUnknownId: true)
            ?? $this->defaultNewStatus((int) $values['projectId']);

        if ($values['headline'] === '') {
            return ['msg' => 'notifications.ticket_save_error_no_headline', 'type' => 'error'];
        } else {
            $values = $this->prepareTicketDates($values);

            // Update Ticket
            $addTicketResponse = $this->ticketRepository->addTicket($values, $this->isFinishedNow($values, $origin));

            $this->dispatchTicketCreated($addTicketResponse, $values, $origin, __FUNCTION__);

            if ($addTicketResponse !== false) {
                $values['id'] = $addTicketResponse;
                $subject = sprintf($this->language->__('email_notifications.new_todo_subject'), $addTicketResponse, strip_tags($values['headline']));
                $actual_link = BASE_URL.'/dashboard/home#/tickets/showTicket/'.$addTicketResponse;
                $message = sprintf($this->language->__('email_notifications.new_todo_message'), session('userdata.name'), strip_tags($values['headline']));

                $notification = new NotificationModel;
                $notification->url = [
                    'url' => $actual_link,
                    'text' => $this->language->__('email_notifications.new_todo_cta'),
                ];
                $notification->entity = $values;
                $notification->module = 'tickets';
                $notification->action = 'created';
                $notification->projectId = $values['projectId'] ?? session('currentProject') ?? -1;
                $notification->subject = $subject;
                $notification->authorId = session('userdata.id') ?? -1;
                $notification->message = $message;

                $this->projectService->notifyProjectUsers($notification);

                return $addTicketResponse;
            }
        }

        return false;
    }

    // Update

    /**
     * Updates the details of an existing ticket based on the provided parameters.
     *
     * @param  array  $values  An associative array containing the ticket details to be updated, which includes:
     *                         - 'id': int, The ID of the ticket to be updated.
     *                         - 'headline': string|null, The title or headline of the ticket (optional).
     *                         - 'type': string|null, The type or category of the ticket (optional).
     *                         - 'description': string|null, The description of the ticket (optional).
     *                         - 'projectId': int|null, The ID of the project associated with the ticket (optional).
     *                         - 'editorId': int|null, The user ID of the editor updating the ticket (optional).
     *                         - 'dateToFinish': string|null, The intended completion date for the ticket (optional).
     *                         - 'timeToFinish': string|null, The intended completion time for the ticket (optional).
     *                         - 'status': int|null, The current status of the ticket (optional).
     *                         - 'planHours': string|null, The planned hours for the ticket (optional).
     *                         - 'tags': string|null, Tags associated with the ticket (optional).
     *                         - 'sprint': string|null, The sprint associated with the ticket (optional).
     *                         - 'storypoints': string|null, The story points for the ticket (optional).
     *                         - 'hourRemaining': string|null, The remaining hours for the ticket (optional).
     *                         - 'priority': int|null, The priority level of the ticket (optional).
     *                         - 'acceptanceCriteria': string|null, Acceptance criteria for completing the ticket (optional).
     *                         - 'editFrom': string|null, Start date of ticket editing (optional).
     *                         - 'timeFrom': string|null, Start time of ticket editing (optional).
     *                         - 'editTo': string|null, End date for ticket editing (optional).
     *                         - 'timeTo': string|null, End time for ticket editing (optional).
     *                         - 'dependingTicketId': int|null, A ticket ID this ticket depends on (optional).
     *                         - 'milestoneid': int|null, The ID of the milestone associated with this ticket (optional).
     *                         Also accepted as 'milestoneId' and 'milestone'; 0 or empty clears it.
     *                         Fields that are not sent keep their stored value (partial update, #3701);
     *                         send a field with an empty value to clear it.
     * @return array|bool Returns true if the ticket is successfully updated.
     *                    If an error occurs, an array with keys 'msg' and 'type' is returned. Returns false if the update operation fails.
     *
     * @throws ValidationException When the project is a strategy or program (#4015), or the milestone isn't a whole number.
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::EDIT, entityScoped: true)]
    public function updateTicket($values): array|bool
    {
        // Server-side authorization. Editing is gated to editor+ in the UI, but the
        // Kanban/Table modal path posted straight to updateTicket without enforcing it,
        // letting commenter/reader roles edit tickets via a direct request (#3376).
        //
        // Authorize against the ticket's CURRENT project, not the session project.
        // getTicket() returns false unless the user is assigned to the ticket's
        // project, and tickets.edit is then evaluated against THAT project's
        // role. Leantime roles are project-scoped, so an editor in project A who is
        // only a commenter in project B must not be able to edit B's ticket by
        // keeping the session on A and posting B's ticket id. (#3376 + review)
        $currentTicket = $this->getTicket($values['id']);

        if (! $currentTicket) {
            return ['msg' => 'notifications.ticket_save_error_no_access', 'type' => 'error'];
        }

        if (! $this->can(TicketsPermissions::EDIT, (int) $currentTicket->projectId)) {
            return ['msg' => 'notifications.ticket_save_error_no_access', 'type' => 'error'];
        }

        $values['headline'] ??= $currentTicket->headline;

        // The API also calls the milestone milestoneId and milestone. Read before the list of sent
        // fields below, so a milestone sent under any of its names counts as sent.
        if (array_intersect_key($values, ['milestoneid' => true, 'milestoneId' => true, 'milestone' => true]) !== []) {
            $values['milestoneid'] = self::milestoneFromInput($values);
        }

        // Only touch the outcome narrative when the caller sends it — most edit forms don't
        // carry the field, and defaulting it to '' would wipe a saved milestone outcome
        // (the repository skips the column when the key is absent).
        $hasOutcomeImpact = array_key_exists('outcomeImpact', $values);
        $outcomeImpact = $values['outcomeImpact'] ?? null;

        // Remember exactly which fields the caller sent: anything absent keeps its stored value
        // below (partial-update semantics, #3701). The creation timestamp ("date") is never taken
        // from an update payload, so it is always preserved.
        $submittedValues = $values;
        unset($submittedValues['date']);

        $values = [
            'id' => $values['id'],
            'headline' => $values['headline'] ?? '',
            'type' => $values['type'] ?? '',
            'description' => $values['description'] ?? '',
            'projectId' => $values['projectId'] ?? $currentTicket->projectId,
            'editorId' => $values['editorId'] ?? '',
            'date' => dtHelper()->userNow()->formatDateTimeForDb(),
            'dateToFinish' => $values['dateToFinish'] ?? '',
            'timeToFinish' => $values['timeToFinish'] ?? '',
            'status' => $values['status'] ?? '',
            'planHours' => $values['planHours'] ?? '',
            'tags' => $values['tags'] ?? '',
            'sprint' => $values['sprint'] ?? '',
            'storypoints' => $values['storypoints'] ?? '',
            'hourRemaining' => $values['hourRemaining'] ?? '',
            'priority' => $values['priority'] ?? '',
            'acceptanceCriteria' => $values['acceptanceCriteria'] ?? '',
            'editFrom' => $values['editFrom'] ?? '',
            'timeFrom' => $values['timeFrom'] ?? '',
            'editTo' => $values['editTo'] ?? '',
            'timeTo' => $values['timeTo'] ?? '',
            'dependingTicketId' => $values['dependingTicketId'] ?? '',
            'milestoneid' => $values['milestoneid'] ?? '',
            'collaborators' => $values['collaborators'] ?? [],
        ];

        if ($hasOutcomeImpact) {
            $values['outcomeImpact'] = $outcomeImpact;
        }

        if ($values['projectId'] === null || $values['projectId'] === '' || $values['projectId'] === false) {
            return ['msg' => 'project id is not set', 'type' => 'error'];
        }

        if (! $this->projectService->isUserAssignedToProject(session('userdata.id'), $values['projectId'])) {
            return ['msg' => 'notifications.ticket_save_error_no_access', 'type' => 'error'];
        }

        // Moving the ticket needs edit rights in the TARGET project, not just membership there
        // (mirrors patch()); otherwise a reader could push tickets into that project.
        if ((int) $values['projectId'] !== (int) $currentTicket->projectId
            && ! $this->can(TicketsPermissions::EDIT, (int) $values['projectId'])) {
            return ['msg' => 'notifications.ticket_save_error_no_access', 'type' => 'error'];
        }

        // An item already in a strategy or program (#4015) keeps saving; it just can't move into one.
        if ((int) $values['projectId'] !== (int) $currentTicket->projectId) {
            $this->assertProjectCanHoldTodos((int) $values['projectId']);
        }

        // A newly set parent must be a ticket the caller can see, like on create (#3702).
        if (array_key_exists('dependingTicketId', $submittedValues)
            && (int) $submittedValues['dependingTicketId'] !== (int) $currentTicket->dependingTicketId) {
            $this->assertParentTicketIsVisible($submittedValues['dependingTicketId'], (int) $values['projectId']);
        }

        $collaborators = $this->assertAssigneesCanSeeProject(
            (int) $values['projectId'],
            $submittedValues['editorId'] ?? null,
            array_key_exists('collaborators', $submittedValues) ? ($submittedValues['collaborators'] ?? []) : null,
            $currentTicket,
        );
        if ($collaborators !== null) {
            $values['collaborators'] = $collaborators;
        }

        // On a move, links that belong to the old project (parent, milestone, sprint) are cleared
        // unless the caller set them; explicitly set milestone/sprint must belong to the target.
        foreach ($this->clearForeignProjectLinksOnMove($currentTicket, (int) $values['projectId'], $submittedValues) as $field => $clearedValue) {
            $values[$field] = $clearedValue;
            $submittedValues[$field] = $clearedValue;
        }

        // An empty status means "unchanged"; names/types are resolved, unknown strings rejected (#3702).
        if (array_key_exists('status', $submittedValues)) {
            $values['status'] = $this->resolveStatusInput($submittedValues['status'], (int) $values['projectId']);
            if ($values['status'] === null) {
                unset($submittedValues['status']);
            }
        }

        // Moving without a status: status ids are project-specific, so map the current status to
        // the target project's status of the same type instead of carrying the source id over.
        if (! array_key_exists('status', $submittedValues) && (int) $values['projectId'] !== (int) $currentTicket->projectId) {
            $values['status'] = $this->mapStatusToProject($currentTicket, (int) $values['projectId']);
            $submittedValues['status'] = $values['status'];
        }

        $values = $this->prepareTicketDates($values);

        // A date that was sent but couldn't be read comes back empty: keep the stored one, so saving
        // something else on the to-do never erases it. An emptied field was sent empty.
        foreach (['dateToFinish', 'editFrom', 'editTo'] as $dateField) {
            if (! empty($submittedValues[$dateField]) && empty($values[$dateField])) {
                $values[$dateField] = $currentTicket->{$dateField};
            }
        }

        $values = $this->keepStoredSecondsForUnchangedTimes($values, $submittedValues, $currentTicket);

        $values = $this->keepStoredValuesForOmittedFields($values, $submittedValues, $currentTicket);

        // Update Ticket
        if ($this->ticketRepository->updateTicket($values, $values['id']) === true) {
            $subject = sprintf($this->language->__('email_notifications.todo_update_subject'), $values['id'], strip_tags($values['headline']));
            $actual_link = BASE_URL.'/dashboard/home#/tickets/showTicket/'.$values['id'];
            [$dueDateChanged, $newDueDate] = $this->dueDateChange($currentTicket, $values);
            $updateLine = fn (bool $forPush): string => $this->ticketUpdateMessage(
                (string) $values['headline'],
                (int) $values['projectId'],
                $currentTicket->status,
                array_key_exists('status', $submittedValues) ? $values['status'] : null,
                $dueDateChanged,
                $newDueDate,
                forPush: $forPush,
            );
            $message = $updateLine(false);

            $notification = new NotificationModel;
            $notification->url = [
                'url' => $actual_link,
                'text' => $this->language->__('email_notifications.todo_update_cta'),
            ];
            $notification->entity = $values;
            $notification->module = 'tickets';
            $notification->action = 'updated';
            $notification->projectId = $values['projectId'] ?? session('currentProject') ?? -1;
            $notification->subject = $subject;
            $notification->authorId = session('userdata.id') ?? -1;
            $notification->message = $message;
            $notification->pushBody = $updateLine(true);

            // Change events first, as patch() does: an assignment pushes "assigned to you", and
            // the project notification below then skips the assignee's phone (Push::markAssigned).
            $this->dispatchTicketChangeEvents((int) $values['id'], $currentTicket, $values);

            $this->projectService->notifyProjectUsers($notification);

            TicketUpdated::dispatch(ticketId: (int) $values['id'], legacyHook: __FUNCTION__);
            $this->dispatchSubtasksUpdatedForParents($currentTicket->dependingTicketId ?? 0, $values['dependingTicketId'] ?? 0);

            // Only a status change can stop the timer; an omitted status is the stored one (#3701).
            if (array_key_exists('status', $submittedValues)) {
                $this->dispatchTicketCompletedOnTransition(
                    (int) $values['id'],
                    $currentTicket->status,
                    (int) $currentTicket->projectId,
                    $values['status'],
                    (int) $values['projectId'],
                    $currentTicket
                );
                $this->stopTimerWhenTicketIsDone((int) $values['id'], $values['status'], (int) $values['projectId']);
            }

            return true;
        }

        return false;
    }

    /**
     * Batch variant of {@see dispatchTicketCompletedOnTransition()} for a kanban write.
     *
     * @param  array<int, int|string>  $newStatusByTicket  Ticket id => new status key (changed tickets only).
     * @param  array<int, string|null>  $previousStatusByTicket  Ticket id => status key before the write.
     * @param  array<int, int>  $projectIdByTicket  Ticket id => project id (a kanban move keeps the project).
     * @param  array<int, TicketModel>  $ticketsBefore  Ticket id => the ticket as read before the write.
     */
    private function dispatchTicketCompletedForStatusChanges(array $newStatusByTicket, array $previousStatusByTicket, array $projectIdByTicket, array $ticketsBefore = []): void
    {
        foreach ($newStatusByTicket as $ticketId => $newStatus) {
            $projectId = $projectIdByTicket[$ticketId] ?? 0;

            $this->dispatchTicketCompletedOnTransition(
                (int) $ticketId,
                $previousStatusByTicket[$ticketId] ?? null,
                $projectId,
                $newStatus,
                $projectId,
                $ticketsBefore[$ticketId] ?? null
            );
        }
    }

    /**
     * Fire {@see TicketCompleted} when a persisted status change moved a ticket INTO a status of
     * type DONE from a status that was not DONE. Status keys are project-specific, so each side is
     * looked up in its own project's labels (a move can change the project in the same write).
     *
     * Fires at most once per ticket per service instance, so a request that persists the same
     * transition twice does not report two completions.
     *
     * @param  int  $ticketId  The ticket whose status was written.
     * @param  int|string|null  $previousStatus  The status key before the write.
     * @param  int  $previousProjectId  The ticket's project before the write.
     * @param  int|string|null  $newStatus  The status key that was written.
     * @param  int  $newProjectId  The ticket's project after the write.
     * @param  TicketModel|null  $ticketBefore  The ticket as read before the write, for the event's context
     *                                          (type, assignee, dates); without it those keep their defaults.
     */
    private function dispatchTicketCompletedOnTransition(
        int $ticketId,
        int|string|null $previousStatus,
        int $previousProjectId,
        int|string|null $newStatus,
        int $newProjectId,
        ?TicketModel $ticketBefore = null
    ): void {
        if (isset($this->completedTicketIds[$ticketId])) {
            return;
        }

        if ($this->statusTypeOf($newStatus, $newProjectId) !== 'DONE') {
            return;
        }

        if ($this->statusTypeOf($previousStatus, $previousProjectId) === 'DONE') {
            return;
        }

        // Bringing a to-do back out of Archived isn't finishing it: it was finished (or not) before.
        if (is_numeric($previousStatus) && (int) $previousStatus === self::ARCHIVED_STATUS) {
            return;
        }

        $this->completedTicketIds[$ticketId] = true;

        $projectId = $newProjectId > 0 ? $newProjectId : null;

        if (! $ticketBefore instanceof TicketModel) {
            TicketCompleted::dispatch(ticketId: $ticketId, projectId: $projectId);

            return;
        }

        $type = strtolower((string) ($ticketBefore->type ?: 'task'));
        if ($type === 'task' && (int) $ticketBefore->dependingTicketId > 0) {
            $type = 'subtask';
        }

        $now = CarbonImmutable::now('UTC');
        $createdAt = $this->parseDbDateTimeOrNull($ticketBefore->date);
        $dueAt = $this->parseDbDateTimeOrNull($ticketBefore->dateToFinish);
        $plannedStart = $this->parseDbDateTimeOrNull($ticketBefore->editFrom);

        $wasScheduledToday = false;
        if ($plannedStart !== null) {
            $userTimezone = (string) (session('usersettings.timezone') ?: 'UTC');
            $wasScheduledToday = $plannedStart->setTimezone($userTimezone)->toDateString() === $now->setTimezone($userTimezone)->toDateString();
        }

        TicketCompleted::dispatch(
            ticketId: $ticketId,
            projectId: $projectId,
            type: $type,
            completedByAssignee: (int) $ticketBefore->editorId > 0 && (int) $ticketBefore->editorId === (int) session('userdata.id'),
            daysToComplete: $createdAt !== null ? (int) floor(abs($now->getTimestamp() - $createdAt->getTimestamp()) / 86400) : null,
            hadDueDate: $dueAt !== null,
            wasOverdue: $dueAt !== null && $dueAt->lessThan($now),
            wasScheduledToday: $wasScheduledToday,
        );
    }

    /**
     * A stored UTC datetime ('Y-m-d H:i:s') as a CarbonImmutable, or null for empty, zero
     * ('0000-00-00 ...'), the legacy no-date value ('1969-12-31 00:00:00') or unparseable values.
     * The no-date values match {@see \Leantime\Core\Support\DateTimeHelper::isValidDateString()},
     * which is what the to-do form uses to show an empty date.
     *
     * @param  mixed  $value  The stored value.
     */
    private function parseDbDateTimeOrNull(mixed $value): ?CarbonImmutable
    {
        if ($value instanceof CarbonInterface) {
            return CarbonImmutable::instance($value)->setTimezone('UTC');
        }

        if (! is_string($value) || trim($value) === '' || str_starts_with($value, '0000-00-00') || trim($value) === '1969-12-31 00:00:00') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value, 'UTC');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Rename patch fields to the column names the repository writes ("projectid" → "projectId").
     * Fields that aren't columns (collaborators) keep their name.
     *
     * @param  array<string, mixed>  $params  Field => value pairs as submitted.
     * @return array<string, mixed>
     */
    private function canonicalPatchFields(array $params): array
    {
        $canonicalParams = [];

        foreach ($params as $field => $value) {
            $canonicalField = TicketRepository::canonicalPatchField((string) $field) ?? $field;
            $canonicalParams[$canonicalField] = $value;
        }

        return $canonicalParams;
    }

    /**
     * Tell the subtask lists of the given parent tickets that one of their children changed
     * ({@see SubtasksUpdated}). Pass the parent before and after a write: a reparented ticket
     * tells both parents, an unchanged one tells its parent once, and empty ids are skipped.
     *
     * @param  mixed  ...$parentIds  Parent ticket ids (dependingTicketId values, possibly null or '').
     */
    private function dispatchSubtasksUpdatedForParents(mixed ...$parentIds): void
    {
        $parentTicketIds = array_unique(array_map(intval(...), $parentIds));

        foreach ($parentTicketIds as $parentTicketId) {
            if ($parentTicketId <= 0) {
                continue;
            }

            SubtasksUpdated::dispatch(parentTicketId: $parentTicketId);
        }
    }

    /**
     * Report scheduling and assignment changes of a persisted ticket write by diffing the stored
     * ticket read before the write against the values written ({@see TicketScheduled},
     * {@see TicketAssigned}). Only fields present in $written are compared, so partial patches
     * report only what they touched.
     *
     * @param  int  $ticketId  The written ticket.
     * @param  TicketModel  $ticketBefore  The ticket as read before the write.
     * @param  array<string, mixed>  $written  The field => value pairs that were written (DB format).
     */
    private function dispatchTicketChangeEvents(int $ticketId, TicketModel $ticketBefore, array $written): void
    {
        $projectId = (int) ($written['projectId'] ?? $ticketBefore->projectId);
        $projectId = $projectId > 0 ? $projectId : null;

        if (array_key_exists('editFrom', $written) || array_key_exists('editTo', $written)) {
            $previousFrom = $this->normalizedDbDateTime($ticketBefore->editFrom);
            $previousTo = $this->normalizedDbDateTime($ticketBefore->editTo);
            $newFrom = array_key_exists('editFrom', $written) ? $this->normalizedDbDateTime($written['editFrom']) : $previousFrom;
            $newTo = array_key_exists('editTo', $written) ? $this->normalizedDbDateTime($written['editTo']) : $previousTo;

            $this->dispatchTicketScheduledOnChange($ticketId, $projectId, $previousFrom, $previousTo, $newFrom, $newTo);
        }

        if (array_key_exists('editorId', $written)) {
            $this->dispatchTicketAssignedOnChange($ticketId, $projectId, $ticketBefore->editorId, $written['editorId']);
        }
    }

    /**
     * Fire {@see TicketScheduled} when the work window changed to a value with a start or end.
     * Clearing the window does not fire.
     *
     * @param  int  $ticketId  The ticket.
     * @param  int|null  $projectId  Its project.
     * @param  string|null  $previousFrom  Start before the write (normalised).
     * @param  string|null  $previousTo  End before the write (normalised).
     * @param  string|null  $newFrom  Start after the write (normalised).
     * @param  string|null  $newTo  End after the write (normalised).
     */
    private function dispatchTicketScheduledOnChange(int $ticketId, ?int $projectId, ?string $previousFrom, ?string $previousTo, ?string $newFrom, ?string $newTo): void
    {
        if ($newFrom === null && $newTo === null) {
            return;
        }

        if ($newFrom === $previousFrom && $newTo === $previousTo) {
            return;
        }

        $scheduleKey = ($newFrom ?? '').'|'.($newTo ?? '');
        if (($this->reportedSchedules[$ticketId] ?? null) === $scheduleKey) {
            return;
        }
        $this->reportedSchedules[$ticketId] = $scheduleKey;

        TicketScheduled::dispatch(
            ticketId: $ticketId,
            projectId: $projectId,
            editFrom: $newFrom,
            editTo: $newTo,
            rescheduled: $previousFrom !== null || $previousTo !== null,
        );
    }

    /**
     * Fire {@see TicketAssigned} when the assignee changed to a different, non-empty user.
     *
     * @param  int  $ticketId  The ticket.
     * @param  int|null  $projectId  Its project.
     * @param  mixed  $previousAssignee  The editorId before the write (null/'' on creation).
     * @param  mixed  $newAssignee  The editorId that was written.
     */
    private function dispatchTicketAssignedOnChange(int $ticketId, ?int $projectId, mixed $previousAssignee, mixed $newAssignee): void
    {
        $assigneeId = is_numeric($newAssignee) ? (int) $newAssignee : 0;
        $previousAssigneeId = is_numeric($previousAssignee) && (int) $previousAssignee > 0 ? (int) $previousAssignee : null;

        if ($assigneeId <= 0 || $assigneeId === $previousAssigneeId) {
            return;
        }

        if (($this->reportedAssignees[$ticketId] ?? null) === $assigneeId) {
            return;
        }
        $this->reportedAssignees[$ticketId] = $assigneeId;

        TicketAssigned::dispatch(
            ticketId: $ticketId,
            projectId: $projectId,
            assigneeId: $assigneeId,
            previousAssigneeId: $previousAssigneeId,
            assignedToSelf: $assigneeId === (int) session('userdata.id'),
        );
    }

    /**
     * A stored datetime normalised for comparison ('Y-m-d H:i:s'), or null when empty/zero.
     *
     * @param  mixed  $value  The stored or written value.
     */
    private function normalizedDbDateTime(mixed $value): ?string
    {
        return $this->parseDbDateTimeOrNull($value)?->format('Y-m-d H:i:s');
    }

    /**
     * Whether a write changed the due date, and the new one (normalised DB format, null when it
     * was removed). Only a dateToFinish present in $written counts.
     *
     * @param  TicketModel  $ticketBefore  The ticket as read before the write.
     * @param  array<string, mixed>  $written  The field => value pairs that were written (DB format).
     * @return array{0: bool, 1: string|null} [changed, new due date]
     */
    private function dueDateChange(TicketModel $ticketBefore, array $written): array
    {
        if (! array_key_exists('dateToFinish', $written)) {
            return [false, null];
        }

        $previous = $this->normalizedDbDateTime($ticketBefore->dateToFinish);
        $new = $this->normalizedDbDateTime($written['dateToFinish']);

        return [$previous !== $new, $new];
    }

    /**
     * The notification line for a ticket write. Says what changed when it is something people
     * act on: "Sam moved 'X' to Approved" for a status change, "Sam changed the due date of 'X'
     * to <date>" for a due date. Anything else, or a status whose label can't be found, keeps
     * the generic "Sam updated the To-Do: 'X'". A status change wins when both changed.
     *
     * The due date is stored in UTC and shown in the author's timezone and date format: the line
     * is built once for every recipient, so it can't follow each recipient's settings.
     *
     * @param  string  $headline  The ticket headline.
     * @param  int  $projectId  The ticket's project after the write (status ids are per project).
     * @param  mixed  $previousStatus  The status before the write.
     * @param  mixed  $newStatus  The status after the write, or null when the write didn't set one.
     * @param  bool  $dueDateChanged  Whether the due date changed.
     * @param  string|null  $newDueDate  The new due date (DB format, UTC), null when removed.
     */
    private function ticketUpdateMessage(string $headline, int $projectId, mixed $previousStatus = null, mixed $newStatus = null, bool $dueDateChanged = false, ?string $newDueDate = null, bool $forPush = false): string
    {
        // The push line names the task in its title, so its wording says "this" instead.
        $key = static fn (string $email, string $push): string => $forPush ? 'notification.'.$push : 'email_notifications.'.$email;
        $actor = (string) session('userdata.name');
        $headline = strip_tags($headline);

        if ($newStatus !== null && $newStatus !== '' && (string) $newStatus !== (string) $previousStatus) {
            $label = $this->statusLabelName($projectId, $newStatus);
            if ($label !== null) {
                return sprintf($this->language->__($key('todo_status_message', 'push_task_status')), $actor, $headline, $label);
            }
        }

        if ($dueDateChanged) {
            if ($newDueDate === null) {
                return sprintf($this->language->__($key('todo_due_date_removed_message', 'push_task_due_date_removed')), $actor, $headline);
            }

            try {
                // Stored in UTC; the macros show it in the author's timezone.
                $day = dtHelper()->parseDbDateTime($newDueDate);
                // The push and the digest say the day the way people do ("Fri, Nov 28"); the
                // email keeps the date format the author chose.
                $dueDate = $forPush ? $day->formatFriendlyDateForUser() : $day->formatDateForUser();
            } catch (\Throwable) {
                $dueDate = '';
            }

            if ($dueDate !== '') {
                return sprintf($this->language->__($key('todo_due_date_message', 'push_task_due_date')), $actor, $headline, $dueDate);
            }
        }

        return sprintf($this->language->__($key('todo_update_message', 'push_task_updated')), $actor, $headline);
    }

    /**
     * The display name of a project's status, or null when the project has no such status.
     * A name that is a language key (the protected Archived status is re-added to saved custom
     * labels as 'status.archived') is translated; a custom name stays as it is.
     *
     * @param  int  $projectId  The project the status belongs to.
     * @param  mixed  $status  The status id.
     */
    private function statusLabelName(int $projectId, mixed $status): ?string
    {
        if (! is_numeric($status)) {
            return null;
        }

        try {
            $labels = $this->ticketRepository->getStateLabels($projectId);
        } catch (\Throwable) {
            return null;
        }

        $name = $labels[(int) $status]['name'] ?? null;
        if (! is_string($name) || trim($name) === '') {
            return null;
        }

        $name = trim(strip_tags($this->language->__($name, $name)));

        return $name !== '' ? $name : null;
    }

    /**
     * Report a ticket creation: {@see TicketCreated} (with its context) and, when the ticket was
     * created with an assignee, {@see TicketAssigned}.
     *
     * @param  mixed  $result  The repository result (the new id, or false).
     * @param  array<string, mixed>  $values  The values the ticket was created with.
     * @param  string  $origin  Where the ticket was created ({@see resolveTicketOrigin()}).
     * @param  string  $legacyHook  The emitting method (for the legacy string name).
     */
    private function dispatchTicketCreated(mixed $result, array $values, string $origin, string $legacyHook): void
    {
        $ticketId = is_int($result) && $result > 0 ? $result : null;
        if ($ticketId === null) {
            return; // the write failed: nothing was created
        }

        $assigneeId = is_numeric($values['editorId'] ?? null) ? (int) $values['editorId'] : 0;
        $projectId = (int) ($values['projectId'] ?? 0);

        TicketCreated::dispatch(
            ticketId: $ticketId,
            origin: $origin,
            type: (string) (($values['type'] ?? '') ?: 'task'),
            hasDueDate: $this->parseDbDateTimeOrNull($values['dateToFinish'] ?? null) !== null,
            assignedToOther: $assigneeId > 0 && $assigneeId !== (int) session('userdata.id'),
            projectId: $projectId > 0 ? $projectId : null,
            legacyHook: $legacyHook
        );

        $this->dispatchTicketAssignedOnChange($ticketId, $projectId > 0 ? $projectId : null, null, $assigneeId);
    }

    /**
     * Whether a new to-do counts as finished at the moment it is added: it has a Done status and
     * isn't imported (an imported one was finished earlier). Archived isn't finished. Milestones
     * don't count: without history, reports date a finished one by its due date.
     *
     * @param  array<string, mixed>  $values  The values the to-do is created with.
     * @param  string  $origin  Where it comes from ({@see resolveTicketOrigin()}).
     */
    private function isFinishedNow(array $values, string $origin): bool
    {
        return $origin !== 'import'
            && strtolower((string) ($values['type'] ?? '')) !== 'milestone'
            && (int) $values['status'] !== self::ARCHIVED_STATUS
            && $this->statusTypeOf($values['status'], (int) $values['projectId']) === 'DONE';
    }

    /**
     * When a new to-do was created: now, or for an import the creation date the file gives
     * (a "Created On" column, Jira's "Created") when it isn't in the future. Imported to-dos
     * then keep their history: lists keep their order and the project's pace counts from its
     * real start, instead of every to-do looking made (and finished) on the import day.
     *
     * Any caller can declare the 'import' origin (JSON-RPC too), so the date is only taken when
     * it is a real one in database format: no Feb 31 or 25:00, and not before 1970.
     *
     * @param  array<string, mixed>  $values  The to-do's values; an import's 'date' is in database format (UTC).
     * @param  string  $origin  Where the to-do comes from ('import' for the CSV & Excel import).
     */
    private function createdOn(array $values, string $origin): string
    {
        $now = gmdate('Y-m-d H:i:s');
        $given = is_string($values['date'] ?? null) ? trim($values['date']) : '';
        if ($origin !== 'import' || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $given) !== 1 || $given < '1970-01-01 00:00:00') {
            return $now;
        }

        // A date PHP would roll over (Feb 31 is Mar 3) doesn't come back the same.
        try {
            $parsed = CarbonImmutable::createFromFormat('!Y-m-d H:i:s', $given, 'UTC');
        } catch (\Throwable) {
            return $now;
        }
        if (! $parsed || $parsed->format('Y-m-d H:i:s') !== $given) {
            return $now;
        }

        // Same format, so the earlier one sorts first.
        return strcmp($given, $now) < 0 ? $given : $now;
    }

    /**
     * The origin a caller declared for a ticket creation (a short lowercase key such as 'mcp',
     * 'import' or 'todo_widget'), or the service method's default.
     *
     * @param  mixed  $declaredOrigin  The caller-supplied `origin` value, if any.
     * @param  string  $default  The origin of the service entry point.
     */
    private function resolveTicketOrigin(mixed $declaredOrigin, string $default): string
    {
        if (is_string($declaredOrigin) && preg_match('/^[a-z_]{1,32}$/', $declaredOrigin) === 1) {
            return $declaredOrigin;
        }

        return $default;
    }

    /**
     * The statusType (NEW, INPROGRESS, DONE, ...) of a status key in a project, or '' when the key
     * is empty, non-numeric or not defined in the project.
     *
     * @param  int|string|null  $status  The status key.
     * @param  int  $projectId  The project whose status labels apply.
     */
    private function statusTypeOf(int|string|null $status, int $projectId): string
    {
        if ($status === null || $status === '' || ! is_numeric($status)) {
            return '';
        }

        $statusLabels = $this->ticketRepository->getStateLabels($projectId);

        return (string) ($statusLabels[(int) $status]['statusType'] ?? '');
    }

    /**
     * Batch variant of {@see stopTimerWhenTicketIsDone()}: stops the current user's timer when its
     * ticket is among the tickets that just received a new status.
     *
     * @param  array<int, int|string>  $newStatusByTicket  Ticket id => new status key.
     */
    private function stopTimerForTicketsMarkedDone(array $newStatusByTicket): void
    {
        $currentUserId = (int) session('userdata.id');
        if ($currentUserId === 0 || $newStatusByTicket === []) {
            return;
        }

        $onTheClock = $this->timesheetService->isClocked($currentUserId);
        $clockedTicketId = $onTheClock === false ? 0 : (int) ($onTheClock['id'] ?? 0);
        if (! isset($newStatusByTicket[$clockedTicketId])) {
            return;
        }

        $clockedTicket = $this->getTicket($clockedTicketId);
        if (! $clockedTicket) {
            return;
        }

        $this->stopTimerWhenTicketIsDone($clockedTicketId, $newStatusByTicket[$clockedTicketId], (int) $clockedTicket->projectId);
    }

    /**
     * Stop the current user's running timer on a ticket that was just moved to a DONE-type status
     * and book the elapsed time (#415). Work on a finished To-Do is over, and a timer left running
     * blocks starting one on the next task.
     *
     * Only the session user's own timer is touched, and only when it runs on this ticket. A
     * failure to book never fails the status change itself.
     *
     * @param  int  $ticketId  The ticket whose status changed.
     * @param  int|string|null  $newStatus  The status key the ticket now has.
     * @param  int  $projectId  The ticket's project (status keys are project-specific).
     */
    private function stopTimerWhenTicketIsDone(int $ticketId, int|string|null $newStatus, int $projectId): void
    {
        if ($newStatus === null || $newStatus === '' || ! is_numeric($newStatus)) {
            return;
        }

        $currentUserId = (int) session('userdata.id');
        if ($currentUserId === 0) {
            return;
        }

        $statusLabels = $this->ticketRepository->getStateLabels($projectId);
        $newStatusType = $statusLabels[(int) $newStatus]['statusType'] ?? '';
        if ($newStatusType !== 'DONE') {
            return;
        }

        $onTheClock = $this->timesheetService->isClocked($currentUserId);
        if ($onTheClock === false || (int) ($onTheClock['id'] ?? 0) !== $ticketId) {
            return;
        }

        try {
            $this->timesheetService->punchOut($ticketId, automatic: true);
        } catch (\Throwable $e) {
            Log::error($e);
        }
    }

    /**
     * Resolve a caller-supplied ticket status to a status id of the given project (#3702).
     *
     * Accepts a status id defined in the project (int or integer string), a status label name as shown in the project
     * ("New", "In Progress", a custom label, or the raw language key "status.new"), or a status
     * type ("new", "inprogress", "done"). Previously any non-numeric string was cast to 0, which is
     * the Done status, so "New" silently completed new work.
     *
     * On create paths ($fallBackOnUnknownId) an unknown NUMERIC id resolves to null so the caller
     * uses the project's NEW status, with a warning logged: CSV/connector imports send default ids
     * (e.g. 3) into projects with custom status sets and must keep working. Updates stay strict —
     * an explicit change to a status that does not exist fails.
     *
     * @param  mixed  $status  The submitted status.
     * @param  int  $projectId  The project whose status labels apply.
     * @param  bool  $fallBackOnUnknownId  Create path: unknown numeric ids resolve to null instead of failing.
     * @return int|null The status id, or null when no status was submitted (null or '') or an unknown id falls back.
     *
     * @throws ValidationException When the status does not name a status of the project.
     */
    private function resolveStatusInput(mixed $status, int $projectId, bool $fallBackOnUnknownId = false): ?int
    {
        if ($status === null || $status === '') {
            return null;
        }

        $labels = $this->ticketRepository->getStateLabels($projectId);

        // Numeric input must be a whole number AND a status that exists in this project; an id
        // from another project's custom set (or 3.5, true, ...) is rejected, not stored (#3702).
        $statusId = match (true) {
            is_int($status) => $status,
            is_float($status) && floor($status) === $status => (int) $status,
            is_string($status) && preg_match('/^\s*-?\d+\s*$/', $status) === 1 => (int) trim($status),
            default => null,
        };

        if ($statusId !== null) {
            if (array_key_exists($statusId, $labels)) {
                return $statusId;
            }

            if ($fallBackOnUnknownId) {
                Log::warning("Ticket status {$statusId} does not exist in project {$projectId}; using the project's NEW status instead.");

                return null;
            }

            $this->throwUnknownStatus((string) $statusId, $labels);
        }

        if (! is_string($status) || is_numeric(trim($status))) {
            $message = 'The status must be a whole-number status id, a status name or a status type.';

            throw new ValidationException(['status' => [$message]], $message);
        }

        $status = trim($status);
        $normalize = fn (string $value): string => (string) preg_replace('/[\s_\-]+/', '', strtolower(trim($value)));
        $wanted = $normalize($status);

        foreach ($labels as $labelStatusId => $label) {
            $name = (string) ($label['name'] ?? '');
            $candidates = [$name, $this->language->__($name), (string) preg_replace('/^status\./', '', $name)];

            foreach ($candidates as $candidate) {
                if ($candidate !== '' && $normalize($candidate) === $wanted) {
                    return (int) $labelStatusId;
                }
            }
        }

        $statusTypes = ['new' => 'NEW', 'inprogress' => 'INPROGRESS', 'done' => 'DONE'];
        if (isset($statusTypes[$wanted])) {
            $typeStatusId = $this->resolveProjectStatusKeyForType($projectId, $statusTypes[$wanted]);
            if ($typeStatusId !== null) {
                return $typeStatusId;
            }
        }

        $this->throwUnknownStatus($status, $labels);
    }

    /**
     * The status id a submitted status means in a project, read as addTicket() and updateTicket()
     * read it, or null when it names none. Not exposed over JSON-RPC.
     *
     * @param  string  $status  A status id, name or type.
     * @param  int  $projectId  The project whose statuses apply.
     */
    public function findStatusId(string $status, int $projectId): ?int
    {
        try {
            return $this->resolveStatusInput($status, $projectId);
        } catch (ValidationException) {
            return null;
        }
    }

    /**
     * Reject a status that is not defined for the project, listing the valid ones.
     *
     * @param  string  $status  The submitted status (for the message).
     * @param  array<int, array<string, mixed>>  $labels  The project's status labels.
     *
     * @throws ValidationException Always.
     */
    private function throwUnknownStatus(string $status, array $labels): never
    {
        $knownStatuses = [];
        foreach ($labels as $statusId => $label) {
            $knownStatuses[] = $statusId.' ('.$this->language->__((string) ($label['name'] ?? '')).')';
        }

        $message = "Unknown status '{$status}'. Use a status id of this project (".implode(', ', $knownStatuses).') or a status type: new, inprogress, done.';

        throw new ValidationException(['status' => [$message]], $message);
    }

    /**
     * The target project's status for a ticket that moves there without an explicit status.
     *
     * Status ids are project-specific (4 may be "In Progress" in one project and "Done" in
     * another), so the ticket's current status TYPE is mapped to the target project's status of
     * that type; when the type is unknown or missing there, the target's NEW status is used.
     *
     * @param  TicketModel  $ticket  The ticket as currently stored.
     * @param  int  $targetProjectId  The project the ticket moves to.
     * @return int A status id that exists in the target project.
     */
    private function mapStatusToProject(TicketModel $ticket, int $targetProjectId): int
    {
        $sourceLabels = $this->ticketRepository->getStateLabels((int) $ticket->projectId);
        $statusType = (string) ($sourceLabels[(int) $ticket->status]['statusType'] ?? '');

        if (in_array($statusType, ['NEW', 'INPROGRESS', 'DONE'], true)) {
            $mappedStatus = $this->resolveProjectStatusKeyForType($targetProjectId, $statusType);
            if ($mappedStatus !== null) {
                return $mappedStatus;
            }
        }

        return $this->defaultNewStatus($targetProjectId);
    }

    /**
     * The status new work starts in: the project's first NEW-type status, falling back to 3.
     *
     * Custom projects can repurpose status 3, so the default comes from the project's status
     * configuration rather than being hardcoded.
     *
     * @param  int  $projectId  The project the ticket is created in.
     * @return int The default status id.
     */
    private function defaultNewStatus(int $projectId): int
    {
        if ($projectId <= 0) {
            return 3;
        }

        foreach ($this->ticketRepository->getStateLabels($projectId) as $statusId => $config) {
            if (($config['statusType'] ?? '') === 'NEW') {
                return (int) $statusId;
            }
        }

        return 3;
    }

    /**
     * Project-scoped links to clear when a ticket moves to another project.
     *
     * Parent (dependingTicketId), milestone and sprint ids point at entities of a single project.
     * When the ticket moves and the caller did not set one of them in the same call, a link that
     * is not valid in the target project is cleared (logged) so it neither exposes the old
     * project's entities nor dangles. A milestone or sprint the caller sets explicitly during the
     * move must belong to the target project (sprints include ones the project inherits).
     *
     * @param  TicketModel  $ticket  The ticket as currently stored.
     * @param  int  $targetProjectId  The project the ticket ends up in.
     * @param  array<string, mixed>  $submittedValues  The fields the caller sent.
     * @return array<string, string> Field => '' for each link to clear.
     *
     * @throws ValidationException When an explicitly set milestone or sprint is not in the target project.
     */
    private function clearForeignProjectLinksOnMove(TicketModel $ticket, int $targetProjectId, array $submittedValues): array
    {
        if ((int) $ticket->projectId === $targetProjectId) {
            return [];
        }

        $isLinkValidInTarget = [
            'dependingTicketId' => function (int $parentId) use ($targetProjectId): bool {
                $parentTicket = $this->ticketRepository->getTicket($parentId);

                return $parentTicket && (int) $parentTicket->projectId === $targetProjectId;
            },
            'milestoneid' => function (int $milestoneId) use ($targetProjectId): bool {
                $milestone = $this->ticketRepository->getTicket($milestoneId);

                return $milestone && $milestone->type === 'milestone' && (int) $milestone->projectId === $targetProjectId;
            },
            'sprint' => function (int $sprintId) use ($targetProjectId): bool {
                foreach ($this->sprintService->getAllSprints($targetProjectId) as $sprint) {
                    if ((int) $sprint->id === $sprintId) {
                        return true;
                    }
                }

                return false;
            },
        ];

        $cleared = [];
        foreach ($isLinkValidInTarget as $field => $isValid) {
            $isSubmitted = array_key_exists($field, $submittedValues)
                && (int) $submittedValues[$field] !== (int) $ticket->{$field};

            if ($isSubmitted) {
                // The parent has its own check (assertParentTicketIsVisible); a milestone or sprint
                // set during the move must exist in the target project.
                $submittedId = (int) $submittedValues[$field];
                if ($field !== 'dependingTicketId' && $submittedId > 0 && ! $isValid($submittedId)) {
                    $message = "The {$field} {$submittedId} does not belong to project {$targetProjectId}.";

                    throw new ValidationException([$field => [$message]], $message);
                }

                continue;
            }

            $currentId = (int) $ticket->{$field};
            if ($currentId <= 0 || $isValid($currentId)) {
                continue;
            }

            Log::info("Ticket {$ticket->id} moved to project {$targetProjectId}; cleared {$field} {$currentId}, which is not in that project.");
            $cleared[$field] = '';
        }

        return $cleared;
    }

    /**
     * A ticket may only be linked under a visible parent in its own project (#3702).
     *
     * Subtasks are listed by parent id and listings expose the parent's headline to everyone who
     * can see the child, so the parent must exist, be accessible to the caller, and live in the
     * same project as the child; otherwise a parent from another project would leak to that
     * project's members.
     *
     * @param  mixed  $parentTicketId  The submitted dependingTicketId (empty = no parent).
     * @param  int  $childProjectId  The project the child ticket is (or will be) in.
     *
     * @throws ValidationException When the parent is missing, not visible, or in another project.
     */
    private function assertParentTicketIsVisible(mixed $parentTicketId, int $childProjectId): void
    {
        if ($parentTicketId === null || $parentTicketId === '' || (int) $parentTicketId <= 0) {
            return;
        }

        $parentTicket = $this->getTicket((int) $parentTicketId);
        if (! $parentTicket) {
            $message = "Parent ticket {$parentTicketId} does not exist or is not accessible.";

            throw new ValidationException(['dependingTicketId' => [$message]], $message);
        }

        if ((int) $parentTicket->projectId !== $childProjectId) {
            $message = "Parent ticket {$parentTicketId} belongs to another project; a parent must be in the same project as its subtask.";

            throw new ValidationException(['dependingTicketId' => [$message]], $message);
        }
    }

    /**
     * Refuses a to-do, subtask or milestone in a strategy or program (#4015).
     *
     * Strategies and programs group projects and can show their projects' to-dos, but never own
     * any. Callers check this on create and when an item moves to another project, so items that
     * are already in one keep working until someone moves them.
     *
     * @param  int  $projectId  The project the item would be in.
     *
     * @throws ValidationException When the project is a strategy or program.
     */
    private function assertProjectCanHoldTodos(int $projectId): void
    {
        if ($this->projectService->canHoldTodos($projectId)) {
            return;
        }

        $message = $this->language->__('notifications.todos_only_in_projects');

        throw new ValidationException(['projectId' => [$message]], $message);
    }

    /**
     * Refuses an assignee or collaborator who can't see the task's project.
     *
     * Someone outside the project team can't open a task assigned to them, and is never told
     * about it. Only people this write ADDS are checked: an unchanged assignee and collaborators
     * already on the task stay, so older tasks that predate this check still save. Unassigning
     * (0, '0', '' or null) is always allowed. Anything that isn't a whole, non-negative user id
     * (true, 2.5, -3, 'abc') is refused rather than cast, because the repository writes the value
     * as sent.
     *
     * @param  int  $projectId  The project the task is in after the write.
     * @param  mixed  $assignee  The editorId being written; null when the write doesn't set it.
     * @param  mixed  $collaborators  The collaborator ids being written; null when the write doesn't set them.
     * @param  TicketModel|null  $currentTicket  The task before the write; null on create.
     * @return array<int, int>|null The collaborator ids to write (a comma list becomes an array), or
     *                              null when the write doesn't set collaborators.
     *
     * @throws AssigneeCannotSeeProjectException When a new assignee or collaborator can't see the project.
     * @throws ValidationException When a user id is malformed or doesn't exist.
     */
    private function assertAssigneesCanSeeProject(int $projectId, mixed $assignee, mixed $collaborators, ?TicketModel $currentTicket = null): ?array
    {
        $assigneeId = $this->userIdOrFail('editorId', $assignee);
        $assigneeWasChecked = false;
        if ($assigneeId > 0 && $assigneeId !== (int) ($currentTicket->editorId ?? 0)) {
            $this->assertUserCanSeeProject('editorId', $assigneeId, $projectId);
            $assigneeWasChecked = true;
        }

        if ($collaborators === null) {
            return null;
        }

        $collaboratorIds = match (true) {
            is_array($collaborators) => $collaborators,
            is_string($collaborators) => array_map(trim(...), explode(',', $collaborators)),
            default => [$collaborators],
        };
        $currentCollaborators = array_map(intval(...), $currentTicket->collaborators ?? []);

        $userIds = array_values(array_unique(array_filter(
            array_map(fn ($userId): int => $this->userIdOrFail('collaborators', $userId), $collaboratorIds),
            fn (int $userId): bool => $userId > 0,
        )));
        foreach ($userIds as $userId) {
            if (in_array($userId, $currentCollaborators, true)) {
                continue;
            }

            // An unchanged assignee wasn't checked above (it may predate this check), so adding
            // them as a collaborator is a new relationship and is checked like anyone else.
            if ($assigneeWasChecked && $userId === $assigneeId) {
                continue;
            }

            $this->assertUserCanSeeProject('collaborators', $userId, $projectId);
        }

        return $userIds;
    }

    /**
     * A user id as written to a task: a non-negative whole number or digit string; null, '' and
     * 0 mean nobody. Everything else is refused. The assignee is stored as sent, so a digit
     * string with a leading zero ('02') is refused too: the id checked must be the id stored.
     *
     * @param  string  $field  'editorId' or 'collaborators', for the error.
     *
     * @throws ValidationException
     */
    private function userIdOrFail(string $field, mixed $value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }

        if (is_int($value) && $value >= 0) {
            return $value;
        }

        if (is_string($value) && ctype_digit($value) && ($value === '0' || $value[0] !== '0')) {
            return (int) $value;
        }

        $shown = is_string($value) ? $value : (is_scalar($value) ? json_encode($value) : gettype($value));
        $message = sprintf($this->language->__('notifications.ticket_user_id_invalid'), $shown);

        throw new ValidationException([$field => [$message]], $message);
    }

    /**
     * @param  string  $field  'editorId' or 'collaborators', for the error and its wording.
     *
     * @throws AssigneeCannotSeeProjectException
     * @throws ValidationException
     */
    private function assertUserCanSeeProject(string $field, int $userId, int $projectId): void
    {
        if ($this->projectService->isUserAssignedToProject($userId, $projectId)) {
            return;
        }

        $user = app()->make(UserRepository::class)->getUser($userId);
        if (! is_array($user)) {
            $message = sprintf($this->language->__('notifications.ticket_user_not_found'), $userId);

            throw new ValidationException([$field => [$message]], $message);
        }

        $userName = trim(($user['firstname'] ?? '').' '.($user['lastname'] ?? '')) ?: (string) ($user['username'] ?? "User {$userId}");
        $project = $this->projectService->getProject($projectId);
        $projectName = is_array($project) && ($project['name'] ?? '') !== '' ? (string) $project['name'] : "#{$projectId}";

        $key = $field === 'editorId' ? 'notifications.assignee_not_on_project_team' : 'notifications.collaborator_not_on_project_team';

        throw new AssigneeCannotSeeProjectException(
            field: $field,
            userId: $userId,
            userName: $userName,
            projectId: $projectId,
            projectName: $projectName,
            message: sprintf($this->language->__($key), $userName, $projectName),
        );
    }

    /**
     * Time fields take hours and minutes, so a save turns a stored 22:59:59 into 22:59:00 even
     * when the person didn't touch the date or time. That counted as a due date change (history
     * row, "changed the due date" notification). When a date sent without seconds is the stored
     * one to the minute, the stored value is kept. A value sent with seconds (an API caller)
     * is saved as sent.
     *
     * @param  array<string, mixed>  $values  The prepared row (dates in DB format, UTC).
     * @param  array<string, mixed>  $submittedValues  The raw values the caller sent.
     * @param  TicketModel  $currentTicket  The ticket as currently stored.
     * @return array<string, mixed>
     */
    private function keepStoredSecondsForUnchangedTimes(array $values, array $submittedValues, TicketModel $currentTicket): array
    {
        foreach (['dateToFinish', 'editFrom', 'editTo'] as $field) {
            $sent = $submittedValues[$field] ?? null;
            if (! is_string($sent) || preg_match('/\d:\d{2}:\d{2}/', $sent) === 1) {
                continue;
            }

            $new = $this->parseDbDateTimeOrNull($values[$field] ?? null);
            $stored = $this->parseDbDateTimeOrNull($currentTicket->{$field} ?? null);

            // Seconds in the saved value can only come from the caller: keep them, in any format.
            if ($new !== null && $stored !== null && $new->format('s') === '00' && $new->format('Y-m-d H:i') === $stored->format('Y-m-d H:i')) {
                $values[$field] = $currentTicket->{$field};
            }
        }

        return $values;
    }

    /**
     * Partial-update semantics for full-row ticket writes (#3701).
     *
     * updateTicket() and the upsertSubtask() update branch rebuild the whole zp_tickets row, so a
     * field the caller did not send used to be written back as '' — clearing descriptions, tags and
     * dates, resetting the type to "task" and severing a subtask from its parent
     * (dependingTicketId). Every field that was NOT submitted now keeps the value currently stored
     * on the ticket. Applied after prepareTicketDates() so stored (DB-format, UTC) dates are copied
     * verbatim instead of being re-parsed as user input.
     *
     * @param  array<string, mixed>  $values  The prepared row about to be written.
     * @param  array<string, mixed>  $submittedValues  The raw values the caller sent.
     * @param  TicketModel  $currentTicket  The ticket as currently stored.
     * @return array<string, mixed> The row with omitted fields restored from the stored ticket.
     */
    private function keepStoredValuesForOmittedFields(array $values, array $submittedValues, TicketModel $currentTicket): array
    {
        $rowFields = [
            'headline', 'type', 'description', 'projectId', 'editorId', 'date', 'dateToFinish', 'status',
            'planHours', 'tags', 'sprint', 'storypoints', 'hourRemaining', 'priority',
            'acceptanceCriteria', 'editFrom', 'editTo', 'dependingTicketId', 'milestoneid',
        ];

        foreach ($rowFields as $field) {
            if (array_key_exists($field, $submittedValues)) {
                continue;
            }

            $values[$field] = $currentTicket->{$field};
        }

        // Collaborators live in a relation table that the repository rewrites on every update, so
        // an omitted list must carry the current collaborators rather than clear them.
        if (! array_key_exists('collaborators', $submittedValues)) {
            $values['collaborators'] = is_array($currentTicket->collaborators ?? null) ? $currentTicket->collaborators : [];
        }

        return $values;
    }

    /**
     * Adds a new ticket and optionally associates tags with it.
     *
     * @param  int  $id  The unique identifier of the task to be updated.
     * @param  array  $params  An associative array containing the updated task details.
     *                         The array should not include:
     *                         - 'id': The ID of the task (it is excluded automatically).
     *                         - 'act': Internal action parameter (it is excluded automatically).
     *                         Additional fields may include:
     *                         - 'status': The updated status of the task (optional).
     *                         - 'headline': string|null, The title or headline of the ticket (optional).
     *                         - 'type': string|null, The type or category of the ticket (optional).
     *                         - 'description': string|null, The description of the ticket (optional).
     *                         - 'projectId': int|null, The ID of the project associated with the ticket (optional).
     *                         - 'editorId': int|null, The user ID of the editor updating the ticket (optional).
     *                         - 'dateToFinish': string|null, The intended completion date for the ticket (optional).
     *                         - 'timeToFinish': string|null, The intended completion time for the ticket (optional).
     *                         - 'status': int|null, The current status of the ticket (optional).
     *                         - 'planHours': string|null, The planned hours for the ticket (optional).
     *                         - 'tags': string|null, Tags associated with the ticket (optional).
     *                         - 'sprint': string|null, The sprint associated with the ticket (optional).
     *                         - 'storypoints': string|null, The story points for the ticket (optional).
     *                         - 'hourRemaining': string|null, The remaining hours for the ticket (optional).
     *                         - 'priority': int|null, The priority level of the ticket (optional).
     *                         - 'acceptanceCriteria': string|null, Acceptance criteria for completing the ticket (optional).
     *                         - 'editFrom': string|null, Start date of ticket editing (optional).
     *                         - 'timeFrom': string|null, Start time of ticket editing (optional).
     *                         - 'editTo': string|null, End date for ticket editing (optional).
     *                         - 'timeTo': string|null, End time for ticket editing (optional).
     *                         - 'dependingTicketId': int|null, A ticket ID this ticket depends on (optional).
     *                         - 'milestoneid': int|null, The ID of the milestone associated with this ticket (optional).
     * @return bool Returns true if the task is successfully updated, otherwise false.
     *
     * @api
     */
    /**
     * @api
     *
     * Convenience method for "mark this ticket done" without the client
     * needing to know the project's status ID for DONE. Looks up the
     * project's status config, finds the first status with statusType
     * === 'DONE', and patches the ticket's status to that ID.
     *
     * The mobile app calls this from its list-view quick-complete
     * checkbox; without it, mobile would have to preload every project's
     * status config just to mark a single task as done.
     *
     * Returns true on success, false if the ticket doesn't exist or the
     * project has no DONE-type status configured.
     */
    /**
     * @api
     *
     * Inverse of getAllOpenUserTickets — returns the user's DONE tasks
     * (statusType === 'DONE' for the project). Used by mobile's
     * "Done" filter to show completed work.
     */
    #[RequiresPermission(TicketsPermissions::VIEW)]
    public function getAllDoneUserTickets(?int $userId = null, ?int $project = null): array
    {
        return $this->doneTickets($userId, $project);
    }

    /**
     * The person's DONE to-dos (see {@see getAllDoneUserTickets()}).
     *
     * @param  int|null  $requestorId  Whose project access applies; null for the signed-in user's.
     */
    private function doneTickets(?int $userId, ?int $project, ?int $requestorId = null, ?array $ticketIds = null): array
    {
        $tickets = $this->ticketRepository->simpleTicketQuery($userId, $project, requestorId: $requestorId, ticketIds: $ticketIds);

        $ticketArray = [];
        if (is_array($tickets)) {
            $projectStatusLabels = [];

            foreach ($tickets as $ticket) {
                if ($ticket['type'] !== 'milestone') {
                    $projectStatusLabels[$ticket['projectId']] ??= $this->ticketRepository->getStateLabels($ticket['projectId']);

                    $statusConfig = $projectStatusLabels[$ticket['projectId']][$ticket['status']] ?? null;
                    if ($statusConfig && ($statusConfig['statusType'] ?? '') === 'DONE') {
                        $ticket['statusLabel'] = $statusConfig['name'];
                        $ticket['statusClass'] = $statusConfig['class'] ?? '';
                        $ticket['statusType'] = $statusConfig['statusType'] ?? '';
                        $ticketArray[] = $ticket;
                    }
                }
            }
        }

        return $ticketArray;
    }

    /**
     * @api
     *
     * Returns the user's tasks that were marked DONE on a specific date
     * (default today), each annotated with `dateClosed` (the completion
     * timestamp). Powers the mobile "Done today" reflection — an accurate,
     * complete mirror of what actually got finished, including unplanned work.
     *
     * "Closed on date" means the ticket is currently DONE *and* its status
     * was changed to that DONE status on the given date (per zp_tickethistory).
     * So a task finished on an earlier day is excluded, and a task reopened
     * then re-completed the same day is included once. Built on the general
     * getStatusChangeEvents primitive, so throughput/burndown and strategy
     * reporting can reuse the same query.
     *
     * Thin wrapper over {@see getMyClosedTicketsForRange} with from == to.
     */
    #[RequiresPermission(TicketsPermissions::VIEW)]
    public function getMyClosedTicketsForDate(?int $userId = null, ?string $date = null): array
    {
        // Only an omitted date means today; a supplied one is validated by the range form.
        $date ??= dtHelper()->userNow()->format('Y-m-d');

        return $this->getMyClosedTicketsForRange($userId, $date, $date);
    }

    /**
     * @api
     *
     * Range form of {@see getMyClosedTicketsForDate}: the user's tasks marked
     * DONE anywhere within [$from, $to] (inclusive, dates 'Y-m-d'), each
     * annotated with `dateClosed` (the completion timestamp). Powers the mobile
     * Progress "Closed this week / this month" sections — completed arcs are
     * keyed on close-date within the period, independent of how recently the
     * project was otherwise touched, so finished work never disappears.
     *
     * Same "closed" definition as the single-date form: the ticket is currently
     * DONE and its status was changed to that DONE status within the range. A
     * ticket completed more than once in the range is included once, keyed to
     * its latest completion (events are newest-first).
     *
     * "The user's" tasks: a task assigned to the user counts whoever closed it; any other task
     * (one they collaborate on, someone else's, or unassigned) counts when the user closed it.
     * So a teammate finishing a shared task doesn't land in the user's own "done" count, and an
     * unassigned task the user finished does.
     *
     * Dates are days in the user's timezone; they are converted to the UTC span they cover
     * before matching history timestamps.
     *
     * Bounds: an omitted (null) $from or $to defaults to today; any supplied value,
     * including an empty string, must be a real date. The range is then
     * normalized so the earlier date is the lower bound (a reversed range is
     * swapped rather than returning nothing). So passing only one bound yields
     * the span between that date and today, in date order.
     *
     * Without projects.viewAll a caller may only read their OWN closures: a caller-supplied $userId
     * for someone else is forced back to the session user (IDOR guard).
     *
     * @throws ValidationException When $from or $to is not a real 'Y-m-d' date.
     */
    #[RequiresPermission(TicketsPermissions::VIEW)]
    public function getMyClosedTicketsForRange(?int $userId = null, ?string $from = null, ?string $to = null): array
    {
        $sessionUser = (int) session('userdata.id');
        $userId = $userId ?: $sessionUser;
        // IDOR guard: reading another user's closures requires seeing every project.
        if ($userId !== $sessionUser && ! $this->can(ProjectsPermissions::VIEW_ALL)) {
            $userId = $sessionUser;
        }
        if ($userId === 0) {
            return [];
        }

        // Resolve "today" once (in the USER's calendar, not the server's) so a run
        // across midnight can't disagree on bounds.
        $userNow = dtHelper()->userNow();
        $today = $userNow->format('Y-m-d');
        // Only an omitted bound means today. A supplied one, even "" or "0", must be a real date.
        $fromDay = $this->parseUserDay($from ?? $today, 'from', $userNow->getTimezone());
        $toDay = $this->parseUserDay($to ?? $today, 'to', $userNow->getTimezone());
        // Tolerate a reversed range rather than returning nothing.
        if ($fromDay > $toDay) {
            [$fromDay, $toDay] = [$toDay, $fromDay];
        }

        // History timestamps are stored in UTC, but $from/$to are days in the user's calendar.
        // Query the UTC span those days cover, so work finished in the user's evening isn't
        // counted on the next day (or the previous one, east of UTC).
        return $this->closedTicketsBetween($userId, $fromDay->startOfDay()->utc(), $toDay->endOfDay()->utc());
    }

    /**
     * The person's to-dos closed between two UTC times, newest first, each with `dateClosed` (its
     * latest completion in the range) and `closedBy` (the user id who closed it). The rule behind
     * {@see getMyClosedTicketsForRange()}: the to-do is DONE now and was moved to that status in
     * the range; a to-do assigned to the person counts whoever closed it, any other one (shared,
     * someone else's or unassigned) counts when they closed it.
     *
     * Not exposed over JSON-RPC (no @api): it takes any user id and doesn't check permissions.
     * Callers without a session (the weekly summary) pass $withTheirAccess, so the person's own
     * project access applies instead of the signed-in user's, and check what they may see.
     *
     * @return list<array<string, mixed>>
     */
    public function closedTicketsBetween(int $userId, CarbonImmutable $fromUtc, CarbonImmutable $toUtc, bool $withTheirAccess = false): array
    {
        $from = $fromUtc->utc()->format('Y-m-d H:i:s');
        $to = $toUtc->utc()->format('Y-m-d H:i:s');
        $requestorId = $withTheirAccess ? $userId : null;

        // Candidates come from history, not from the person's whole backlog: only tickets whose
        // status changed in the range and that are assigned to them or that they changed (the
        // only ones the rule below can count). They are loaded through the access-scoped query,
        // which keeps the ones currently DONE in projects the requestor can see.
        $candidateIds = $this->ticketRepository->getTicketIdsWithStatusChangesFor($userId, $from, $to);
        if ($candidateIds === []) {
            return [];
        }

        $byId = [];
        foreach ($this->doneTickets(null, null, $requestorId, $candidateIds) as $ticket) {
            $byId[$ticket['id']] = $ticket;
        }
        if ($byId === []) {
            return [];
        }

        $events = $this->ticketRepository->getStatusChangeEvents(array_keys($byId), $from, $to);

        $closed = [];
        foreach ($events as $event) {
            $ticketId = (int) $event['ticketId'];
            $ticket = $byId[$ticketId] ?? null;
            if ($ticket === null || isset($closed[$ticketId])) {
                continue;
            }

            // A task assigned to the user counts whoever closed it; any other task counts when
            // the user closed it.
            $closedByUser = (int) $event['userId'] === $userId;
            $assignedToUser = (int) ($ticket['editorId'] ?? 0) === $userId;
            if (! $closedByUser && ! $assignedToUser) {
                continue;
            }

            // Only count changes INTO the ticket's current (DONE) status — it
            // was actually marked done in the range, not merely touched. Events
            // are newest-first, so the first match keeps the latest completion.
            if ((string) $event['changeValue'] === (string) $ticket['status']) {
                $ticket['dateClosed'] = $event['dateModified'];
                $ticket['closedBy'] = (int) $event['userId'];
                $closed[$ticketId] = $ticket;
            }
        }

        return array_values($closed);
    }

    /**
     * Parses a 'Y-m-d' day in the user's timezone. Rejects anything that isn't a real calendar
     * day: createFromFormat would otherwise roll 2026-02-31 over into March.
     *
     * @throws ValidationException When $day is not a real 'Y-m-d' date.
     */
    private function parseUserDay(string $day, string $field, \DateTimeZone $timezone): CarbonImmutable
    {
        try {
            $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $day, $timezone);
        } catch (\Throwable) {
            $parsed = false;
        }
        if ($parsed === false || $parsed === null || $parsed->format('Y-m-d') !== $day) {
            $message = "{$field} must be a date in Y-m-d format (e.g. 2026-07-27).";

            throw new ValidationException([$field => [$message]], $message);
        }

        return $parsed;
    }

    /**
     * @api
     *
     * Tickets the user COMMENTED on within [$from, $to] that they do NOT own
     * (they're not the ticket's editor) — i.e. work they supported by weighing
     * in on someone else's arc. Powers the mobile Progress "Supported" section
     * (presence counts as much as production).
     *
     * Access safety: commented ticket ids are constrained to the PROJECTS the
     * user can access (getProjectsUserHasAccessTo) — NOT to tickets they edit
     * or collaborate on. Commenting on a ticket rarely makes you its editor or
     * a collaborator, so scoping by those (as an earlier version did via
     * simpleTicketQuery) silently dropped most supported work — it collapsed to
     * "commented AND collaborator" and could return empty even when comments
     * exist. Project access is the correct, still-safe boundary: a historical
     * comment can't surface a ticket in a project the user no longer sees. The
     * ownership filter then drops tickets the user is the editor of — those are
     * "your work," not support. Defaults either bound to today.
     *
     * Without projects.viewAll a caller may only read their OWN commented tickets: a caller-supplied
     * $userId for someone else is forced back to the session user (IDOR guard,
     * matching Projects::getProjectsUserHasAccessTo()).
     *
     * @return array<int, array<string, mixed>> Raw ticket rows (id, headline,
     *                                          projectName, editorId, status, …).
     *
     * Note: these rows do NOT carry the resolved statusLabel / statusClass /
     * statusType that the getAll*UserTickets methods attach.
     */
    #[RequiresPermission(TicketsPermissions::VIEW)]
    public function getMyCommentedTicketsForRange(?int $userId = null, ?string $from = null, ?string $to = null): array
    {
        $sessionUser = (int) session('userdata.id');
        $userId = $userId ?: $sessionUser;
        // IDOR guard: reading someone else's comment activity requires seeing every project.
        if ($userId !== $sessionUser && ! $this->can(ProjectsPermissions::VIEW_ALL)) {
            $userId = $sessionUser;
        }
        if ($userId === 0) {
            return [];
        }
        // Resolve "today" once (in the USER's calendar, not the server's) so a run
        // across midnight can't disagree on bounds.
        $today = dtHelper()->userNow()->format('Y-m-d');
        $from = $from ?: $today;
        $to = $to ?: $today;
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }

        $commentedIds = $this->ticketRepository->getTicketIdsCommentedByUser($userId, $from, $to);
        if ($commentedIds === []) {
            return [];
        }

        // Scope to the projects the user can see — the correct access boundary
        // for "tickets I commented on" (you comment on others' work without
        // being its editor/collaborator, so filtering by those would drop it).
        $projects = $this->projectService->getProjectsUserHasAccessTo($userId);
        if (! is_array($projects) || $projects === []) {
            return [];
        }
        $projectIds = array_values(array_filter(array_map(
            fn ($p): int => (int) ($p['id'] ?? 0),
            $projects
        )));
        if ($projectIds === []) {
            return [];
        }

        $tickets = $this->ticketRepository->getTicketsByIdsWithinProjects($commentedIds, $projectIds);

        // "Supported", not "yours": drop tickets the user is the editor of.
        $out = [];
        foreach ($tickets as $ticket) {
            if ((string) ($ticket['editorId'] ?? '') === (string) $userId) {
                continue;
            }
            $out[] = $ticket;
        }

        return $out;
    }

    /**
     * @api
     *
     * Companion to markTicketDone for un-completing. Resolves the
     * project's first NEW-statusType status and patches to it. Used by
     * mobile's "Done" filter — tap the checked checkbox to bring a task
     * back into the active list.
     */
    #[RequiresPermission(TicketsPermissions::EDIT, entityScoped: true)]
    public function markTicketReopen(int $id): bool
    {
        $ticket = $this->ticketRepository->getTicket($id);
        if (! $ticket || empty($ticket->projectId)) {
            return false;
        }

        $this->authorize(TicketsPermissions::EDIT, (int) $ticket->projectId);

        $statusLabels = $this->ticketRepository->getStateLabels((int) $ticket->projectId);

        $newStatusId = null;
        foreach ($statusLabels as $statusId => $config) {
            if (($config['statusType'] ?? '') === 'NEW') {
                $newStatusId = (int) $statusId;
                break;
            }
        }

        if ($newStatusId === null) {
            return false;
        }

        return $this->patch($id, ['status' => $newStatusId]);
    }

    /**
     * Mark a ticket done by resolving the project's first DONE-statusType status and patching to
     * it. Mobile's swipe-to-complete (the marquee gesture). Companion to {@see markTicketReopen}.
     *
     * Was unexposed (-32601) AND unauthorized — unlike its reopen companion it carried no @api,
     * no #[RequiresPermission], and no in-body authorize (patch()'s dispatch attribute does not
     * fire on this internal call). Now mirrors markTicketReopen exactly.
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::EDIT, entityScoped: true)]
    public function markTicketDone(int $id): bool
    {
        $ticket = $this->ticketRepository->getTicket($id);
        if (! $ticket || empty($ticket->projectId)) {
            return false;
        }

        $this->authorize(TicketsPermissions::EDIT, (int) $ticket->projectId);

        $statusLabels = $this->ticketRepository->getStateLabels((int) $ticket->projectId);

        $doneStatusId = null;
        foreach ($statusLabels as $statusId => $config) {
            if (($config['statusType'] ?? '') === 'DONE') {
                $doneStatusId = (int) $statusId;
                break;
            }
        }

        if ($doneStatusId === null) {
            return false;
        }

        return $this->patch($id, ['status' => $doneStatusId]);
    }

    /**
     * Archives a to-do (the protected Archived status): it leaves boards and lists and keeps its
     * time entries and comments. Same rights as editing the to-do.
     *
     * @param  int  $id  The to-do.
     * @return string|false The to-do's headline, or false when the change couldn't be saved.
     *
     * @throws NotFoundException When there is no such to-do or the caller can't see it.
     * @throws AuthorizationException When the caller may not edit it.
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::EDIT, entityScoped: true)]
    public function archiveTicket(int $id): string|false
    {
        $ticket = $this->getTicket($id);
        if (! $ticket) {
            throw new NotFoundException('There is no to-do with that ID, or you can\'t see it.');
        }
        $this->authorize(TicketsPermissions::EDIT, (int) $ticket->projectId);

        if ((int) $ticket->status !== self::ARCHIVED_STATUS
            && ! $this->patchTicket($id, ['status' => self::ARCHIVED_STATUS])) {
            return false;
        }

        return (string) $ticket->headline;
    }

    /**
     * Brings an archived to-do back: it gets the newest status its history recorded before it was
     * archived, or a status of the project's New type when Leantime has no earlier status for it (a
     * to-do never changed before archiving) or that status no longer exists. Same rights as editing the
     * to-do.
     *
     * @param  int  $id  The archived to-do.
     * @return array{headline: string, status: int, statusName: string}|false The to-do and the status it has now, or
     *                                                                        false when the change couldn't be saved.
     *
     * @throws NotFoundException When there is no such to-do or the caller can't see it.
     * @throws ValidationException When the to-do isn't archived, or it has no earlier status and the
     *                             project has no status of the New type.
     * @throws AuthorizationException When the caller may not edit it.
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::EDIT, entityScoped: true)]
    public function restoreTicket(int $id): array|false
    {
        $ticket = $this->getTicket($id);
        if (! $ticket) {
            throw new NotFoundException('There is no to-do with that ID, or you can\'t see it.');
        }
        $this->authorize(TicketsPermissions::EDIT, (int) $ticket->projectId);

        if ((int) $ticket->status !== self::ARCHIVED_STATUS) {
            $message = 'This to-do isn\'t archived.';

            throw new ValidationException(['id' => [$message]], $message);
        }

        $status = $this->ticketHistoryRepo->getStatusBeforeArchive($id);
        $labels = $this->ticketRepository->getStateLabels((int) $ticket->projectId);
        if ($status === null || $status === self::ARCHIVED_STATUS || ! array_key_exists($status, $labels)) {
            $status = $this->resolveProjectStatusKeyForType((int) $ticket->projectId, 'NEW');
        }

        if ($status === null) {
            $message = 'This project has no status of the New type to bring the to-do back to.';

            throw new ValidationException(['id' => [$message]], $message);
        }

        if (! $this->patchTicket($id, ['status' => $status])) {
            return false;
        }

        return [
            'headline' => (string) $ticket->headline,
            'status' => $status,
            'statusName' => (string) ($this->statusLabelName((int) $ticket->projectId, $status) ?? $status),
        ];
    }

    /**
     * Authorized JSON-RPC entry point for patching a single ticket field.
     *
     * Unlike the internal patch(), this enforces authorization because the
     * JSON-RPC endpoint has no controller-level role gate: the caller must be an
     * editor or above AND be assigned to the ticket's project (prevents
     * cross-project IDOR via a smuggled ticket id).
     *
     * Field names the ticket does not have are never written. When NONE of the submitted fields
     * can be applied the call fails with a ValidationException instead of reporting a silent
     * no-op; with $strict any unknown field fails the call (#3704). Unknown fields are listed in
     * the error data under `ignoredFields`.
     *
     * @param  int  $id  The ticket id to update
     * @param  array  $values  The fields to update
     * @param  bool  $strict  Reject the whole patch when any field is unknown (default false).
     * @return bool True on success (false only if the underlying write fails)
     *
     * @throws AuthorizationException If the caller is not an editor, or is not assigned to the ticket's project
     * @throws NotFoundException If the ticket does not exist
     * @throws ValidationException If no field can be applied, or (strict) any field is unknown
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::EDIT, entityScoped: true)]
    public function patchTicket(int $id, array $values, bool $strict = false): bool
    {
        // getTicket() returns false when the user can't access the ticket's project.
        $ticket = $this->getTicket($id);
        if (! $ticket) {
            throw new NotFoundException('The task you tried to edit could not be found.');
        }

        // Editor+ in the ticket's project (project-scoped role, not the session role) AND
        // access to it. Replaces the prior session-scoped userIsAtLeast + assignment checks.
        $this->authorize(TicketsPermissions::EDIT, (int) $ticket->projectId);

        $values = self::withMilestoneFieldName($values);
        $ignoredFields = $this->getIgnoredPatchFields($values);
        $nothingApplies = count($ignoredFields) === count($values);

        if ($nothingApplies || ($strict && $ignoredFields !== [])) {
            $message = $values === []
                ? 'No fields to update were provided.'
                : 'Unknown ticket field(s): '.implode(', ', $ignoredFields).'. Updatable fields include headline, description, status, type, priority, tags, editorId, projectId, milestoneid, dependingTicketId, sprint, storypoints, planHours, hourRemaining, dateToFinish, editFrom, editTo, acceptanceCriteria, collaborators.';

            throw new ValidationException(['ignoredFields' => $ignoredFields], $message);
        }

        return $this->patch($id, $values);
    }

    /**
     * The milestone a quick-add form sends. The forms copy the list's milestone filter, which can
     * hold several IDs ("786,12"); the to-do goes into the first, as quick add always saved it.
     * The API itself takes one milestone ID.
     *
     * @param  mixed  $filter  The form's milestone value: one ID, a comma list or a list.
     * @return string The first ID, or '' for none.
     */
    public static function milestoneFromQuickAddFilter(mixed $filter): string
    {
        $value = is_array($filter) ? implode(',', array_map(strval(...), $filter)) : (string) ($filter ?? '');

        return trim(explode(',', $value)[0]);
    }

    /**
     * The milestone sent for a to-do. The column is milestoneid; the API also calls the field
     * milestoneId and milestone. milestoneid wins when several are sent.
     *
     * @param  array<string, mixed>  $params  The submitted fields.
     * @return int|string The milestone ID (0 = none), or '' when none of the fields was sent.
     *
     * @throws ValidationException When the value isn't a whole number of 0 or more: casting
     *                             would put the to-do in another milestone (12.9 -> 12) or none.
     */
    private static function milestoneFromInput(array $params): int|string
    {
        $raw = $params['milestoneid'] ?? $params['milestoneId'] ?? $params['milestone'] ?? null;
        if ($raw === null || $raw === '') {
            return '';
        }

        $id = is_int($raw) || is_string($raw)
            ? filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]])
            : false;
        if ($id === false) {
            $message = 'The milestone is a milestone ID (a whole number), or 0 for none.';

            throw new ValidationException(['milestoneid' => [$message]], $message);
        }

        return $id;
    }

    /**
     * The to-do's milestone is the column milestoneid. addTask and bulkAddTasks call it
     * "milestone", so a patch with "milestone" (any case) writes milestoneid too, unless the patch
     * also names milestoneid (any case), which then wins and "milestone" is reported as unknown.
     *
     * @param  array<string, mixed>  $values  The submitted field => value pairs.
     * @return array<string, mixed> The same pairs, with "milestone" renamed to milestoneid.
     */
    private static function withMilestoneFieldName(array $values): array
    {
        $keys = array_map(fn (string $key): string => strtolower((string) $key), array_keys($values));
        if (in_array('milestoneid', $keys, true)) {
            return $values;
        }

        $renamed = [];
        foreach ($values as $field => $value) {
            $renamed[strtolower((string) $field) === 'milestone' ? 'milestoneid' : $field] = $value;
        }

        return $renamed;
    }

    /**
     * The submitted patch fields that do not exist on a ticket and would be silently dropped.
     *
     * Not an @api method: MCP tools use it to tell the caller which fields were ignored (#3704).
     *
     * @param  array<string, mixed>  $values  The submitted field => value pairs.
     * @return array<int, string> The ignored field names, in submission order.
     */
    public function getIgnoredPatchFields(array $values): array
    {
        // Consumed by patch() itself rather than written as columns.
        $handledFields = ['collaborators', 'timetofinish', 'timefrom', 'timeto'];

        $ignoredFields = [];
        foreach (array_keys(self::withMilestoneFieldName($values)) as $field) {
            $field = (string) $field;
            if (in_array(strtolower($field), $handledFields, true) || TicketRepository::isPatchableField($field)) {
                continue;
            }

            $ignoredFields[] = $field;
        }

        return $ignoredFields;
    }

    /**
     * Set a ticket's status from a semantic status type ("new" / "inprogress" / "done").
     *
     * Used by the program cross-project kanban: columns are status types, but the value
     * written is always a real status key that exists in the ticket's OWN project, so a
     * drag on the program board can never leave the task with a status its project board
     * doesn't recognize. Authorization (edit in the ticket's project) is delegated to
     * patchTicket().
     *
     * @api
     */
    public function setTicketStatusByType(int $ticketId, string $statusType): bool
    {
        $ticket = $this->getTicket($ticketId);
        if (! $ticket) {
            throw new NotFoundException('The task you tried to edit could not be found.');
        }

        $targetStatus = $this->resolveProjectStatusKeyForType(
            (int) $ticket->projectId,
            $statusType,
            $ticket->status === null ? null : (int) $ticket->status
        );

        if ($targetStatus === null) {
            return false;
        }

        return $this->patchTicket($ticketId, ['status' => $targetStatus]);
    }

    /**
     * Resolve a status key, valid in $projectId, for a desired semantic status type.
     *
     * Preserves the current status when it already belongs to the requested type, so a
     * cross-project board move never collapses e.g. "Blocked" into plain "In Progress".
     * Otherwise prefers the seed canonical key for the type, falling back to the lowest
     * sortKey status of that type in the project.
     */
    private function resolveProjectStatusKeyForType(int $projectId, string $statusType, ?int $currentStatus = null): ?int
    {
        $statusType = strtoupper($statusType);
        $labels = $this->ticketRepository->getStateLabels($projectId);

        // Already the right type → keep the existing key (only the column changed visually).
        if ($currentStatus !== null
            && isset($labels[$currentStatus])
            && ($labels[$currentStatus]['statusType'] ?? '') === $statusType) {
            return $currentStatus;
        }

        // Prefer the seed canonical key for this type when present with the matching type.
        $canonicalByType = ['NEW' => 3, 'INPROGRESS' => 4, 'DONE' => 0];
        $canonical = $canonicalByType[$statusType] ?? null;
        if ($canonical !== null
            && isset($labels[$canonical])
            && ($labels[$canonical]['statusType'] ?? '') === $statusType) {
            return $canonical;
        }

        // Otherwise the lowest sortKey status of that type defined in the project.
        $candidates = [];
        foreach ($labels as $key => $status) {
            if (($status['statusType'] ?? '') === $statusType) {
                $candidates[$key] = $status['sortKey'] ?? PHP_INT_MAX;
            }
        }

        if ($candidates === []) {
            return null;
        }

        asort($candidates);

        return (int) array_key_first($candidates);
    }

    /**
     * Add and remove tags on a to-do without sending its whole tag list. The list is read and
     * written under a row lock, so a tag someone adds at the same moment isn't lost. Matching is
     * case-insensitive: adding a tag the to-do already has (in any case) changes nothing, and
     * removing "urgent" also removes "Urgent". A tag in both lists ends up removed.
     *
     * @param  int  $id  To-do id.
     * @param  mixed  $add  Tags to add: a comma-separated string or a list of strings.
     * @param  mixed  $remove  Tags to remove: a comma-separated string or a list of strings.
     * @return array<int, string> The to-do's tags after the change.
     *
     * @throws NotFoundException When the to-do doesn't exist.
     * @throws ValidationException When the id is a milestone (its tags field holds its colour), neither
     *                             list has a tag, a list isn't text, a tag contains a comma, or the tags
     *                             would be longer than the column holds.
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::EDIT, entityScoped: true)]
    public function changeTags(int $id, mixed $add = [], mixed $remove = []): array
    {
        $ticket = $this->getTicket($id);
        if (! $ticket) {
            throw new NotFoundException("Could not find to-do #{$id}, or you do not have access to it.");
        }

        $this->authorize(TicketsPermissions::EDIT, (int) $ticket->projectId);

        // A milestone's tags column stores its colour: a tag would turn #3399ff into "#3399ff,urgent".
        if (($ticket->type ?? '') === 'milestone') {
            $message = "#{$id} is a milestone; milestones have no tags (that field holds their colour).";

            throw new ValidationException(['id' => [$message]], $message);
        }

        // Tags are stored comma-separated, so a tag in a list can't contain a comma: "a,b" as one
        // item is refused instead of being read as two tags.
        foreach (['add' => $add, 'remove' => $remove] as $field => $given) {
            if (is_array($given) && array_filter($given, fn ($tag): bool => is_string($tag) && str_contains($tag, ',')) !== []) {
                $message = "A tag in {$field} contains a comma. Send each tag as its own list item, without commas.";

                throw new ValidationException([$field => [$message]], $message);
            }
        }

        $toAdd = self::tagNames($add, 'add');
        $toRemove = self::tagNames($remove, 'remove');
        if ($toAdd === [] && $toRemove === []) {
            $message = 'Give at least one tag to add or remove.';

            throw new ValidationException(['tags' => [$message]], $message);
        }

        $removeKeys = array_map(mb_strtolower(...), $toRemove);
        $result = [];

        $changed = $this->ticketRepository->changeTicketTags($id, (int) $ticket->projectId, function (string $stored) use ($toAdd, $removeKeys, &$result): string {
            $tags = [];
            foreach (array_merge(self::tagNames($stored), $toAdd) as $tag) {
                $key = mb_strtolower($tag);
                if (! in_array($key, $removeKeys, true) && ! isset($tags[$key])) {
                    $tags[$key] = $tag;
                }
            }

            $result = array_values($tags);
            $new = implode(',', $result);

            // The tags column holds 255 characters. Refuse a longer list instead of letting the
            // database cut it short (MySQL) or fail (PostgreSQL); nothing is written.
            if (mb_strlen($new) > self::TAGS_MAX_LENGTH) {
                $message = 'The tags would be longer than '.self::TAGS_MAX_LENGTH.' characters in all. Remove a tag first, or use shorter ones.';

                throw new ValidationException(['add' => [$message]], $message);
            }

            // Unchanged apart from spacing: keep what's stored.
            return $new === self::tagList($stored) ? $stored : $new;
        });

        if ($changed === null) {
            throw new NotFoundException("Could not find to-do #{$id}, or you do not have access to it.");
        }

        if ($changed) {
            // A new emitting site: no historical string name to rebuild, so no legacyHook.
            TicketUpdated::dispatch(ticketId: $id);
        }

        return $result;
    }

    /**
     * Patch individual fields of a ticket.
     *
     * Self-authorizing: besides the @api wrappers (patchTicket, markTicketDone, ...) this is
     * called directly by HTMX controllers, widgets and MCP tools, none of which pass through the
     * #[RequiresPermission] dispatch gate. It therefore requires tickets.edit on the ticket's
     * REAL project (project-scoped role + membership), and edit on the target project when the
     * patch moves the ticket.
     *
     * @param  int|string  $id  The ticket id.
     * @param  mixed  $params  Field => value pairs to update (any non-array is rejected).
     * @return bool True on success, false when the ticket is not visible or the write fails.
     *
     * @throws AuthorizationException When the caller may not edit the ticket (or the target project).
     * @throws ValidationException When the status is unknown, the milestone isn't a whole number, the new parent is missing, hidden or in another project, or the target is a strategy or program (#4015).
     */
    public function patch($id, $params): bool
    {
        if (! is_array($params)) {
            return false;
        }

        // Strip non-ticket fields that may leak in from the framework or form submissions
        unset(
            $params['id'],
            $params['act'],
            $params['request_parts'],
            $params['saveTicket'],
            $params['saveAndCloseTicket'],
        );

        // The repository matches field names case-insensitively. Use its canonical names from
        // here on, so every check below sees the fields exactly as they will be written.
        $params = $this->canonicalPatchFields($params);

        // The column is a number: "Release 1" would be written as 0, and the to-do would lose its milestone.
        if (isset($params['milestoneid']) && $params['milestoneid'] !== '') {
            $params['milestoneid'] = self::milestoneFromInput($params);
        }

        // Plain text from JSON-RPC or MCP keeps its line breaks; editor HTML passes through.
        // After canonicalPatchFields(), so "Description" or "DESCRIPTION" is converted too.
        if (isset($params['description']) && is_string($params['description'])) {
            $params['description'] = Str::textToHtml($params['description']);
        }

        $ticket = $this->getTicket($id);

        if (! $ticket) {
            return false;
        }

        $this->authorize(TicketsPermissions::EDIT, (int) $ticket->projectId);

        // Read before the write so a status change can be told apart from a re-save.
        $ticketBefore = $ticket;
        $previousStatus = $ticket->status;
        $previousProjectId = (int) $ticket->projectId;

        // Reassigning a ticket to a different project requires edit rights in the TARGET project,
        // not just the source (which the @api callers already authorized). Without this a user
        // could move/inject a ticket into a project they have no access to.
        if (isset($params['projectId']) && (int) $params['projectId'] !== (int) $ticket->projectId) {
            $this->authorize(TicketsPermissions::EDIT, (int) $params['projectId']);
            $this->assertProjectCanHoldTodos((int) $params['projectId']);
        }

        // A newly set parent must be a ticket the caller can see, like on create (#3702).
        if (array_key_exists('dependingTicketId', $params) && (int) $params['dependingTicketId'] !== (int) $ticket->dependingTicketId) {
            $this->assertParentTicketIsVisible($params['dependingTicketId'], (int) ($params['projectId'] ?? $ticket->projectId));
        }

        $collaborators = $this->assertAssigneesCanSeeProject(
            (int) ($params['projectId'] ?? $ticket->projectId),
            $params['editorId'] ?? null,
            array_key_exists('collaborators', $params) ? ($params['collaborators'] ?? []) : null,
            $ticket,
        );
        if ($collaborators !== null) {
            $params['collaborators'] = $collaborators;
        }

        // On a move, links that belong to the old project (parent, milestone, sprint) are cleared
        // unless the caller set them; explicitly set milestone/sprint must belong to the target.
        if (isset($params['projectId'])) {
            foreach ($this->clearForeignProjectLinksOnMove($ticket, (int) $params['projectId'], $params) as $field => $clearedValue) {
                $params[$field] = $clearedValue;
            }
        }

        // Moving without a status: map the current status to the target project's equivalent type.
        $isMove = isset($params['projectId']) && (int) $params['projectId'] !== (int) $ticket->projectId;
        if ($isMove && (! array_key_exists('status', $params) || $params['status'] === null || $params['status'] === '')) {
            $params['status'] = $this->mapStatusToProject($ticket, (int) $params['projectId']);
        }

        // Resolve a status name/type to the project's status id; an empty status is dropped rather
        // than written as '' (which the int column stores as 0 = Done) (#3702).
        if (array_key_exists('status', $params)) {
            $statusProjectId = (int) ($params['projectId'] ?? $ticket->projectId);
            $params['status'] = $this->resolveStatusInput($params['status'], $statusProjectId);
            if ($params['status'] === null) {
                unset($params['status']);
            }
        }

        // Handle collaborators separately since they live in the relationship table, not on zp_tickets
        $collaboratorsUpdated = false;
        if (array_key_exists('collaborators', $params)) {
            $collaborators = is_array($params['collaborators']) ? $params['collaborators'] : [];
            $this->ticketRepository->removeCollaborators($id);
            $this->ticketRepository->addCollaborators($id, $collaborators, session('userdata.id'));
            $collaboratorsUpdated = true;
            unset($params['collaborators']);
        }

        $params = $this->prepareTicketDates($params);

        $return = $this->ticketRepository->patchTicket($id, $params);

        if (! $return && ! $collaboratorsUpdated) {
            return false;
        }

        TicketUpdated::dispatch(ticketId: (int) $id, legacyHook: __FUNCTION__);

        $parentBefore = $ticketBefore->dependingTicketId ?? 0;
        $parentAfter = array_key_exists('dependingTicketId', $params) ? $params['dependingTicketId'] : $parentBefore;
        $this->dispatchSubtasksUpdatedForParents($parentBefore, $parentAfter);

        if ($return) {
            $this->dispatchTicketChangeEvents((int) $id, $ticketBefore, $params);
        }

        $statusSet = isset($params['status']);
        [$dueDateChanged, $newDueDate] = $return ? $this->dueDateChange($ticketBefore, $params) : [false, null];

        // Todo: create events and move notification logic to notification module
        if ($statusSet) {
            $this->dispatchTicketCompletedOnTransition(
                (int) $id,
                $previousStatus,
                $previousProjectId,
                $params['status'],
                (int) ($params['projectId'] ?? $previousProjectId),
                $ticketBefore
            );
        }

        // A status write notifies as before; a due-date change now does too (it used to reach nobody).
        if ($statusSet || $dueDateChanged) {
            $ticket = $this->getTicket($id);
            if (! $ticket) {
                return true;
            }

            if ($statusSet) {
                $this->stopTimerWhenTicketIsDone((int) $id, $params['status'], (int) $ticket->projectId);
            }

            $statusChanged = $statusSet && (string) $params['status'] !== (string) $previousStatus;

            $subject = sprintf($this->language->__('email_notifications.todo_update_subject'), $id, strip_tags($ticket->headline));
            $actual_link = BASE_URL.'/dashboard/home#/tickets/showTicket/'.$id;
            $updateLine = fn (bool $forPush): string => $this->ticketUpdateMessage(
                (string) $ticket->headline,
                (int) $ticket->projectId,
                $previousStatus,
                $statusSet ? $params['status'] : null,
                $dueDateChanged,
                $newDueDate,
                forPush: $forPush,
            );
            $message = $updateLine(false);

            $notification = app()->make(NotificationModel::class);
            $notification->url = [
                'url' => $actual_link,
                'text' => $this->language->__('email_notifications.todo_update_cta'),
            ];
            $notification->entity = $ticket;
            $notification->module = 'tickets';
            $notification->action = $statusChanged || ! $dueDateChanged ? 'status_changed' : 'due_date_changed';
            $notification->projectId = $ticket->projectId ?? session('currentProject') ?? -1;
            $notification->subject = $subject;
            $notification->authorId = session('userdata.id');
            $notification->message = $message;
            $notification->pushBody = $updateLine(true);

            $this->projectService->notifyProjectUsers($notification);
        }

        return true;
    }

    /**
     * moveTicket - Moves a ticket from one project to another. A milestone takes its children along and a
     * To-Do its subtasks; they stay linked to it.
     *
     * @throws BindingResolutionException
     * @throws AuthorizationException When the caller may not edit the ticket or the target project.
     * @throws ValidationException When the target project is a strategy or program (#4015).
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::EDIT, entityScoped: true)]
    public function moveTicket(int $id, int $projectId): bool
    {
        $ticket = $this->getTicket($id);

        if (! $ticket) {
            return false;
        }

        // Edit rights in BOTH the source project (above) and the TARGET project — otherwise a
        // user with access to project A could inject tickets into project B they can't touch.
        $this->authorize(TicketsPermissions::EDIT, (int) $ticket->projectId);
        $this->authorize(TicketsPermissions::EDIT, $projectId);

        $milestoneTickets = [];
        $subtasks = [];
        if ($ticket->type == 'milestone') {
            $milestoneTickets = $this->getAll(['milestone' => $ticket->id]);
        } else {
            $subtasks = $this->getSubtasksDeepestFirst((int) $ticket->id);
        }

        // A subtask can live in another project. Check them all before anything is written.
        foreach (array_unique(array_map(intval(...), array_column($subtasks, 'projectId'))) as $subtaskProjectId) {
            $this->authorize(TicketsPermissions::EDIT, $subtaskProjectId);
        }

        // Move the ticket before its children: patch() keeps a child's milestone or parent link
        // only when that ticket is already in the target project.
        $ticketMoved = $this->patch($ticket->id, [
            'projectId' => $projectId,
            'sprint' => null,
            'dependingTicketId' => null,
            'milestoneid' => null,
        ]);

        if (! $ticketMoved) {
            return false;
        }

        foreach ($milestoneTickets as $childTicket) {
            $childMoved = $this->patch($childTicket['id'], [
                'projectId' => $projectId,
                'sprint' => null,
            ]);

            if (! $childMoved) {
                return false;
            }
        }

        foreach (array_reverse($subtasks) as $subtask) {
            $changes = [
                'projectId' => $projectId,
                'sprint' => null,
                'milestoneid' => null,
            ];

            // Archived counts as a DONE type, so patch() would map it to the target's Done status.
            if ((int) $subtask['status'] === -1) {
                $changes['status'] = -1;
            }

            if (! $this->patch((int) $subtask['id'], $changes)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return bool|string[]
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::EDIT, entityScoped: true)]
    public function quickUpdateMilestone($params): array|bool
    {
        if ($params['headline'] == '') {
            return ['status' => 'error', 'message' => 'Headline Missing'];
        }

        $milestoneId = (int) $params['id'];

        // Load via the service so the project-assignment gate applies; a milestone
        // in a project the user can't access returns false. (review)
        $existingMilestone = $this->getTicket($milestoneId);

        if (! $existingMilestone) {
            return ['status' => 'error', 'message' => 'You are not allowed to edit this milestone.'];
        }

        $currentProjectId = (int) $existingMilestone->projectId;

        // Editing a milestone is an edit op: require tickets.edit in the milestone's
        // OWN project, evaluated project-scoped rather than against the session
        // project's role. (review)
        if (! $this->can(TicketsPermissions::EDIT, $currentProjectId)) {
            return ['status' => 'error', 'message' => 'You are not allowed to edit this milestone.'];
        }

        // Honor the project chosen in the milestone dialog (#3294); the dialog
        // posts projectId via a <select>. Fall back to the milestone's current
        // project when callers (e.g. inline kanban edits) don't supply one.
        $targetProjectId = (int) ($params['projectId'] ?? $currentProjectId);

        $this->assertAssigneesCanSeeProject($targetProjectId, $params['editorId'] ?? null, null, $existingMilestone);

        if ($targetProjectId !== $currentProjectId) {
            // The projectId is caller-supplied: require tickets.edit in the target
            // project too, so a milestone can't be moved into a project where the
            // user lacks edit rights. (#3294 review / IDOR)
            if (! $this->can(TicketsPermissions::EDIT, $targetProjectId)) {
                return ['status' => 'error', 'message' => 'You are not allowed to move this milestone to that project.'];
            }

            // Moving a milestone must take its tasks with it, otherwise they're
            // left orphaned referencing a milestone in another project. moveTicket()
            // already moves the milestone's children and the milestone row. (#3294 review)
            if ($this->moveTicket($milestoneId, $targetProjectId) === false) {
                return ['status' => 'error', 'message' => 'Could not move milestone to the new project.'];
            }
        }

        // The milestone window doesn't show the created date or the to-do fields a milestone
        // doesn't use, so a save keeps their stored values instead of resetting them. A move to
        // another project cleared the sprint and related to-do (moveTicket()): those belong to the
        // old project, so they stay cleared.
        $movedProject = $targetProjectId !== $currentProjectId;
        $values = [
            'headline' => $params['headline'],
            'type' => 'milestone',
            'description' => $existingMilestone->description ?? '',
            'projectId' => $targetProjectId,
            'editorId' => $params['editorId'],
            'userId' => session('userdata.id'),
            'date' => $existingMilestone->date ?: dtHelper()->dbNow()->formatDateTimeForDb(),
            'dateToFinish' => '',
            'status' => $params['status'],
            'storypoints' => $existingMilestone->storypoints ?? '',
            'hourRemaining' => $existingMilestone->hourRemaining ?? '',
            'planHours' => $existingMilestone->planHours ?? '',
            'sprint' => $movedProject ? '' : ($existingMilestone->sprint ?? ''),
            'acceptanceCriteria' => $existingMilestone->acceptanceCriteria ?? '',
            'priority' => $existingMilestone->priority ?? 3,
            'dependingTicketId' => $movedProject ? '' : ($existingMilestone->dependingTicketId ?? ''),
            'milestoneid' => $params['dependentMilestone'],
            'tags' => $params['tags'],
            'editFrom' => $params['editFrom'] ?? '',
            'editTo' => $params['editTo'] ?? '',
        ];

        // Callers without the field (e.g. inline kanban edits) must not wipe a saved outcome.
        if (array_key_exists('outcomeImpact', $params)) {
            $values['outcomeImpact'] = $params['outcomeImpact'];
        }

        $values = $this->prepareTicketDates($values);

        // $params is an array of field names. Exclude id
        $updated = $this->ticketRepository->updateTicket($values, $milestoneId);

        if ($updated) {
            // Only after a successful write: the event means "fired after a milestone was updated".
            MilestoneUpdated::dispatch(milestoneId: $milestoneId, projectId: $targetProjectId, legacyHook: __FUNCTION__);

            $this->dispatchTicketCompletedOnTransition(
                $milestoneId,
                $existingMilestone->status,
                $currentProjectId,
                $values['status'],
                $targetProjectId,
                $existingMilestone
            );
        }

        return $updated;
    }

    /**
     * Loads a milestone (or any ticket) by id for the milestone dialog.
     *
     * Entity-scoped: the id is a ticket id, not a project id, so the attribute only marks
     * coverage and the body authorizes tickets.view against the milestone's REAL project.
     *
     * @param  int  $id  The ticket/milestone id.
     * @return TicketModel|bool The milestone model, or false if not found or not viewable.
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::VIEW, entityScoped: true)]
    public function getMilestone(int $id): TicketModel|bool
    {
        $milestone = $this->ticketRepository->getTicket($id);

        // Verify the user may view the milestone's project (role + membership).
        if ($milestone && ! empty($milestone->projectId) && $this->can(TicketsPermissions::VIEW, (int) $milestone->projectId)) {
            return $milestone;
        }

        return false;
    }

    /**
     * Builds a new (unsaved) milestone model with sensible defaults for the
     * milestone dialog: status 3 ("New"), an edit window from today through
     * one week from today.
     *
     * @return TicketModel The pre-populated milestone model.
     */
    public function getNewMilestone(): TicketModel
    {
        $milestone = app()->make(TicketModel::class);
        $milestone->status = 3;

        $today = dtHelper()->userNow();
        $milestone->editFrom = $today->format('Y-m-d');
        $milestone->editTo = $today->addWeek()->format('Y-m-d');

        return $milestone;
    }

    /**
     * Adds a comment to a milestone and fires the milestone comment
     * notification to project users. Mirrors the legacy EditMilestone
     * controller flow exactly (comment add + dedicated milestone comment
     * notification on top of the generic comment notification).
     *
     * @param  array  $params  Request params containing 'id', 'text' and 'father'.
     * @param  mixed  $milestone  The milestone entity the comment belongs to (TicketModel or false when not found).
     * @return bool True if the comment was added, false otherwise.
     *
     * @api
     */
    #[RequiresPermission('comments.create', entityScoped: true)]
    public function addMilestoneComment(array $params, mixed $milestone): bool
    {
        $milestoneId = (int) $params['id'];

        $values = [
            'text' => $params['text'],
            'date' => date('Y-m-d H:i:s'),
            'userId' => session('userdata.id'),
            'moduleId' => $milestoneId,
            'father' => $params['father'],
        ];

        $messageId = $this->commentService->addComment($values, 'ticket', $milestoneId, $milestone);

        if (! $messageId) {
            return false;
        }

        $values['id'] = $messageId;

        $subject = $this->language->__('email_notifications.new_comment_milestone_subject');
        $actualLink = BASE_URL.'#/tickets/editMilestone/'.$milestoneId;
        $message = sprintf($this->language->__('email_notifications.new_comment_milestone_message'), session('userdata.name'));

        $notification = app()->make(NotificationModel::class);
        $notification->url = [
            'url' => $actualLink,
            'text' => $this->language->__('email_notifications.new_comment_milestone_cta'),
        ];
        $notification->entity = $values;
        $notification->module = 'comments';
        $notification->action = 'commented';
        // The milestone's own project, not the session's: it can be opened from another project.
        $milestoneProjectId = is_object($milestone) ? (int) ($milestone->projectId ?? 0) : 0;
        $notification->projectId = $milestoneProjectId > 0 ? $milestoneProjectId : session('currentProject');
        $notification->subject = $subject;
        $notification->authorId = session('userdata.id');
        $notification->message = $message;

        $this->projectService->notifyProjectUsers($notification);

        return true;
    }

    /**
     * Updates a milestone from the milestone dialog and, on success, fires the
     * milestone-updated notification to project users. Wraps
     * quickUpdateMilestone() so existing non-dialog callers keep their current
     * (notification-free) behavior.
     *
     * @param  array  $params  Milestone fields including 'id' and 'headline'.
     * @return array|bool The quickUpdateMilestone result.
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::EDIT, entityScoped: true)]
    public function updateMilestoneFromDialog(array $params): array|bool
    {
        $result = $this->quickUpdateMilestone($params);

        // Only a genuine success (true) should notify and report success.
        // quickUpdateMilestone returns a truthy error array on its failure paths
        // (headline missing, denied/failed project move); those must not be read
        // as a successful edit. Return false so the caller surfaces the
        // save-error notification instead of a false success. (review)
        if ($result !== true) {
            return false;
        }

        // Notify the saved milestone's project (after a move, the new one), not the session's: the
        // milestone can be edited in a window on top of another project's page. If it can't be
        // read back (deleted meanwhile), nobody is notified rather than the wrong team.
        $savedMilestone = $this->ticketRepository->getTicket((int) $params['id']);
        if (! $savedMilestone instanceof TicketModel || empty($savedMilestone->projectId)) {
            return $result;
        }

        $subject = $this->language->__('email_notifications.milestone_update_subject');
        $actualLink = BASE_URL.'#/tickets/editMilestone/'.(int) $params['id'];
        $message = sprintf($this->language->__('email_notifications.milestone_update_message'), session('userdata.name'));

        $notification = app()->make(NotificationModel::class);
        $notification->url = [
            'url' => $actualLink,
            'text' => $this->language->__('email_notifications.milestone_update_cta'),
        ];
        $notification->entity = $params;
        $notification->module = 'tickets';
        $notification->action = 'updated';
        $notification->projectId = (int) $savedMilestone->projectId;
        $notification->subject = $subject;
        $notification->authorId = session('userdata.id');
        $notification->message = $message;

        $this->projectService->notifyProjectUsers($notification);

        return $result;
    }

    /**
     * Creates a milestone from the milestone dialog and, on success, fires the
     * milestone-created notification to project users. Wraps
     * quickAddMilestone() so existing non-dialog callers keep their current
     * (notification-free) behavior.
     *
     * @param  array  $params  Milestone fields including 'headline'.
     * @return array|bool|int The new milestone id on success, otherwise the quickAddMilestone result.
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::CREATE, entityScoped: true)]
    public function createMilestoneFromDialog(array $params): array|bool|int
    {
        $result = $this->quickAddMilestone($params);

        if (! is_numeric($result)) {
            return $result;
        }

        $params['id'] = $result;

        $subject = $this->language->__('email_notifications.milestone_created_subject');
        $actualLink = BASE_URL.'#/tickets/editMilestone/'.$result;
        $message = sprintf($this->language->__('email_notifications.milestone_created_message'), session('userdata.name'));

        $notification = app()->make(NotificationModel::class);
        $notification->url = [
            'url' => $actualLink,
            'text' => $this->language->__('email_notifications.milestone_created_cta'),
        ];
        $notification->entity = $params;
        $notification->module = 'tickets';
        $notification->action = 'created';
        // The project picked in the window, which is where quickAddMilestone() put it. It can be
        // another one than the session's.
        $notification->projectId = (int) ($params['projectId'] ?? session('currentProject'));
        $notification->subject = $subject;
        $notification->authorId = session('userdata.id');
        $notification->message = $message;

        $this->projectService->notifyProjectUsers($notification);

        return $result;
    }

    /**
     * Resolves a client's display name by id. Returns an empty string when no
     * id is given or the client cannot be found.
     *
     * @param  int  $clientId  The client id (0 means "no client").
     * @return string The client name, or an empty string.
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::VIEW)]
    public function getClientNameById(int $clientId): string
    {
        if ($clientId <= 0) {
            return '';
        }

        $client = $this->clientService->get($clientId);

        if (is_array($client) && count($client) > 0 && isset($client['name'])) {
            return $client['name'];
        }

        return '';
    }

    /**
     * Normalizes roadmap/milestone-table request params: defaults the type to
     * "milestone" and, when tasks should be shown, clears the type and
     * exclude-type filters so tasks are included alongside milestones.
     *
     * @param  array  $params  The incoming request params.
     * @return array The normalized params.
     */
    public function normalizeRoadmapParams(array $params): array
    {
        if (isset($params['type']) === false) {
            $params['type'] = 'milestone';
        }

        if (isset($params['showTasks'])) {
            $params['type'] = '';
            $params['excludeType'] = '';
        }

        return $params;
    }

    /**
     * Builds the milestone-overview search criteria. Identical to
     * prepareTicketSearchArray() but applies the overview-only business rule
     * of defaulting the status filter to "not_done" when none is selected, to
     * reduce load and keep the table readable.
     *
     * @param  array  $params  The incoming request params.
     * @return array The search criteria with the overview status default applied.
     */
    public function getMilestonesOverviewSearchCriteria(array $params): array
    {
        $searchCriteria = $this->prepareTicketSearchArray($params);

        if ($searchCriteria['status'] == '') {
            $searchCriteria['status'] = 'not_done';
        }

        return $searchCriteria;
    }

    /**
     * The project a quick-add form was rendered for. The board and list pages send it with the
     * form, because another tab may have switched the session's project since the page loaded.
     * A form without it (a page cached from before) falls back to the session's project.
     * quickAddTicket() still checks create rights on whichever project this returns.
     *
     * @param  mixed  $postedProjectId  The form's projectId field, or null when it is missing.
     */
    public function quickAddProjectId(mixed $postedProjectId): ?int
    {
        $projectId = filter_var($postedProjectId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($projectId !== false) {
            return $projectId;
        }

        $sessionProjectId = session('currentProject');

        return $sessionProjectId === null ? null : (int) $sessionProjectId;
    }

    /**
     * Where the board or list goes after a quick add: the same page, for the project the to-do
     * was added to. When that isn't the session's project (another tab switched it), the page
     * gets ?projectId= so the reload opens that project, like any project link, and the new
     * to-do is on screen. The view's other query parameters (filters, grouping) are kept.
     * Opening a project clears the sprint the session remembers, so the form's sprint goes in
     * the URL too (unless the URL already names one), and the view stays on that sprint.
     * A project the person can't see is never put in the URL.
     *
     * @param  string  $pageUrl  The page the form was sent from, with its query string.
     * @param  int|null  $projectId  The project the form saved to.
     * @param  mixed  $sprint  The form's sprint field: the sprint the view showed, or empty for none.
     */
    public function quickAddReturnUrl(string $pageUrl, ?int $projectId, mixed $sprint = null): string
    {
        if ($projectId === null || $projectId <= 0 || $projectId === (int) session('currentProject')) {
            return $pageUrl;
        }

        if (! $this->can(TicketsPermissions::VIEW, $projectId)) {
            return $pageUrl;
        }

        [$path, $queryString] = array_pad(explode('?', $pageUrl, 2), 2, '');
        parse_str($queryString, $query);
        if (! isset($query['sprint']) && is_scalar($sprint) && (string) $sprint !== '') {
            $query['sprint'] = (string) $sprint;
        }
        $query['projectId'] = $projectId;

        return $path.'?'.http_build_query($query);
    }

    /**
     * Handles the Kanban quick-add flow: maps the active swimlane context onto
     * the new task (priority, story points, milestone, editor, sprint, type or
     * a due-date bucket), creates the task, and manages the
     * stay-open/error reopen flash state. Returns a normalized result so the
     * controller only has to set the notification and redirect.
     *
     * @param  array  $formParams  Base quick-add fields (headline, status, milestone, sprint, projectId, editorId).
     * @param  string|null  $swimlane  The swimlane value the task was added under.
     * @param  string|null  $groupBy  The active Kanban grouping field.
     * @param  bool  $stayOpen  Whether the quick-add form should stay open after a successful add.
     * @return array{success: bool, headline: string, status: mixed, message: string} Normalized result for the controller.
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::CREATE, entityScoped: true)]
    public function quickAddTicketFromKanban(array $formParams, ?string $swimlane, ?string $groupBy, bool $stayOpen = false): array
    {
        if ($swimlane !== null && $swimlane !== '' && ! empty($groupBy)) {
            // Map groupBy field to the parameter name expected by quickAddTicket()
            $fieldMapping = [
                'priority' => 'priority',
                'storypoints' => 'storypoints',
                'effort' => 'storypoints',
                'milestoneid' => 'milestone',
                'editorId' => 'editorId',
                'sprint' => 'sprint',
                'type' => 'type',
            ];

            if (isset($fieldMapping[$groupBy])) {
                $formParams[$fieldMapping[$groupBy]] = $swimlane;
            } elseif ($groupBy === 'dueDate') {
                // Map due date bucket names to actual dates
                $now = dtHelper()->userNow();
                $dueDateMapping = [
                    'overdue' => $now->formatDateForUser(),
                    'due-this-week' => $now->endOfWeek(CarbonImmutable::FRIDAY)->formatDateForUser(),
                    'due-next-week' => $now->addWeek()->endOfWeek(CarbonImmutable::FRIDAY)->formatDateForUser(),
                    'due-later' => $now->addWeeks(2)->formatDateForUser(),
                ];

                if (isset($dueDateMapping[$swimlane])) {
                    $formParams['dateToFinish'] = $dueDateMapping[$swimlane];
                }
            }
        }

        try {
            $result = $this->quickAddTicket($formParams);
        } catch (ValidationException $e) {
            // e.g. adding to the swimlane of someone who has since left the project team
            $result = ['status' => 'error', 'message' => $e->getClientMessage()];
        }

        if (is_array($result) && isset($result['status']) && $result['status'] === 'error') {
            session()->flash('quickadd_reopen', [
                'status' => $formParams['status'],
                'swimlane' => $swimlane,
                'headline' => $formParams['headline'],
                'error' => $result['message'],
            ]);

            return [
                'success' => false,
                'headline' => $formParams['headline'],
                'status' => $formParams['status'],
                'message' => $result['message'],
            ];
        }

        if ($stayOpen) {
            session()->flash('quickadd_reopen', [
                'status' => $formParams['status'],
                'swimlane' => $swimlane,
                'headline' => '',
            ]);
        }

        return [
            'success' => true,
            'headline' => $formParams['headline'],
            'status' => $formParams['status'],
            'message' => '',
        ];
    }

    /**
     * Quick-add a task from the program (cross-project) kanban.
     *
     * The board columns are semantic status types, so the status is resolved to a real
     * status key in the explicitly chosen child project (a task belongs to exactly one
     * project). Authorization (create in that project) is enforced by quickAddTicket().
     *
     * @api
     */
    public function quickAddProgramTicket(array $formParams, ?string $swimlane, ?string $groupBy, bool $stayOpen, int $projectId, string $statusType): array
    {
        // Resolve the column's status type to a real key in the chosen project. May be null when
        // the type can't be resolved — leave it null so quickAddTicket() applies its OWN safe
        // project-NEW-status default (the single source of truth) rather than a hardcoded key.
        $statusKey = $this->resolveProjectStatusKeyForType($projectId, $statusType)
            ?? $this->resolveProjectStatusKeyForType($projectId, 'NEW');

        $formParams['projectId'] = $projectId;
        $formParams['status'] = $statusKey;
        // The program boards send the milestone filter, which can hold several IDs.
        $formParams['milestone'] = self::milestoneFromQuickAddFilter($formParams['milestone'] ?? '');

        // groupBy 'project' has no per-ticket field to set (the project is the picker choice),
        // so the swimlane value is ignored for it by quickAddTicketFromKanban's field mapping.
        return $this->quickAddTicketFromKanban($formParams, $swimlane, $groupBy, $stayOpen);
    }

    /**
     * Create a subtask under a parent ticket, or update one of the parent's existing subtasks.
     *
     * The parent is always reloaded server-side by id (a caller-supplied object/array is never
     * trusted for its projectId), and authorization runs against the parent's REAL project:
     * tickets.create for a new subtask, tickets.edit for an update. An update additionally
     * requires that the target really is a subtask of that parent in the same project, so a
     * caller cannot overwrite an arbitrary ticket by id or move it into another project.
     * Creating goes through addSubtask().
     *
     * @param  mixed  $values  Subtask fields (headline, status, ...); `subtaskId` selects an update. Any non-array is rejected.
     * @param  TicketModel|array|int|string|false|null  $parentTicket  The parent ticket (or its id).
     * @return bool True on success, false when the parent/subtask cannot be resolved or the write fails.
     *
     * @throws AuthorizationException When the caller may not create/edit in the parent's project.
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::CREATE, entityScoped: true)]
    public function upsertSubtask($values, $parentTicket): bool
    {
        if (! is_array($values)) {
            return false;
        }

        $parentTicketId = $this->resolveTicketId($parentTicket);
        if ($parentTicketId === null) {
            return false;
        }

        $subtaskId = $values['subtaskId'] ?? 'new';
        if ($subtaskId === 'new' || $subtaskId === '') {
            // The form shows its "couldn't save" message instead of creating a nameless subtask.
            if (! is_string($values['headline'] ?? null) || trim($values['headline']) === '') {
                return false;
            }

            return $this->addSubtask($parentTicketId, $values) !== false;
        }

        // Reload the parent so its project comes from the database, never from the caller.
        $parentTicket = $this->ticketRepository->getTicket($parentTicketId);
        if (! $parentTicket || empty($parentTicket->projectId)) {
            return false;
        }

        $parentProjectId = (int) $parentTicket->projectId;

        $subtaskId = $this->resolveTicketId($subtaskId);
        if ($subtaskId === null) {
            return false;
        }

        $this->authorize(TicketsPermissions::EDIT, $parentProjectId);

        // Only an existing subtask of THIS parent, in the parent's project, may be overwritten.
        $existingSubtask = $this->ticketRepository->getTicket($subtaskId);
        $isChildOfParent = $existingSubtask
            && (int) $existingSubtask->dependingTicketId === $parentTicketId
            && (int) $existingSubtask->projectId === $parentProjectId;

        if (! $isChildOfParent) {
            return false;
        }

        $submittedValues = $values;
        $values = $this->subtaskRow($values, $parentTicket, isNew: false);

        // An omitted/empty status keeps the stored one (it used to be written as null/'' = Done) (#3702).
        if ($values['status'] === null) {
            unset($submittedValues['status']);
        }

        $values = $this->prepareTicketDates($values);

        // Updating an existing subtask only changes the fields the caller sent (#3701). The
        // parent link, project and subtask type are always set from the parent, never preserved.
        if ($existingSubtask instanceof TicketModel) {
            unset($submittedValues['sprint']);
            $forcedFields = ['type' => true, 'projectId' => true, 'dependingTicketId' => true];
            $values = $this->keepStoredValuesForOmittedFields($values, $submittedValues + $forcedFields, $existingSubtask);
        }

        if (! $this->ticketRepository->updateTicket($values, $subtaskId)) {
            return false;
        }

        TicketUpdated::dispatch(ticketId: (int) $subtaskId, legacyHook: __FUNCTION__);

        if ($existingSubtask instanceof TicketModel) {
            $this->dispatchTicketChangeEvents((int) $subtaskId, $existingSubtask, $values);
        }

        if (array_key_exists('status', $submittedValues) && $existingSubtask instanceof TicketModel) {
            $this->dispatchTicketCompletedOnTransition(
                (int) $subtaskId,
                $existingSubtask->status,
                $parentProjectId,
                $values['status'],
                $parentProjectId,
                $existingSubtask
            );
        }

        SubtasksUpdated::dispatch(parentTicketId: $parentTicketId);

        return true;
    }

    /**
     * Adds a subtask under a to-do and returns its id. The one way subtasks are created: the
     * subtask form, the dashboard, the mobile app (all through upsertSubtask()), JSON-RPC and the
     * MCP tools.
     *
     * The parent is reloaded by id and the subtask goes in the parent's project, sprint and
     * milestone; tickets.create is checked against that project. It's assigned to the person
     * adding it unless editorId names someone on the project team (0: nobody). Status defaults to
     * the project's NEW status.
     *
     * @param  int  $parentTicketId  The parent to-do.
     * @param  array<string, mixed>  $values  headline (required), description, status, editorId, dateToFinish,
     *                                        editFrom, editTo, priority, storypoints, planHours, hourRemaining, and
     *                                        origin (for analytics, e.g. "mcp"; defaults to "subtask").
     * @return int|false The new subtask's id, or false when the parent can't be found or the write fails.
     *
     * @throws AuthorizationException When the caller may not create in the parent's project.
     * @throws AssigneeCannotSeeProjectException When editorId isn't on the project team.
     * @throws ValidationException When the headline is missing, editorId isn't a user id, or the parent is in a strategy or program (#4015).
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::CREATE, entityScoped: true)]
    public function addSubtask(int $parentTicketId, array $values): int|false
    {
        $parentTicket = $this->ticketRepository->getTicket($parentTicketId);
        if (! $parentTicket || empty($parentTicket->projectId)) {
            return false;
        }

        $parentProjectId = (int) $parentTicket->projectId;
        $this->authorize(TicketsPermissions::CREATE, $parentProjectId);
        $this->assertProjectCanHoldTodos($parentProjectId);

        if (! is_string($values['headline'] ?? null) || trim($values['headline']) === '') {
            $message = 'A subtask needs a headline.';

            throw new ValidationException(['headline' => [$message]], $message);
        }

        $row = $this->subtaskRow($values, $parentTicket, isNew: true);

        // Left out, the subtask is the caller's. Given, it's checked as in quick add: malformed ids
        // (1.5, true, "01") are refused, 0 means nobody, anyone else must be on the team.
        $rawEditorId = $values['editorId'] ?? null;
        if ($rawEditorId !== null && $rawEditorId !== '') {
            $editorId = $this->userIdOrFail('editorId', $rawEditorId);
            if ($editorId > 0 && $editorId !== (int) session('userdata.id')) {
                $this->assertAssigneesCanSeeProject($parentProjectId, $editorId, []);
            }
            $row['editorId'] = $editorId;
        }

        $row['status'] ??= $this->defaultNewStatus($parentProjectId);
        $row = $this->prepareTicketDates($row);

        $origin = $this->resolveTicketOrigin($values['origin'] ?? null, 'subtask');
        $newSubtaskId = $this->ticketRepository->addTicket($row, $this->isFinishedNow($row, $origin));
        if (! $newSubtaskId) {
            return false;
        }

        // Legacy listeners know this event under upsertSubtask, where subtasks used to be created.
        $this->dispatchTicketCreated($newSubtaskId, $row, $origin, 'upsertSubtask');

        SubtasksUpdated::dispatch(parentTicketId: $parentTicketId);

        return (int) $newSubtaskId;
    }

    /**
     * The zp_tickets row for a subtask of $parentTicket, from the caller's values. Project, parent
     * link, type and milestone always come from the parent; a new subtask also takes its sprint.
     * Status is null when none (or an unknown one, on update) was given.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function subtaskRow(array $values, TicketModel $parentTicket, bool $isNew): array
    {
        return [
            'headline' => $values['headline'] ?? '',
            'type' => 'subtask',
            // Plain text from JSON-RPC or MCP keeps its line breaks, as in quick add; HTML is kept.
            'description' => Str::textToHtml($values['description'] ?? ''),
            'projectId' => $parentTicket->projectId,
            'editorId' => session('userdata.id'),
            'userId' => session('userdata.id'),
            'date' => $this->dateTimeHelper->userNow()->formatDateTimeForDb(),
            'dateToFinish' => $values['dateToFinish'] ?? '',
            'priority' => $values['priority'] ?? 3,
            'status' => $this->resolveStatusInput($values['status'] ?? null, (int) $parentTicket->projectId, fallBackOnUnknownId: $isNew),
            'storypoints' => $values['storypoints'] ?? '',
            'hourRemaining' => $values['hourRemaining'] ?? 0,
            'planHours' => $values['planHours'] ?? 0,
            // A new subtask lives in its parent's sprint (#2078); updates keep the stored sprint.
            'sprint' => $isNew ? ($parentTicket->sprint ?? '') : '',
            'acceptanceCriteria' => '',
            'tags' => '',
            'editFrom' => $values['editFrom'] ?? '',
            'editTo' => $values['editTo'] ?? '',
            'dependingTicketId' => $parentTicket->id,
            'milestoneid' => $parentTicket->milestoneid,
        ];
    }

    /**
     * Resolve a caller-supplied ticket reference (model, array, or scalar id) to a positive int.
     *
     * Strict on purpose — the result keys authorization lookups, so arrays nested in params,
     * non-numeric strings and non-positive values are rejected instead of being cast.
     *
     * @param  mixed  $ticket  A TicketModel, an array/object carrying `id`, or a scalar id.
     * @return int|null The ticket id, or null when it does not name a ticket.
     */
    private function resolveTicketId(mixed $ticket): ?int
    {
        if ($ticket instanceof TicketModel) {
            $ticket = $ticket->id;
        } elseif (is_array($ticket)) {
            $ticket = $ticket['id'] ?? null;
        } elseif (is_object($ticket)) {
            $ticket = $ticket->id ?? null;
        }

        if (! is_int($ticket) && ! is_string($ticket)) {
            return null;
        }

        $id = filter_var($ticket, FILTER_VALIDATE_INT);

        return ($id !== false && $id > 0) ? $id : null;
    }

    /**
     * Authorized JSON-RPC entry point for Gantt re-sorting of tickets/milestones.
     *
     * Enforces editor+ and per-ticket project access (the RPC endpoint has no
     * controller-level gate), then delegates to the internal updateTicketSorting().
     *
     * @param  array  $params  Array of ticketId => sortPosition from Gantt drag-drop
     * @return bool True on success (false only if the underlying write fails)
     *
     * @throws AuthorizationException If the caller is not an editor, or is not assigned to a referenced task's project
     * @throws NotFoundException If a referenced task does not exist
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::EDIT, entityScoped: true)]
    public function sortTickets(array $params): bool
    {
        // Authorize tickets.edit against EACH ticket's real project (the project-scoped role, not
        // the session role), so a mixed batch cannot smuggle in tickets the caller may only view.
        foreach (array_keys($params) as $ticketId) {
            $ticket = $this->getTicket((int) $ticketId);
            if (! $ticket) {
                throw new NotFoundException('A task referenced in the sort order could not be found.');
            }

            $this->authorize(TicketsPermissions::EDIT, (int) $ticket->projectId);
        }

        return $this->updateTicketSorting($params);
    }

    /**
     * Update ticket sorting with hierarchical cascade for milestone children
     *
     * When milestones are reordered, this method ensures all child tasks
     * maintain their hierarchical relationship with their parent milestone.
     * Uses a hierarchical sortindex scheme where:
     * - Milestones: position * 100 (100, 200, 300, ...)
     * - Tasks under milestone: milestoneSort + offset (101, 102, 103, ...)
     *
     * @param  array  $params  Array of ticketId => sortPosition from Gantt drag-drop
     * @return bool True on success, false on failure
     *
     * @internal Authorize via sortTickets() for JSON-RPC callers; safe for internal service use.
     */
    public function updateTicketSorting($params): bool
    {
        if (empty($params)) {
            return true;
        }

        $allUpdates = [];

        // Fetch all tickets to determine types and relationships
        $ticketIds = array_keys($params);
        $tickets = [];

        foreach ($ticketIds as $ticketId) {
            $ticket = $this->getTicket($ticketId);
            if ($ticket) {
                $tickets[$ticketId] = [
                    'id' => $ticket->id,
                    'type' => $ticket->type,
                    'milestoneid' => $ticket->milestoneid,
                    'projectId' => $ticket->projectId,
                ];
            }
        }

        // Separate TOP-LEVEL milestones from other tickets
        // Top-level milestones have no milestoneid (or milestoneid = 0/null)
        $topLevelMilestones = [];
        $otherTickets = [];

        foreach ($tickets as $ticketId => $ticket) {
            if ($ticket['type'] === 'milestone' && empty($ticket['milestoneid'])) {
                $topLevelMilestones[$ticketId] = $ticket;
            } else {
                $otherTickets[$ticketId] = $ticket;
            }
        }

        // Process top-level milestones with hierarchical structure
        foreach ($topLevelMilestones as $ticketId => $milestone) {
            $position = $params[$ticketId];

            // Calculate base sortindex for milestone (position * 100)
            $baseSortIndex = $position * 100;
            $allUpdates[$ticketId] = $baseSortIndex;

            // Get all children for this milestone
            $children = $this->getTicketChildren($ticketId, $milestone['projectId']);

            if ($children !== []) {
                // Calculate hierarchical sortindex for all descendants
                $childOffset = 1;
                $childUpdates = $this->calculateHierarchicalSortIndex($children, $baseSortIndex, $childOffset);
                // array_merge reindexes numeric keys, use + to preserve keys
                foreach ($childUpdates as $childId => $childSort) {
                    $allUpdates[$childId] = $childSort;
                }
            }
        }

        // Process other tickets (non-top-level-milestones that were dragged)
        // This includes sub-milestones and regular tasks
        foreach ($otherTickets as $ticketId => $ticket) {
            $position = $params[$ticketId];

            // If this ticket belongs to a top-level milestone that was also updated,
            // skip it (already handled above with hierarchical sorting)
            if (! empty($ticket['milestoneid']) && isset($topLevelMilestones[$ticket['milestoneid']])) {
                continue;
            }

            // For orphan tickets or tickets whose parent wasn't moved,
            // assign sortindex based on position
            // Use position * 100 to maintain spacing
            $allUpdates[$ticketId] = $position * 100;
        }

        // Bulk update all sortindex values in a single transaction
        $result = $this->ticketRepository->bulkUpdateSortIndex($allUpdates);

        if ($result) {
            TicketUpdated::dispatch(legacyHook: __FUNCTION__);
        }

        return $result;
    }

    /**
     * Applies a kanban drag: sets the status of the posted cards and their manual kanban order.
     *
     * @param  mixed  $params  statusKey => serialized card list ("ticket[]=1&ticket[]=2"); anything
     *                         but an array (e.g. a malformed RPC call) is rejected.
     * @param  string|null  $handler  The dragged card (ticket_ID). Only it is changed: it takes the
     *                                posted status and the place between the cards around it.
     * @param  bool  $preserveSortIndex  True when the board is sorted by a field rather than the
     *                                   manual order: statuses change but kanbanSortIndex is kept.
     *
     * @throws BindingResolutionException
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::EDIT, entityScoped: true)]
    public function updateTicketStatusAndSorting($params, $handler = null, bool $preserveSortIndex = false): bool
    {
        if (! is_array($params)) {
            return false;
        }

        // Collect all ticket IDs from the request to validate project access for each one.
        // This prevents smuggling cross-project ticket IDs in a mixed batch.
        $allTicketIds = [];

        // When the dragged card is known, it is the only one that is read and written (see below).
        $draggedTicketId = $handler ? (int) substr($handler, 7) : null;

        if ($draggedTicketId !== null) {
            $allTicketIds[] = $draggedTicketId;
        }

        foreach ($draggedTicketId === null ? $params : [] as $status => $ticketList) {
            if (is_numeric($status) && ! empty($ticketList)) {
                $tickets = explode('&', $ticketList);
                foreach ($tickets as $ticketString) {
                    $id = substr($ticketString, 9);
                    if (! empty($id)) {
                        $allTicketIds[] = $id;
                    }
                }
            }
        }

        // Verify tickets.edit in the real project of every ticket in the batch (project-scoped
        // role + membership via the permission engine — not the session role).
        $checkedProjects = [];
        // Statuses (and projects) before the write, so only real status changes can stop a timer
        // or report a completion below.
        $previousStatusByTicket = [];
        $projectIdByTicket = [];
        $ticketsBefore = [];
        foreach ($allTicketIds as $ticketId) {
            $ticket = $this->getTicket($ticketId);
            if (! $ticket) {
                return false;
            }

            $previousStatusByTicket[(int) $ticketId] = $ticket->status === null ? null : (string) $ticket->status;

            $projectId = (int) $ticket->projectId;
            $projectIdByTicket[(int) $ticketId] = $projectId;
            $ticketsBefore[(int) $ticketId] = $ticket;
            // Cache per-project decisions to avoid redundant lookups
            $checkedProjects[$projectId] ??= $this->can(TicketsPermissions::EDIT, $projectId);

            if (! $checkedProjects[$projectId]) {
                return false;
            }
        }

        $newStatusByTicket = [];

        // The kanban posts the cards on the page, which can be stale and is often not the whole
        // column: a long column loads in parts, and a filter or a lane hides the rest. So only the
        // dragged card changes (#3099), and it takes the place between the cards around it; every
        // other card keeps its status and its order. RPC callers without a handler keep full control.

        // Jquery sortable serializes the array for kanban in format
        // statusKey: ticket[]=X&ticket[]=X2...,
        // statusKey2: ticket[]=X&ticket[]=X2...,
        // This represents status & kanban sorting
        foreach ($params as $status => $ticketList) {
            if (is_numeric($status) && ! empty($ticketList)) {
                $tickets = explode('&', $ticketList);

                foreach ($tickets as $key => $ticketString) {
                    $id = substr($ticketString, 9);

                    $previousStatus = $previousStatusByTicket[(int) $id] ?? null;
                    $statusChanged = $previousStatus !== (string) $status;

                    if ($draggedTicketId !== null && (int) $id !== $draggedTicketId) {
                        continue;
                    }

                    // A board sorted by a field (not manual order) shows cards in that order, so the
                    // on-screen position must not overwrite the manual kanbanSortIndex (#1536).
                    $kanbanSortIndex = match (true) {
                        $preserveSortIndex => -1,
                        $draggedTicketId === null => $key * 100,
                        default => $this->ticketRepository->makeRoomInKanbanColumn(
                            $draggedTicketId,
                            $projectIdByTicket[$draggedTicketId],
                            (int) $status,
                            array_map(fn (string $card): int => (int) substr($card, 9), array_slice($tickets, 0, $key)),
                            array_map(fn (string $card): int => (int) substr($card, 9), array_slice($tickets, $key + 1)),
                        ),
                    };

                    if ($this->ticketRepository->updateTicketStatus($id, $status, $kanbanSortIndex, $handler) === false) {
                        // Earlier tickets in the batch were already written (the repository
                        // also reports false for "0 rows changed"), so their timers must still stop.
                        $this->dispatchTicketCompletedForStatusChanges($newStatusByTicket, $previousStatusByTicket, $projectIdByTicket, $ticketsBefore);
                        $this->stopTimerForTicketsMarkedDone($newStatusByTicket);

                        return false;
                    }

                    // Every ticket of the swimlane is re-posted with its column's status; only
                    // tickets whose status actually changed count, so a timer on a ticket that
                    // was already Done is not stopped by dragging some other card.
                    if ($statusChanged) {
                        $newStatusByTicket[(int) $id] = $status;
                    }
                }
            }
        }

        // Any ticket in the batch may have changed status, not only the dragged one ($handler is
        // optional for RPC callers). The user has at most one running timer, so look it up once.
        $this->dispatchTicketCompletedForStatusChanges($newStatusByTicket, $previousStatusByTicket, $projectIdByTicket, $ticketsBefore);
        $this->stopTimerForTicketsMarkedDone($newStatusByTicket);

        if ($handler) {
            // Assumes format ticket_ID
            $id = substr($handler, 7);

            $ticket = $this->getTicket($id);

            if ($ticket) {
                $subject = sprintf($this->language->__('email_notifications.todo_update_subject'), $id, strip_tags($ticket->headline));
                $actual_link = BASE_URL.'/dashboard/home#/tickets/showTicket/'.$id;
                // Only a card whose column changed says where it went; a re-sort keeps the generic line.
                $updateLine = fn (bool $forPush): string => $this->ticketUpdateMessage(
                    (string) $ticket->headline,
                    (int) $ticket->projectId,
                    $previousStatusByTicket[(int) $id] ?? null,
                    $newStatusByTicket[(int) $id] ?? null,
                    forPush: $forPush,
                );
                $message = $updateLine(false);

                $notification = app()->make(NotificationModel::class);
                $notification->url = [
                    'url' => $actual_link,
                    'text' => $this->language->__('email_notifications.todo_update_cta'),
                ];
                $notification->entity = $ticket;
                $notification->module = 'tickets';
                $notification->action = 'status_changed';
                $notification->projectId = $ticket->projectId ?? session('currentProject') ?? -1;
                $notification->subject = $subject;
                $notification->authorId = session('userdata.id') ?? -1;
                $notification->message = $message;
                $notification->pushBody = $updateLine(true);

                $this->projectService->notifyProjectUsers($notification);
            }
        }

        TicketUpdated::dispatch(ticketId: $draggedTicketId ?: null, legacyHook: __FUNCTION__);

        return true;
    }

    // Delete
    /**
     * Deletes a to-do (a milestone goes through deleteMilestone()). Needs delete rights in its
     * project. A to-do with logged time isn't deleted: its time entries would lose their to-do.
     *
     * @param  mixed  $id  The To-Do to delete.
     * @param  bool  $deleteSubtasks  Also delete the To-Do's subtasks (and their subtasks). Nothing is deleted
     *                                unless the user may delete every one of them and none has logged time.
     * @return bool|string[] True when deleted; otherwise false, or ['msg' => language key, 'type' => 'error']
     *                       when it can't be found, has time logged, or a subtask can't be deleted.
     *
     * @throws BindingResolutionException
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::DELETE, entityScoped: true)]
    public function delete($id, bool $deleteSubtasks = false): array|bool
    {

        $ticket = $this->getTicket($id);

        if (! $ticket) {
            return ['msg' => 'notifications.ticket_delete_error', 'type' => 'error'];
        }

        // Milestones carry goal tracked_by edges (and child-ticket links) that
        // only deleteMilestone() cascades — deleting one through the generic
        // path would strand orphaned edges. Route by actual type, not by which
        // entry point the caller happened to use.
        if (($ticket->type ?? '') === 'milestone') {
            return $this->deleteMilestone($id);
        }

        // Editor+ in the ticket's project AND access to it (was access-only, no role gate).
        $this->authorize(TicketsPermissions::DELETE, (int) $ticket->projectId);

        $subtasks = $deleteSubtasks ? $this->getSubtasksDeepestFirst((int) $id) : [];
        $ticketIds = [(int) $id, ...array_map(fn (array $subtask): int => (int) $subtask['id'], $subtasks)];
        $deleted = [];

        $result = $this->ticketRepository->withLockedTickets($ticketIds, function () use ($id, $ticket, $subtasks, &$deleted): array|bool {
            $refusal = $this->deleteRefusal((int) $id, (int) $ticket->projectId);
            if ($refusal !== null) {
                return ['msg' => $refusal, 'type' => 'error'];
            }

            foreach ($subtasks as $subtask) {
                if ($this->deleteRefusal((int) $subtask['id'], (int) $subtask['projectId']) !== null) {
                    return ['msg' => 'notifications.ticket_delete_subtasks_error', 'type' => 'error'];
                }
            }

            foreach ($subtasks as $subtask) {
                if ($this->ticketRepository->delticket($subtask['id'])) {
                    $deleted[] = (int) $subtask['id'];
                }
            }

            return $this->ticketRepository->delticket($id);
        });

        foreach ($deleted as $subtaskId) {
            TicketDeleted::dispatch(ticketId: $subtaskId, legacyHook: __FUNCTION__);
        }

        if ($result === true) {
            TicketDeleted::dispatch(ticketId: (int) $id, legacyHook: __FUNCTION__);
            $this->dispatchSubtasksUpdatedForParents($ticket->dependingTicketId ?? 0);
        }

        return $result ?? ['msg' => 'notifications.ticket_delete_error', 'type' => 'error'];
    }

    /**
     * Number of subtasks a To-Do has, counting the subtasks of subtasks. The delete dialog offers to
     * delete them together with the To-Do when there are any.
     *
     * @param  int  $ticketId  The parent To-Do.
     */
    public function countSubtasks(int $ticketId): int
    {
        return count($this->getSubtasksDeepestFirst($ticketId));
    }

    /**
     * Collects the subtasks of a To-Do, children before their parents, so they can be deleted in
     * that order. Milestones are not subtasks and are skipped.
     *
     * @param  int  $ticketId  The parent To-Do.
     * @param  array<int, bool>  $visited  Ids already collected, guards against circular parent links.
     * @return array<int, array<string, mixed>> Ticket rows.
     */
    private function getSubtasksDeepestFirst(int $ticketId, array &$visited = []): array
    {
        $visited[$ticketId] = true;
        $subtasks = [];

        foreach ($this->ticketRepository->getSubtasksByParent($ticketId) as $child) {
            $childId = (int) $child['id'];

            if (isset($visited[$childId]) || ($child['type'] ?? '') === 'milestone') {
                continue;
            }

            $subtasks = array_merge($subtasks, $this->getSubtasksDeepestFirst($childId, $visited), [$child]);
        }

        return $subtasks;
    }

    /**
     * Whether the delete screen may offer to delete a to-do. Uses the same check as delete().
     *
     * @param  int|string  $id  To-do id.
     * @return bool True when it can be deleted.
     *
     * @throws \Exception With the reason to show when it can't be found or can't be deleted.
     */
    public function canDelete($id): bool
    {
        $ticket = $this->getTicket($id);

        if (empty($ticket)) {
            throw new \Exception($this->language->__('label.ticketNotFound'));
        }

        $refusal = $this->deleteRefusal((int) $id, (int) $ticket->projectId);
        if ($refusal !== null) {
            throw new \Exception($this->language->__($refusal));
        }

        return true;
    }

    /**
     * Why the caller can't delete a to-do, or null when they can: they need delete rights in its
     * project, and a to-do with logged time stays (its time entries would lose their to-do). The
     * one decision behind delete() and canDelete(), and for anything that deletes several to-dos.
     *
     * @param  int  $ticketId  To-do id.
     * @param  int  $projectId  The to-do's project.
     * @return string|null Language key of the reason, or null when it can be deleted.
     */
    private function deleteRefusal(int $ticketId, int $projectId): ?string
    {
        if (! $this->can(TicketsPermissions::DELETE, $projectId)) {
            return 'notifications.ticket_delete_error';
        }

        if ($this->timesheetsRepo->hasTimeOnTicket($ticketId)) {
            return 'notifications.ticket_delete_has_time';
        }

        return null;
    }

    /**
     * Delete a milestone, its goal links included. An id that isn't a milestone is deleted
     * through delete(), with that method's checks.
     *
     * @param  int|string  $id  Milestone id.
     * @return bool|string[] True when deleted, or a notification array when refused.
     *
     * @throws BindingResolutionException
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::DELETE, entityScoped: true)]
    public function deleteMilestone($id): array|bool
    {

        $ticket = $this->getTicket($id);

        if (! $ticket) {
            return ['msg' => 'notifications.milestone_delete_error', 'type' => 'error'];
        }

        // Not a milestone: delete it as the to-do it is, so its checks (logged time) and its
        // events hold here too. delete() routes milestones back here the same way.
        if (($ticket->type ?? '') !== 'milestone') {
            return $this->delete($id);
        }

        // Editor+ in the milestone's project AND access to it (was access-only, no role gate).
        $this->authorize(TicketsPermissions::DELETE, (int) $ticket->projectId);

        $this->ticketRepository->delMilestone($id);
        // Drop this milestone's tracked_by links from any goals. (Refine: move
        // to a MilestoneDeleted listener per the event-driven pattern.)
        $this->goalcanvasService->detachMilestoneFromGoals((int) $id);
        MilestoneDeleted::dispatch(milestoneId: (int) $id, legacyHook: __FUNCTION__);

        return true;
    }

    /**
     * @return mixed|string
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::VIEW)]
    public function getLastTicketViewUrl(): mixed
    {

        $url = BASE_URL.'/tickets/showKanban';

        if (session()->exists('lastTicketView') && session('lastTicketView') != '') {
            if (session('lastTicketView') === 'kanban' && session()->exists('lastFilterdTicketKanbanView') && session('lastFilterdTicketKanbanView') != '') {
                return session('lastFilterdTicketKanbanView');
            }

            if (session('lastTicketView') === 'table' && session()->exists('lastFilterdTicketTableView') && session('lastFilterdTicketTableView') != '') {
                return session('lastFilterdTicketTableView');
            }

            if (session('lastTicketView') === 'list' && session()->exists('lastFilterdTicketListView') && session('lastFilterdTicketListView') != '') {
                return session('lastFilterdTicketListView');
            }

            return $url;
        } else {
            return $url;
        }
    }

    public function getLastTimelineViewUrl(): mixed
    {

        $url = BASE_URL.'/tickets/roadmap';

        if (session()->exists('lastMilestoneView') && session('lastMilestoneView') != '') {
            if (session('lastMilestoneView') === 'table' && session()->exists('lastFilterdMilestoneTableView') && session('lastFilterdMilestoneTableView') != '') {
                return session('lastFilterdMilestoneTableView');
            }

            if (session('lastMilestoneView') === 'roadmap' && session()->exists('lastFilterdTicketRoadmapView') && session('lastFilterdTicketRoadmapView') != '') {
                return session('lastFilterdTicketRoadmapView');
            }

            if (session('lastMilestoneView') === 'calendar' && session()->exists('lastFilterdTicketCalendarView') && session('lastFilterdTicketCalendarView') != '') {
                return session('lastFilterdTicketCalendarView');
            }

            return $url;
        } else {
            return $url;
        }
    }

    /**
     * @api
     */
    #[RequiresPermission(TicketsPermissions::VIEW)]
    public function getGroupByFieldOptions(): array
    {
        // Alphabetically ordered (except "No Grouping" stays first as default)
        return [
            'all' => [
                'id' => 'all',
                'field' => 'all',
                'class' => '',
                'label' => 'no_group',
            ],
            'dueDate' => [
                'id' => 'dueDate',
                'field' => 'dueDate',
                'class' => '',
                'label' => 'due_date',
            ],
            'effort' => [
                'id' => 'effort',
                'field' => 'storypoints',
                'label' => 'effort',
                'class' => '',
                'function' => 'getEffortLabels',
            ],
            'milestone' => [
                'id' => 'milestone',
                'field' => 'milestoneid',
                'label' => 'milestone',
                'class' => '',
                'function' => null,
            ],
            'parentTask' => [
                'id' => 'parentTask',
                'field' => 'dependingTicketId',
                'label' => 'parent_task',
                'class' => '',
            ],
            'priority' => [
                'id' => 'priority',
                'field' => 'priority',
                'label' => 'priority',
                'class' => '',
                'function' => 'getPriorityLabels',
            ],
            'project' => [
                'id' => 'project',
                'field' => 'projectId',
                'label' => 'project',
                'class' => '',
            ],
            'sprint' => [
                'id' => 'sprint',
                'field' => 'sprint',
                'class' => '',
                'label' => 'sprint',
            ],
            'status' => [
                'id' => 'status',
                'field' => 'status',
                'label' => 'todo_status',
                'class' => '',
                'function' => 'getStatusLabels',
            ],
            'type' => [
                'id' => 'type',
                'field' => 'type',
                'label' => 'type',
                'class' => '',
                'function' => 'getTicketTypes',
            ],
            'user' => [
                'id' => 'user',
                'field' => 'editorId',
                'label' => 'user',
                'class' => '',
                'funtion' => 'buildEditorName',
            ],
        ];
    }

    /**
     * @return array[]
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::VIEW)]
    public function getSortByFieldOptions(): array
    {
        return [
            [
                'id' => 'sortByManualLink',
                'status' => 'manualSort',
                'label' => 'manualSort',
            ],
            [
                'id' => 'sortByTypeLink',
                'status' => 'type',
                'label' => 'type',
            ],
            [
                'id' => 'sortByStatusLink',
                'status' => 'status',
                'label' => 'todo_status',

            ],
            [
                'id' => 'sortByEffortLink',
                'status' => 'effort',
                'label' => 'effort',

            ],
            [
                'id' => 'sortByPriorityLink',
                'status' => 'priority',
                'label' => 'priority',
            ],
            [
                'id' => 'sortByMilestoneLink',
                'status' => 'milestone',
                'label' => 'milestone',
            ],
            [
                'id' => 'sortByUserLink',
                'status' => 'user',
                'label' => 'user',
            ],
            [
                'id' => 'sortBySprintLink',
                'status' => 'sprint',
                'label' => 'sprint',
            ],
            [
                'id' => 'sortByTagsLink',
                'status' => 'tags',
                'label' => 'tags',
            ],
            [
                'id' => 'sortByDueDateLink',
                'status' => 'dateToFinish',
                'label' => 'dueDate',
            ],
        ];
    }

    /**
     * @return array|array[]
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::VIEW)]
    public function getNewFieldOptions(): array
    {
        if (! defined('BASE_URL')) {
            return [];
        }

        return [
            [
                'url' => '#/tickets/newTicket',
                'text' => 'links.add_todo',
                'class' => 'ticketModal',
            ],
            [
                'url' => '#/tickets/editMilestone',
                'text' => 'links.add_milestone',
                'class' => 'milestoneModal',
            ],
        ];
    }

    /**
     * On a view that shows one milestone, "New > Add To-Do" opens with that milestone picked, as quick add
     * already does. Otherwise the new to-do wouldn't show in the view it was added from.
     *
     * @param  array<int, array<string, string>>  $newField  The options of the New menu.
     * @param  mixed  $filter  The view's milestone filter.
     * @return array<int, array<string, string>>
     */
    private static function withMilestoneFilter(array $newField, mixed $filter): array
    {
        $milestoneId = (int) self::milestoneFromQuickAddFilter($filter);

        if ($milestoneId > 0) {
            foreach ($newField as $key => $option) {
                if ($option['url'] === '#/tickets/newTicket') {
                    $newField[$key]['url'] .= '?milestone='.$milestoneId;
                }
            }
        }

        return $newField;
    }

    /**
     * Compute at-a-glance board metrics (total, unassigned, due-this-week, last
     * updated) from an already-fetched grouped ticket set. Working off the rows
     * the board just rendered means the counts reflect the current filters and
     * cost no extra query.
     *
     * @param  array  $groupedTickets  Grouped tickets as returned by getAllGrouped()
     *                                 (each group holds its rows under 'items').
     *
     * @internal Board-header helper only; deliberately NOT @api, so it is not
     *           reachable via JSON-RPC (which would let a caller submit an
     *           arbitrarily large groupedTickets payload).
     */
    public function getBoardSummary(array $groupedTickets): BoardSummary
    {
        $summary = new BoardSummary;

        // Resolve the datetime helper once — it's used per ticket (twice) below,
        // and dtHelper() resolves through the container, so caching it avoids
        // avoidable overhead on large boards.
        $dt = dtHelper();

        // "This week" = today through the end of the current week, compared as
        // calendar dates in the user's timezone (Y-m-d string compare is
        // chronological) so a date-only due date lands in the intended week.
        $userNow = $dt->userNow();
        $weekStartDate = $userNow->format('Y-m-d');
        $weekEndDate = $userNow->endOfWeek()->format('Y-m-d');

        // Parse a DB date to CarbonImmutable, or null if it's unusable.
        // isValidDateString() cheaply filters the common sentinels (empty,
        // 0000-00-00, 1969-12-31); the try/catch then catches a genuinely
        // malformed-but-non-sentinel value so one bad row can't throw and blank
        // the whole board header.
        $safeParse = static function (mixed $value) use ($dt): ?CarbonImmutable {
            if (! $dt->isValidDateString($value !== null ? (string) $value : null)) {
                return null;
            }
            try {
                return $dt->parseDbDateTime((string) $value);
            } catch (\Exception) {
                return null;
            }
        };

        foreach ($groupedTickets as $group) {
            foreach ($group['items'] ?? [] as $ticket) {
                $summary->total++;

                $editorId = is_object($ticket) ? ($ticket->editorId ?? null) : ($ticket['editorId'] ?? null);
                if (empty($editorId)) {
                    $summary->unassigned++;
                }

                $due = is_object($ticket) ? ($ticket->dateToFinish ?? null) : ($ticket['dateToFinish'] ?? null);
                $dueDt = $safeParse($due);
                if ($dueDt !== null) {
                    $dueDate = $dueDt->setToUserTimezone()->format('Y-m-d');
                    if ($dueDate >= $weekStartDate && $dueDate <= $weekEndDate) {
                        $summary->dueThisWeek++;
                    }
                }

                $modified = is_object($ticket) ? ($ticket->modified ?? null) : ($ticket['modified'] ?? null);
                $modifiedDt = $safeParse($modified);
                if ($modifiedDt !== null) {
                    if ($summary->lastUpdated === null || $modifiedDt->greaterThan($summary->lastUpdated)) {
                        $summary->lastUpdated = $modifiedDt;
                    }
                }
            }
        }

        return $summary;
    }

    /**
     * Builds the shared template variables for the project to-do views (kanban, table, list, …).
     *
     * @param  array  $params  Incoming request/search parameters.
     * @param  string  $kanbanSort  Card order (a KanbanViewSettings::SORT_OPTIONS key); defaults to
     *                              the manual kanban order. Unknown values fall back to manual.
     * @param  array  $filterDefaults  The view's own filter defaults, left out of the Filter count
     *                                 (see countSetFilters()).
     */
    public function getTicketTemplateAssignments($params, string $kanbanSort = KanbanViewSettings::DEFAULT_SORT, array $filterDefaults = []): array
    {

        $currentSprint = $this->sprintService->getCurrentSprintId((int) session('currentProject'));

        $searchCriteria = $this->prepareTicketSearchArray($params);
        $searchCriteria['orderBy'] = KanbanViewSettings::repositorySortKey($kanbanSort);

        $allTickets = $this->getAllGrouped($searchCriteria);
        $allTicketStates = $this->getStatusLabels();

        $efforts = $this->getEffortLabels();
        $priorities = $this->getPriorityLabels();
        $types = $this->getTypeFilterOptions($searchCriteria);

        $ticketTypeIcons = $this->getTypeIcons();

        $numOfFilters = $this->countSetFilters($searchCriteria, $filterDefaults);

        $onTheClock = $this->timesheetService->isClocked(session('userdata.id'));

        $sprints = $this->sprintService->getAllSprints(session('currentProject'));
        $futureSprints = $this->sprintService->getAllFutureSprints((int) session('currentProject'));

        $users = $this->projectService->getUsersWithAccessToProject((int) session('currentProject'));

        $milestones = $this->getAllMilestones([
            'sprint' => '',
            'type' => 'milestone',
            'currentProject' => session('currentProject'),
        ]);

        $groupByOptions = $this->getGroupByFieldOptions();
        $newField = self::withMilestoneFilter($this->getNewFieldOptions(), $searchCriteria['milestone'] ?? '');
        $sortOptions = $this->getSortByFieldOptions();

        // The tab links carry every active filter, the view's defaults included: the Calendar tab
        // next to Milestones needs type=milestone even though it isn't counted on the button.
        $searchUrlString = '';
        if ($this->countSetFilters($searchCriteria) > 0 || $searchCriteria['groupBy'] != '') {
            $searchUrlString = '?'.http_build_query($this->getSetFilters($searchCriteria, true));
        }

        $allTickets = $this->enrichGroupedTicketsWithCollaborators($allTickets);
        $allTickets = TicketListFilter::dispatch(tickets: $allTickets, legacyHook: __FUNCTION__);

        return [
            'currentSprint' => session('currentSprint'),
            'searchCriteria' => $searchCriteria,
            'allTickets' => $allTickets,
            'boardSummary' => $this->getBoardSummary($allTickets),
            'allTicketStates' => $allTicketStates,
            'efforts' => $efforts,
            'priorities' => $priorities,
            'types' => $types,
            'ticketTypeIcons' => $ticketTypeIcons,
            'numOfFilters' => $numOfFilters,
            'onTheClock' => $onTheClock,
            'sprints' => $sprints,
            'futureSprints' => $futureSprints,
            'users' => $users,
            'milestones' => $milestones,
            'groupByOptions' => $groupByOptions,
            'newField' => $newField,
            'sortOptions' => $sortOptions,
            'searchParams' => $searchUrlString,
        ];
    }

    /**
     * To-dos of the table by id, with what their rows show (partials/tableRows.blade.php).
     *
     * To-dos in projects the person can't see, or may not view to-dos in, are left out.
     *
     * @param  array<int, int>  $ticketIds
     * @return array<string, mixed>
     *
     * @internal For Hxcontrollers\TableRows.
     */
    public function getTableRowAssignments(array $ticketIds): array
    {
        // Their projects, as far as the person may see them. Named below, so a closed project that is
        // open on the page keeps its rows (a search without a project leaves closed ones out).
        $projectIds = array_unique(array_map(intval(...), array_column(
            $this->ticketRepository->simpleTicketQuery(null, null, ticketIds: $ticketIds) ?: [],
            'projectId'
        )));
        $projectIds = array_values(array_filter($projectIds, fn (int $projectId): bool => $this->can(TicketsPermissions::VIEW, $projectId)));

        $tickets = $projectIds === [] ? [] : ($this->ticketRepository->getAllBySearchCriteria(
            ['ids' => implode(',', $ticketIds), 'projects' => implode(',', $projectIds), 'status' => 'all'],
            includeCounts: false
        ) ?: []);

        // Plugins add to these to-dos as to the ones that came with the page.
        $groups = $this->enrichGroupedTicketsWithCollaborators(['all' => ['items' => $tickets]]);
        $groups = TicketListFilter::dispatch(tickets: $groups, legacyHook: 'getTicketTemplateAssignments');

        $statusLabels = [];
        foreach ($projectIds as $projectId) {
            $statusLabels[$projectId] = $this->ticketRepository->getStateLabels($projectId);
        }

        return [
            'rows' => $groups['all']['items'] ?? [],
            'allTicketStates' => [],
            'statusLabelsByProject' => $statusLabels,
            'efforts' => $this->getEffortLabels(),
            'priorities' => $this->getPriorityLabels(),
            'onTheClock' => $this->timesheetService->isClocked(session('userdata.id')),
            'milestones' => $projectIds === [] ? [] : $this->getAllMilestones(['sprint' => '', 'type' => 'milestone', 'projects' => implode(',', $projectIds)]),
            // Only for the menus, and the page printed those with its first row.
            'users' => [],
            'sprints' => [],
        ];
    }

    /**
     * Builds what the board's cards need, for the cards a column loads after the page: the to-dos in
     * their lanes, and the choices of the menus on a card.
     *
     * Unlike getTicketTemplateAssignments() it works for the given project and sprint, not the
     * session's: another tab may have switched them since the board was opened.
     *
     * @param  array  $params  The board's filters and grouping, sprint included.
     * @param  int  $projectId  The board's project.
     * @param  string  $kanbanSort  Card order (a KanbanViewSettings::SORT_OPTIONS key).
     *
     * @throws AuthorizationException When the user may not view that project's to-dos.
     *
     * @internal Board helper only; not @api.
     */
    public function getKanbanCardAssignments(array $params, int $projectId, string $kanbanSort): array
    {
        $this->authorize(TicketsPermissions::VIEW, $projectId);

        $sprint = $params['sprint'] ?? '';
        // `projects` would win over the project checked above.
        unset($params['sprint'], $params['projects']);
        $searchCriteria = [
            'currentProject' => $projectId,
            'sprint' => $sprint,
            'orderBy' => KanbanViewSettings::repositorySortKey($kanbanSort),
        ] + $this->prepareTicketSearchArray($params);

        $allTickets = $this->enrichGroupedTicketsWithCollaborators($this->getAllGrouped($searchCriteria));

        return [
            'searchCriteria' => $searchCriteria,
            'allTickets' => TicketListFilter::dispatch(tickets: $allTickets, legacyHook: 'getTicketTemplateAssignments'),
            'efforts' => $this->getEffortLabels(),
            'priorities' => $this->getPriorityLabels(),
            'ticketTypeIcons' => $this->getTypeIcons(),
            'onTheClock' => $this->timesheetService->isClocked(session('userdata.id')),
            'users' => $this->projectService->getUsersWithAccessToProject($projectId),
            'milestones' => $this->getAllMilestones(['sprint' => '', 'type' => 'milestone', 'currentProject' => $projectId]),
        ];
    }

    /**
     * Options for the Type field in the Filter panel.
     *
     * Milestones are not cards on the to-do views (board, table, list), and picking "milestone"
     * there would cancel the default that keeps them off. So the to-do views only offer
     * "milestone" when it is already part of the type filter (e.g. an old link), so it can be
     * removed. The milestone pages (Timeline, Milestones, Calendar) always offer it.
     *
     * @param  array  $searchCriteria  Result of prepareTicketSearchArray().
     * @param  bool  $milestoneView  True on the milestone pages.
     * @return string[]
     */
    public function getTypeFilterOptions(array $searchCriteria = [], bool $milestoneView = false): array
    {
        $types = $this->getTicketTypes();

        $pickedTypes = array_map(strtolower(...), explode(',', (string) ($searchCriteria['type'] ?? '')));
        if ($milestoneView || in_array('milestone', $pickedTypes, true)) {
            $types[] = 'milestone';
        }

        return $types;
    }

    /**
     * Build the template assignments for a program-level cross-project task board.
     *
     * Mirrors getTicketTemplateAssignments() but scopes the ticket query to a set of
     * child project ids (instead of the single session project), aggregates the
     * supporting datasets (users, milestones) across those projects, and surfaces the
     * data a cross-project board needs: per-project status labels (so a task is always
     * rendered/edited with statuses that exist in ITS OWN project) and the semantic
     * status-type columns used by the program kanban.
     *
     * @param  array  $params  Incoming request/search parameters.
     * @param  int  $programId  The program project id (owns the shared sprints + canonical labels).
     * @param  int[]  $childIds  The child project ids the board spans. Re-checked here: ids the
     *                           caller may not view are dropped (this is an @api entry point).
     * @param  array<int, string>  $availableProjects  id => name map used by the project filter/grouping.
     *
     * @throws AuthorizationException When the caller may not view the program itself.
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::VIEW, entityScoped: true)]
    public function getProgramTicketTemplateAssignments(array $params, int $programId, array $childIds, array $availableProjects): array
    {
        $this->authorize(TicketsPermissions::VIEW, $programId);

        // Never trust the child list: keep only real ids the caller can view, so the board's
        // tickets, milestones and user rosters cannot be pulled from arbitrary projects.
        $childIds = array_values(array_unique(array_filter(
            array_map(intval(...), array_filter($childIds, is_scalar(...))),
            fn (int $id): bool => $id > 0 && $this->can(TicketsPermissions::VIEW, $id)
        )));

        $searchCriteria = $this->prepareTicketSearchArray($params);
        // Neutralize the single-project filter (currentProject is the program, which owns no
        // tickets); the board is scoped to the child projects via `projects` instead.
        $searchCriteria['currentProject'] = '';
        $searchCriteria['orderBy'] = 'kanbansort';

        // The sidebar "Project" filter narrows the board, but only ever WITHIN the authorized
        // child set — request-supplied project ids are never trusted on their own. When no
        // project is picked, the board spans every authorized child.
        $requestedProjects = array_values(array_filter(
            array_map(intval(...), explode(',', (string) ($searchCriteria['projects'] ?? ''))),
            static fn (int $id): bool => $id > 0
        ));
        $effectiveProjectIds = $requestedProjects !== []
            ? array_values(array_intersect($requestedProjects, $childIds))
            : $childIds;

        // Query with the effective (intersected) set; keep $searchCriteria['projects'] as the
        // requested value so the filter UI + tab links reflect the user's selection.
        $queryCriteria = $searchCriteria;
        $queryCriteria['projects'] = implode(',', $effectiveProjectIds);

        $allTickets = $effectiveProjectIds === []
            ? ['all' => ['label' => 'all', 'id' => 'all', 'value' => '', 'class' => '', 'items' => []]]
            : $this->getAllGrouped($queryCriteria);

        // Per-project status labels: a task must be displayed and editable with statuses that
        // actually exist in its own project, never the program's, so a status change can never
        // orphan it off the project board.
        $statusLabelsByProject = [];
        foreach ($childIds as $pid) {
            $statusLabelsByProject[$pid] = $this->ticketRepository->getStateLabels($pid);
        }

        // Annotate each ticket with the semantic status type resolved from its own project,
        // used for cross-project kanban column placement and status grouping.
        $allTickets = $this->annotateTicketsWithStatusType($allTickets, $statusLabelsByProject);

        $efforts = $this->getEffortLabels();
        $priorities = $this->getPriorityLabels();
        $types = $this->getTypeFilterOptions($searchCriteria);
        $ticketTypeIcons = $this->getTypeIcons();

        $numOfFilters = $this->countSetFilters($searchCriteria);
        $onTheClock = $this->timesheetService->isClocked(session('userdata.id'));

        // Sprints are owned by the program and shared across child projects.
        $sprints = $this->sprintService->getAllSprints($programId);
        $futureSprints = $this->sprintService->getAllFutureSprints($programId);

        // Aggregate assignable users + milestones across the child projects (deduped).
        $users = [];
        $milestones = [];
        if ($childIds !== []) {
            // Milestones: a single query across all child projects via the multi-project filter,
            // rather than one (heavy, joined) query per project.
            foreach ($this->getAllMilestones(['sprint' => '', 'type' => 'milestone', 'projects' => implode(',', $childIds)]) as $milestone) {
                $milestones[$milestone->id] = $milestone;
            }

            // Users: one light indexed lookup per child project (bounded by child count).
            // getUsersWithAccessToProject applies each project's psettings/client access
            // rules, so we keep the per-project call and dedupe by id.
            foreach ($childIds as $pid) {
                foreach ($this->projectService->getUsersWithAccessToProject((int) $pid) as $user) {
                    $users[$user['id']] = $user;
                }
            }
        }
        $users = array_values($users);
        $milestones = array_values($milestones);

        $groupByOptions = $this->getGroupByFieldOptions();
        $newField = $this->getNewFieldOptions();
        $sortOptions = $this->getSortByFieldOptions();

        $searchUrlString = '';
        if ($numOfFilters > 0 || $searchCriteria['groupBy'] != '') {
            $searchUrlString = '?'.http_build_query($this->getSetFilters($searchCriteria, true));
        }

        $allTickets = $this->enrichGroupedTicketsWithCollaborators($allTickets);
        $allTickets = TicketListFilter::dispatch(tickets: $allTickets, legacyHook: __FUNCTION__);

        $statusTypeColumns = $this->getStatusTypeColumns();

        return [
            'currentSprint' => session('currentSprint'),
            'searchCriteria' => $searchCriteria,
            'allTickets' => $allTickets,
            // For table/list the program's own labels are a sensible fallback; per-row status
            // rendering uses statusLabelsByProject. For the kanban the controller assigns
            // statusTypeColumns as allKanbanColumns.
            'allTicketStates' => $this->ticketRepository->getStateLabels($programId),
            'statusLabelsByProject' => $statusLabelsByProject,
            'statusTypeColumns' => $statusTypeColumns,
            'efforts' => $efforts,
            'priorities' => $priorities,
            'types' => $types,
            'ticketTypeIcons' => $ticketTypeIcons,
            'numOfFilters' => $numOfFilters,
            'onTheClock' => $onTheClock,
            'sprints' => $sprints,
            'futureSprints' => $futureSprints,
            'users' => $users,
            'milestones' => $milestones,
            'groupByOptions' => $groupByOptions,
            'newField' => $newField,
            'sortOptions' => $sortOptions,
            'searchParams' => $searchUrlString,
            'availableProjects' => $availableProjects,
            'programBoard' => true,
        ];
    }

    /**
     * The semantic status-type columns used by a cross-project (program) kanban board.
     * Keyed by the lowercased status type so tickets can be placed by their computed
     * statusType and the board CSS classes stay consistent (status_new, etc.).
     *
     * @return array<string, array<string, mixed>>
     */
    private function getStatusTypeColumns(): array
    {
        return [
            'new' => ['name' => $this->language->__('status.new'), 'class' => 'label-info', 'statusType' => 'NEW', 'kanbanCol' => true, 'sortKey' => 1],
            'inprogress' => ['name' => $this->language->__('status.in_progress'), 'class' => 'label-warning', 'statusType' => 'INPROGRESS', 'kanbanCol' => true, 'sortKey' => 2],
            'done' => ['name' => $this->language->__('status.done'), 'class' => 'label-success', 'statusType' => 'DONE', 'kanbanCol' => true, 'sortKey' => 3],
        ];
    }

    /**
     * Annotate each ticket in a grouped collection with the lowercased semantic status type
     * resolved from its own project's labels. Used to place cross-project tickets into the
     * shared status-type columns / groups without losing each project's real status key.
     *
     * @param  array<string, array<string, mixed>>  $groupedTickets
     * @param  array<int, array>  $statusLabelsByProject
     * @return array<string, array<string, mixed>>
     */
    private function annotateTicketsWithStatusType(array $groupedTickets, array $statusLabelsByProject): array
    {
        foreach ($groupedTickets as $groupKey => $group) {
            if (! isset($group['items']) || ! is_array($group['items'])) {
                continue;
            }

            foreach ($group['items'] as $index => $ticket) {
                $projectId = (int) ($ticket['projectId'] ?? 0);
                $statusKey = $ticket['status'] ?? null;
                $labels = $statusLabelsByProject[$projectId] ?? [];
                // A ticket can carry a status key no longer defined in its project; isset() keeps
                // the nested lookup warning-free and falls back to NEW.
                $type = isset($labels[$statusKey]['statusType']) ? $labels[$statusKey]['statusType'] : 'NEW';
                $groupedTickets[$groupKey]['items'][$index]['statusType'] = strtolower($type);
            }
        }

        return $groupedTickets;
    }

    /**
     * Adds collaborator display metadata to grouped ticket collections used by list/kanban views.
     *
     * @param  array<string, array<string, mixed>>  $groupedTickets
     * @return array<string, array<string, mixed>>
     */
    private function enrichGroupedTicketsWithCollaborators(array $groupedTickets): array
    {
        $ticketIds = [];

        foreach ($groupedTickets as $group) {
            // Support both 'items' (list/kanban views) and 'tickets' (ToDoWidget views)
            $items = $group['items'] ?? $group['tickets'] ?? [];
            foreach ($items as $ticket) {
                if (isset($ticket['id'])) {
                    $ticketIds[] = (int) $ticket['id'];
                }
            }
        }

        if ($ticketIds === []) {
            return $groupedTickets;
        }

        $collaboratorsByTicket = $this->ticketRepository->getCollaboratorsByTicketIds($ticketIds);

        foreach ($groupedTickets as &$group) {
            // Determine which key holds the ticket array
            if (isset($group['items']) && is_array($group['items'])) {
                $key = 'items';
            } elseif (isset($group['tickets']) && is_array($group['tickets'])) {
                $key = 'tickets';
            } else {
                continue;
            }

            foreach ($group[$key] as &$ticket) {
                $ticketId = (int) ($ticket['id'] ?? 0);
                $editorId = (int) ($ticket['editorId'] ?? 0);
                $collaboratorIds = $collaboratorsByTicket[$ticketId] ?? [];

                // Do not duplicate the primary assignee in the collaborator UI stack.
                if ($editorId > 0) {
                    $collaboratorIds = array_values(array_filter(
                        $collaboratorIds,
                        fn ($userId): bool => (int) $userId !== $editorId
                    ));
                }

                $ticket['collaborators'] = $collaboratorIds;
                $ticket['collaboratorPreview'] = array_slice($collaboratorIds, 0, 2);
                $ticket['collaboratorCount'] = count($collaboratorIds);
                $ticket['collaboratorOverflow'] = max(0, count($collaboratorIds) - count($ticket['collaboratorPreview']));
            }
            unset($ticket);
        }
        unset($group);

        return $groupedTickets;
    }

    /**
     * Retrieves the assignments for the ToDoWidget.
     *
     * @param  array  $params  The parameters for filtering the assignments.
     *                         - projectFilter (optional): The project filter for the assignments.
     *                         - groupBy (optional): The grouping for the assignments (time, project, priority, or sprint).
     * @return array An array containing the assignments for the ToDoWidget.
     *               - tickets: The open user tickets based on the groupBy parameter.
     *               - onTheClock: Indicates whether the user is currently clocked in.
     *               - efforts: The labels for the effort values.
     *               - priorities: The labels for the priority values.
     *               - ticketTypes: The available ticket types.
     *               - statusLabels: The labels for the ticket status values.
     *               - milestones: The milestones for each project.
     *               - allAssignedprojects: The projects assigned to the user.
     *               - projectFilter: The current project filter.
     *               - groupBy: The current grouping for the assignments.
     */
    public function getToDoWidgetAssignments($params)
    {

        $todoProjects = $this->projectService->todoProjects($this->projectService->getProjectsAssignedToUser(session('userdata.id'), 'open'));
        $projectFilter = $this->toDoWidgetProjectFilter($params, $todoProjects);

        $groupBy = '';
        if (session()->exists('userHomeGroupBy')) {
            $groupBy = session('userHomeGroupBy');
        }

        if (isset($params['groupBy'])) {
            $groupBy = $params['groupBy'];
            session(['userHomeGroupBy' => $groupBy]);
        }

        if ($groupBy == '') {
            $groupBy = 'time';
        }

        $tickets = [];

        if ($groupBy === 'time') {
            $tickets = $this->getOpenUserTicketsThisWeekAndLater(userId: session('userdata.id'), projectId: $projectFilter, includeMilestones: true);
        } elseif ($groupBy === 'project') {
            $tickets = $this->getOpenUserTicketsByProject(userId: session('userdata.id'), projectId: $projectFilter, includeMilestones: true);
        } elseif ($groupBy === 'priority') {
            $tickets = $this->getOpenUserTicketsByPriority(userId: session('userdata.id'), projectId: $projectFilter, includeMilestones: true);
        } elseif ($groupBy === 'sprint') {
            $tickets = $this->getOpenUserTicketsBySprint(userId: session('userdata.id'), projectId: $projectFilter, includeMilestones: true);
        }

        $onTheClock = $this->timesheetService->isClocked(session('userdata.id'));
        $effortLabels = $this->getEffortLabels();
        $priorityLabels = $this->getPriorityLabels();
        $ticketTypes = $this->getTicketTypes();
        $statusLabels = $this->getAllStatusLabelsByUserId(session('userdata.id'));

        $milestoneArray = [];
        foreach ($tickets as $ticketGroup) {
            foreach ($ticketGroup['tickets'] as $ticket) {
                if (isset($milestoneArray[$ticket['projectId']])) {
                    continue;
                } else {
                    $milestoneArray[$ticket['projectId']] = $this->getAllMilestones(['sprint' => '', 'type' => 'milestone', 'currentProject' => $ticket['projectId']]);
                }
            }
        }

        $tickets = $this->enrichGroupedTicketsWithCollaborators($tickets);
        $tickets = TodoWidgetTasksFilter::dispatch(tickets: $tickets, legacyHook: __FUNCTION__);

        return [
            'tickets' => $tickets,
            'onTheClock' => $onTheClock,
            'efforts' => $effortLabels,
            'priorities' => $priorityLabels,
            'ticketTypes' => $ticketTypes,
            'statusLabels' => $statusLabels,
            'milestones' => $milestoneArray,
            'allAssignedprojects' => $todoProjects,
            'projectFilter' => $projectFilter,
            'groupBy' => $groupBy,
        ];
    }

    /**
     * The My ToDos project filter: from the request, else the one saved in the session.
     *
     * A saved filter for a project the widget no longer lists (a strategy or program, #4015, or a
     * project the person left) falls back to all projects. Otherwise it would keep hiding their
     * other to-dos with no filter tab to switch it off.
     *
     * @param  array  $params  Widget request parameters; projectFilter is a project id or 'all'.
     * @param  array  $projects  The projects the widget lists.
     * @return string The project id to filter by, or '' for all projects.
     */
    private function toDoWidgetProjectFilter(array $params, array $projects): string
    {
        $projectFilter = (string) session('userHomeProjectFilter', '');

        if (isset($params['projectFilter'])) {
            $projectFilter = $params['projectFilter'] !== 'all' ? (string) $params['projectFilter'] : '';
        }

        if ($projectFilter !== '' && ! in_array($projectFilter, array_map(strval(...), array_column($projects, 'id')), true)) {
            $projectFilter = '';
        }

        if (isset($params['projectFilter']) || session('userHomeProjectFilter', '') !== $projectFilter) {
            session(['userHomeProjectFilter' => $projectFilter]);
        }

        return $projectFilter;
    }

    /**
     * Retrieves the hierarchical assignments for the ToDoWidget.
     *
     * @param  array  $params  The parameters for filtering the assignments: projectFilter, groupBy,
     *                         and limit, the rows to show (no limit shows them all). The widget
     *                         also sends pagePerGroup, see pageOfEachTodoGroup().
     * @return array An array containing the hierarchical assignments for the ToDoWidget, with
     *               hasMoreTickets true when rows remain after this page, shownRows (an item is
     *               shown whole, so it can exceed the limit) and each group's full count of
     *               top-level items in 'total'.
     */
    public function getToDoWidgetHierarchicalAssignments($params)
    {
        $todoProjects = $this->projectService->todoProjects($this->projectService->getProjectsAssignedToUser(session('userdata.id'), 'open'));
        $projectFilter = $this->toDoWidgetProjectFilter($params, $todoProjects);

        $groupBy = '';
        if (session()->exists('userHomeGroupBy')) {
            $groupBy = session('userHomeGroupBy');
        }

        if (isset($params['groupBy'])) {
            $groupBy = $params['groupBy'];
            session(['userHomeGroupBy' => $groupBy]);
        }

        if ($groupBy == '') {
            $groupBy = 'time';
        }

        // Paging: the widget asks for its first rows and loads more on scroll. Without a valid
        // limit every open to-do is returned, as before.
        $limit = filter_var($params['limit'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;

        $userId = session('userdata.id');
        $sortingKey = "user.{$userId}.myTodosSorting";
        $userSorting = $this->settingsRepo->getSetting($sortingKey);

        // Every open to-do is read, so groups, the saved order and subtask nesting are built from
        // the whole list; only the page is cut from it below (rendering is the expensive part).
        $allTickets = $this->widgetOpenTodos((string) $projectFilter, (string) $groupBy);

        // Then apply grouping based on groupBy parameter
        $tickets = $this->applyGroupingToTickets($allTickets, $groupBy, session('userdata.id'));

        $savedOrder = $userSorting ? $this->savedOrderById(json_decode($userSorting, true)) : null;

        // Each shown to-do's milestone joins its group once; all of them load in one query.
        $milestoneRows = $this->widgetMilestoneRows($allTickets);
        foreach ($tickets as &$ticketGroup) {
            $groupMilestoneIds = array_unique(array_map(intval(...), array_column($ticketGroup['tickets'] ?? [], 'milestoneid')));
            foreach ($groupMilestoneIds as $milestoneId) {
                if (isset($milestoneRows[$milestoneId])) {
                    $ticketGroup['tickets'][] = $milestoneRows[$milestoneId];
                }
            }
        }
        unset($ticketGroup);

        // Enrich while tickets are still flat — buildTicketHierarchy() nests subtasks into
        // 'children', so enriching afterwards would only reach the root rows.
        $tickets = $this->enrichGroupedTicketsWithCollaborators($tickets);

        // The cards check each ticket's project for the Timesheets module (timer button): load
        // the module switches of every project shown in one read, subtasks included.
        $projectIdsShown = [];
        foreach ($tickets as $shownGroup) {
            $projectIdsShown = [...$projectIdsShown, ...array_column($shownGroup['tickets'] ?? [], 'projectId')];
        }
        $this->projectModules->preload($projectIdsShown);

        // Process tickets to build hierarchical structure
        foreach ($tickets as $groupKey => &$ticketGroup) {
            if (isset($ticketGroup['tickets']) && is_array($ticketGroup['tickets'])) {
                $ticketGroup['tickets'] = $this->buildTicketHierarchy($ticketGroup['tickets'], $savedOrder);
            }
        }
        unset($ticketGroup);

        $onTheClock = $this->timesheetService->isClocked(session('userdata.id'));
        $effortLabels = $this->getEffortLabels();
        $priorityLabels = $this->getPriorityLabels();
        $ticketTypes = $this->getTicketTypes();
        $statusLabels = $this->getAllStatusLabelsByUserId(session('userdata.id'));

        // Collaborators were enriched above, before the hierarchy was built.
        $tickets = TodoWidgetTasksFilter::dispatch(tickets: $tickets, hierarchical: true, legacyHook: __FUNCTION__);

        // The widget pages each group by itself; other callers get the first rows of the whole list.
        [$tickets, $hasMoreTickets, $shownRows] = empty($params['pagePerGroup'])
            ? $this->firstRowsOfTicketGroups($tickets, $limit)
            : $this->pageOfEachTodoGroup($tickets, $limit ?? PHP_INT_MAX, $params);

        return [
            'tickets' => $tickets,
            'onTheClock' => $onTheClock,
            'efforts' => $effortLabels,
            'priorities' => $priorityLabels,
            'ticketTypes' => $ticketTypes,
            'statusLabels' => $statusLabels,
            'allAssignedprojects' => $todoProjects,
            // The projects a new to-do can go in: without any, My To-Dos has no +.
            'newTodoProjects' => $this->projectService->whereAllowed($todoProjects, TicketsPermissions::CREATE),
            'projectFilter' => $projectFilter,
            'groupBy' => $groupBy,
            'hasMoreTickets' => $hasMoreTickets,
            'shownRows' => $shownRows,
        ];
    }

    /**
     * Cut the first rows from grouped, nested to-dos, in display order. A to-do is never split
     * from its subtasks (or a milestone from its to-dos): it is shown whole or not at all, so a
     * saved order and parent links stay intact. Each group keeps its full count in 'total'.
     *
     * @param  array<int|string, array<string, mixed>>  $groups  Groups with nested 'tickets'.
     * @param  int|null  $limit  Rows to show; null shows everything.
     * @return array{0: array<int|string, array<string, mixed>>, 1: bool, 2: int} The page, whether rows
     *                                                                            remain, and the rows shown.
     */
    private function firstRowsOfTicketGroups(array $groups, ?int $limit): array
    {
        $shown = 0;
        $hasMore = false;
        foreach ($groups as $key => $group) {
            $items = $group['tickets'] ?? [];
            $groups[$key]['total'] = count($items);
            if ($limit === null) {
                $shown += $this->countTodoRows($items);

                continue;
            }

            $page = [];
            foreach ($items as $item) {
                if ($shown >= $limit) {
                    $hasMore = true;
                    break;
                }
                $page[] = $item;
                $shown += $this->countTodoRows([$item]);
            }

            if ($page === [] && $items !== []) {
                unset($groups[$key]);

                continue;
            }
            $groups[$key]['tickets'] = $page;
        }

        return [$groups, $hasMore, $shown];
    }

    /**
     * The to-dos the My To-Dos widget shows, paged per group, so loading more of one group never
     * moves another. Every group keeps its heading, with:
     * - total: its number of to-dos;
     * - position: its place in the list, which its saved open/closed state is named after;
     * - shown: its rows on the page, up to and including this page;
     * - more: whether rows remain. A closed group has no to-dos on the page until it is opened.
     *
     * To-dos stay whole, as in firstRowsOfTicketGroups().
     *
     * @param  array<int|string, array<string, mixed>>  $groups  Groups with nested 'tickets'.
     * @param  int  $limit  The rows of a page. The first page is shared by the open groups, in order.
     * @param  array<string, mixed>  $params  rows: the rows each group already shows, by group key (a
     *                                        refresh keeps them). group and from: only the next page of
     *                                        this group, after its first `from` rows.
     * @return array{0: array<int|string, array<string, mixed>>, 1: bool, 2: int} The groups, whether
     *                                                                            rows remain, and the rows shown.
     */
    private function pageOfEachTodoGroup(array $groups, int $limit, array $params): array
    {
        $onlyGroup = is_scalar($params['group'] ?? null) ? (string) $params['group'] : null;
        $from = $onlyGroup === null ? 0 : max(0, (int) ($params['from'] ?? 0));
        $rowsShown = is_array($params['rows'] ?? null) ? $params['rows'] : [];

        $pages = [];
        $shown = 0;
        $hasMore = false;
        foreach (array_keys($groups) as $position => $key) {
            if ($onlyGroup !== null && (string) $key !== $onlyGroup) {
                continue;
            }

            $items = $groups[$key]['tickets'] ?? [];
            $page = ['total' => count($items), 'position' => $position, 'shown' => 0, 'more' => $items !== [], 'tickets' => []];
            // A later page of a group that was closed meanwhile is still sent, and leaves it closed.
            $isClosed = $items !== [] && $from === 0 && $this->isTodoGroupClosed((string) $key, $position, $onlyGroup);
            if (! $isClosed) {
                $until = match (true) {
                    $onlyGroup !== null => $from + $limit,
                    is_numeric($rowsShown[$key] ?? null) => (int) $rowsShown[$key],
                    default => $limit - $shown,
                };
                $row = 0;
                foreach ($items as $item) {
                    if ($row >= $until) {
                        break;
                    }
                    if ($row >= $from) {
                        $page['tickets'][] = $item;
                    }
                    $row += $this->countTodoRows([$item]);
                }
                $page['shown'] = $row;
                $page['more'] = $row < $this->countTodoRows($items);
                $shown += $row;
                $hasMore = $hasMore || $page['more'];
            }
            $pages[$key] = $page + $groups[$key];
        }

        return [$pages, $hasMore, $shown];
    }

    /**
     * The rows a list of nested to-dos takes, children included.
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    private function countTodoRows(array $items): int
    {
        $rows = 0;
        foreach ($items as $item) {
            $rows += 1 + $this->countTodoRows($item['children'] ?? []);
        }

        return $rows;
    }

    /**
     * The id a My To-Dos group remembers its open/closed state under (elements.accordion).
     *
     * @param  int|string  $groupKey  The group's key: a due-date bucket, project or priority.
     * @param  int  $position  The group's place in the list, from 0.
     */
    public static function todoGroupId(int|string $groupKey, int $position): string
    {
        return 'ticketBox1-'.$groupKey.'-'.$position;
    }

    /**
     * Whether the current user closed a My To-Dos group. The group being opened right now
     * ($openGroup) counts as open and is saved as open: the browser saves that too, but its
     * request can arrive after this one.
     */
    private function isTodoGroupClosed(string $groupKey, int $position, ?string $openGroup): bool
    {
        $uiState = app(UiState::class);
        $name = 'accordion_content-'.UiState::accordionId(self::todoGroupId($groupKey, $position));

        if ($uiState->get($name) !== 'closed') {
            return false;
        }

        if ($groupKey === $openGroup) {
            $uiState->set($name, 'open');

            return false;
        }

        return true;
    }

    /**
     * Lists the rows of the current user's My To-Dos widget, every project included: the open
     * to-dos, then their milestones. They come in the order the widget lists rows before a saved
     * order applies (due date, or priority when grouped by priority), each with its sortindex.
     * A sorting save uses it to keep the to-dos that were not on screen in the order they show.
     *
     * @param  string  $groupBy  The widget's grouping (time, project, priority, ...).
     * @return array<int, array{id: int, sortindex: mixed}>
     */
    public function getToDoWidgetRowOrder(string $groupBy): array
    {
        $todos = $this->widgetOpenTodos('', $groupBy);

        return array_map(
            fn (array $row): array => ['id' => (int) $row['id'], 'sortindex' => $row['sortindex'] ?? null],
            [...$todos, ...array_values($this->widgetMilestoneRows($todos))]
        );
    }

    /**
     * Reads the current user's open to-dos for the My To-Dos widget, sorted by due date, or by
     * priority when grouped by priority.
     *
     * @param  string  $projectFilter  A project id, or '' for every project.
     * @param  string  $groupBy  The widget's grouping.
     * @return array<int, array<string, mixed>>
     */
    private function widgetOpenTodos(string $projectFilter, string $groupBy): array
    {
        $tickets = $this->ticketRepository->getAllBySearchCriteria(
            searchCriteria: $this->prepareTicketSearchArray([
                'currentProject' => $projectFilter,
                'currentUser' => session('userdata.id'),
                'users' => session('userdata.id'),
                'status' => 'not_done',
                'sprint' => '',
            ]),
            sort: $groupBy === 'priority' ? 'priority' : 'duedate',
            includeCounts: false
        );

        return is_array($tickets) ? $tickets : [];
    }

    /**
     * The milestones of the to-dos the My To-Dos widget shows, keyed by id, with isOverdue and
     * percentDone set, in a few queries for all of them (never one per milestone):
     * - the milestones in the shown to-dos' projects, which keeps a closed project the user
     *   filtered to;
     * - any not found there (a to-do linked to a milestone in another project), among every
     *   project the user can access;
     * - the to-dos of those milestones, for the progress. As in getMilestoneProgress(), only the
     *   to-dos in the milestone's own project count.
     *
     * @param  array<int, array<string, mixed>>  $todos  The shown to-do rows (milestoneid, projectId).
     * @return array<int, array<string, mixed>> Milestone rows keyed by id.
     */
    private function widgetMilestoneRows(array $todos): array
    {
        $milestoneIds = array_values(array_unique(array_filter(array_map(intval(...), array_column($todos, 'milestoneid')))));
        if ($milestoneIds === []) {
            return [];
        }

        $search = fn (array $criteria): array => $this->ticketRepository->getAllBySearchCriteria(
            searchCriteria: $this->prepareTicketSearchArray(['currentProject' => '', 'users' => '', 'sprint' => '', ...$criteria]),
            includeCounts: false
        ) ?: [];
        $projectList = fn (array $rows): string => implode(',', array_unique(array_map(intval(...), array_column($rows, 'projectId'))));

        $milestones = $search(['projects' => $projectList($todos), 'ids' => implode(',', $milestoneIds), 'type' => 'milestone', 'status' => 'all']);
        $missingIds = array_diff($milestoneIds, array_map(intval(...), array_column($milestones, 'id')));
        if ($missingIds !== []) {
            $milestones = [...$milestones, ...$search(['ids' => implode(',', $missingIds), 'type' => 'milestone', 'status' => 'all'])];
        }
        if ($milestones === []) {
            return [];
        }

        $milestoneProjects = array_column($milestones, 'projectId', 'id');
        $todosByMilestone = [];
        foreach ($search(['projects' => $projectList($milestones), 'milestone' => implode(',', array_keys($milestoneProjects)), 'status' => 'all']) as $todo) {
            $milestoneId = (int) $todo['milestoneid'];
            if ((int) ($milestoneProjects[$milestoneId] ?? 0) === (int) $todo['projectId']) {
                $todosByMilestone[$milestoneId][] = $todo;
            }
        }

        $rows = [];
        foreach ($milestones as $milestone) {
            $id = (int) $milestone['id'];
            // Same canonical overdue rule as the task rows (#3863).
            $milestone['isOverdue'] = $this->getGroupKeyForTicket($milestone, 'time') === 'overdue';
            $milestone['percentDone'] = self::progressOf($todosByMilestone[$id] ?? [], $this->getStatusLabels((int) $milestone['projectId']));
            $rows[$id] = $milestone;
        }

        return $rows;
    }

    /**
     * Apply grouping logic to a set of tickets based on groupBy parameter
     */
    private function applyGroupingToTickets(array $allTickets, string $groupBy, int $userId): array
    {
        $statusLabels = $this->getAllStatusLabelsByUserId($userId);
        $tickets = [];

        foreach ($allTickets as $row) {
            // Skip tickets that are done or don't have proper status labels
            if (! isset($statusLabels[$row['projectId']]) ||
                ! isset($statusLabels[$row['projectId']][$row['status']]) ||
                $statusLabels[$row['projectId']][$row['status']]['statusType'] === 'DONE') {
                continue;
            }

            // Always the canonical due-date rule (#3863), regardless of the widget's
            // current $groupBy — a ticket grouped by project/priority must still be
            // able to show an overdue signal in the due-date cell.
            $row['isOverdue'] = $this->getGroupKeyForTicket($row, 'time') === 'overdue';

            $groupKey = $this->getGroupKeyForTicket($row, $groupBy);
            $groupLabel = $this->getGroupLabelForTicket($row, $groupBy, $groupKey);

            if (isset($tickets[$groupKey])) {
                $tickets[$groupKey]['tickets'][] = $row;
            } else {
                $tickets[$groupKey] = [
                    'labelName' => $groupLabel,
                    'tickets' => [$row],
                    'groupValue' => $groupKey,
                    'order' => $this->getGroupOrder($groupKey, $groupBy),
                ];
            }
        }

        // Sort groups by their order
        uasort($tickets, function ($a, $b): int {
            return $a['order'] <=> $b['order'];
        });

        return $tickets;
    }

    /**
     * Get the group key for a ticket based on grouping type
     */
    private function getGroupKeyForTicket(array $ticket, string $groupBy): string
    {
        switch ($groupBy) {
            case 'time':
                // The person's own day, not the UTC day (DueDate).
                $now = dtHelper()->userNow();
                $dueDay = DueDate::day($ticket['dateToFinish'] ?? null, $now->getTimezone());
                if ($dueDay === null) {
                    return 'later';
                }

                if (DueDate::isOverdue($ticket['dateToFinish'], $now)) {
                    return 'overdue';
                } elseif ($dueDay->lte($now->endOfWeek())) {
                    return 'thisWeek';
                } else {
                    return 'later';
                }

            case 'project':
                return (string) $ticket['projectId'];

            case 'priority':
                return (string) ($ticket['priority'] ?: 999);

            case 'sprint':
                return (string) ($ticket['sprint'] ?: 'backlog');

            default:
                return 'default';
        }
    }

    /**
     * Get the display label for a group
     */
    private function getGroupLabelForTicket(array $ticket, string $groupBy, string $groupKey): string
    {
        switch ($groupBy) {
            case 'time':
                switch ($groupKey) {
                    case 'overdue': return 'subtitles.overdue';
                    case 'thisWeek': return 'subtitles.due_this_week';
                    case 'later': return 'subtitles.due_later';
                    default: return 'subtitles.due_later';
                }

            case 'project':
                return $ticket['clientName'].' / '.$ticket['projectName'];

            case 'priority':
                if ($groupKey === '999') {
                    return $this->language->__('label.priority_not_defined');
                }

                return $this->ticketRepository->priority[$groupKey] ?? 'Unknown Priority';

            case 'sprint':
                if ($groupKey === 'backlog') {
                    return $ticket['projectName'].' / '.$this->language->__('label.not_assigned_to_sprint');
                }

                return $ticket['projectName'].' / '.($ticket['sprintName'] ?: 'Sprint '.$groupKey);

            default:
                return 'Default Group';
        }
    }

    /**
     * Get the sort order for a group
     */
    private function getGroupOrder(string $groupKey, string $groupBy): int
    {
        switch ($groupBy) {
            case 'time':
                switch ($groupKey) {
                    case 'overdue': return 1;
                    case 'thisWeek': return 2;
                    case 'later': return 3;
                    default: return 999;
                }

            case 'priority':
                return (int) $groupKey;

            default:
                return 100; // Default order for project and sprint grouping
        }
    }

    /**
     * The place of each to-do in a saved My To-Dos order, by to-do id. An id that was saved twice
     * keeps its first place, and entries without a usable id are left out.
     *
     * @param  mixed  $savedEntries  The decoded setting: entries with 'id' and 'order'.
     * @return array<int, mixed>|null Null when nothing is saved, so the to-dos stay as they come.
     */
    private function savedOrderById(mixed $savedEntries): ?array
    {
        if (! is_array($savedEntries) || $savedEntries === []) {
            return null;
        }

        $order = [];
        foreach ($savedEntries as $entry) {
            $id = is_array($entry) ? ($entry['id'] ?? null) : null;
            if (is_numeric($id) && (int) $id == $id) {
                $order += [(int) $id => $entry['order'] ?? null];
            }
        }

        return $order;
    }

    /**
     * Build a hierarchical structure of tickets based on dependencies and milestones
     *
     * @param  array  $tickets  Flat array of tickets
     * @param  array<int, mixed>|null  $savedOrder  The saved place by to-do id (savedOrderById), null for none
     * @return array Hierarchical array of tickets
     */
    private function buildTicketHierarchy($tickets, ?array $savedOrder = null)
    {
        $ticketMap = [];
        $rootTickets = [];

        // First pass: create a map of all tickets by ID
        foreach ($tickets as $ticket) {

            if (! isset($ticket['id'])) {
                continue;
            }

            $ticket['children'] = [];

            if ($savedOrder !== null) {
                $ticket['sortIndex'] = $savedOrder[(int) $ticket['id']] ?? $ticket['sortindex'] ?? 10;
            }

            $ticketMap[$ticket['id']] = $ticket;
        }

        // Second pass: build the hierarchy
        foreach ($tickets as $ticket) {

            if (! isset($ticket['id'])) {
                continue;
            }

            // If this ticket has a parent (depending ticket)
            if (! empty($ticket['dependingTicketId']) && isset($ticketMap[$ticket['dependingTicketId']])) {
                // Add this ticket as a child of its parent
                $ticketMap[$ticket['dependingTicketId']]['children'][] = &$ticketMap[$ticket['id']];
            } // If this ticket belongs to a milestone
            else {
                if (! empty($ticket['milestoneid']) && isset($ticketMap[$ticket['milestoneid']])) {
                    // Add this ticket as a child of its milestone
                    $ticketMap[$ticket['milestoneid']]['children'][] = &$ticketMap[$ticket['id']];
                } // Otherwise, it's a root ticket
                else {
                    $rootTickets[] = &$ticketMap[$ticket['id']];
                }
            }

        }

        // Sort the tickets at each level
        $this->sortTicketsRecursively($rootTickets);

        return $rootTickets;
    }

    /**
     * Sort tickets recursively at each level of the hierarchy
     *
     * @param  array  &$tickets  Array of tickets to sort
     */
    private function sortTicketsRecursively(&$tickets): void
    {
        // Sort the current level by sortIndex
        usort($tickets, function ($a, $b) {
            return ($a['sortIndex'] ?? 0) - ($b['sortIndex'] ?? 0);
        });

        // Recursively sort children
        foreach ($tickets as &$ticket) {
            if (! empty($ticket['children'])) {
                $this->sortTicketsRecursively($ticket['children']);
            }
        }
    }

    /**
     * Get all children (tasks and subtasks) for a given ticket recursively
     *
     * @param  int  $ticketId  The parent ticket ID
     * @param  int|null  $projectId  The project ID
     * @return array Array of all descendants with nested structure
     */
    private function getTicketChildren(int $ticketId, ?int $projectId = null): array
    {
        $children = [];

        // Get direct children (tasks under milestone or subtasks under task)
        $directChildren = $this->ticketRepository->getSubtasksByParent($ticketId);

        // If this is a milestone, also get tasks assigned to it
        $tasksInMilestone = $this->ticketRepository->getTasksByMilestone($ticketId, $projectId);

        // Merge both lists
        $allChildren = array_merge($directChildren, $tasksInMilestone);

        // Remove duplicates (in case a task is both a subtask and assigned to milestone)
        $uniqueChildren = [];
        foreach ($allChildren as $child) {
            $uniqueChildren[$child['id']] ??= $child;
        }

        // Recursively get children for each child
        foreach ($uniqueChildren as $child) {
            $child['children'] = $this->getTicketChildren($child['id'], $projectId);
            $children[] = $child;
        }

        return $children;
    }

    /**
     * Calculate hierarchical sortindex values for a tree of tickets
     *
     * @param  array  $tickets  Array of tickets to assign sortindex
     * @param  int  $baseIndex  The base sortindex (e.g., 100 for first milestone)
     * @param  int  $offset  Current offset within the base (starts at 1)
     * @return array Array of ['ticketId' => sortindex]
     */
    private function calculateHierarchicalSortIndex(array $tickets, int $baseIndex, int &$offset = 1): array
    {
        $updates = [];

        foreach ($tickets as $ticket) {
            $ticketId = $ticket['id'];

            // Check if we've exceeded the 99-slot limit per parent
            if ($offset > 99) {
                Log::warning("Ticket hierarchy exceeds 99 children for base index {$baseIndex}. Ticket {$ticketId} will use overflow slot.");
            }

            // Assign sortindex: baseIndex + offset
            $sortIndex = $baseIndex + $offset;
            $updates[$ticketId] = $sortIndex;

            // Recursively handle children if present
            if (! empty($ticket['children'])) {
                $childOffset = 1;
                $childUpdates = $this->calculateHierarchicalSortIndex(
                    $ticket['children'],
                    $sortIndex,
                    $childOffset
                );
                $updates = array_merge($updates, $childUpdates);

                // Update offset to account for all children
                $offset += $childOffset;
            } else {
                $offset++;
            }
        }

        return $updates;
    }

    /**
     * Prepare ticket dates for database.
     *
     * @param  array  $values  The values of the ticket fields.
     * @return array The values of the ticket fields after preparing the dates.
     */
    public function prepareTicketDates(&$values)
    {
        // Prepare dates for db
        if (! empty($values['dateToFinish'])) {

            try {
                if ($values['dateToFinish'] instanceof CarbonImmutable) {
                    $values['dateToFinish'] = $values['dateToFinish']->formatDateTimeForDb();
                } else {
                    if (isset($values['timeToFinish']) && $values['timeToFinish'] != null) {
                        $values['dateToFinish'] = dtHelper()->parseUserDateTime(
                            $values['dateToFinish'],
                            $values['timeToFinish']
                        )->formatDateTimeForDb();
                        unset($values['timeToFinish']);
                    } else {
                        $values['dateToFinish'] = dtHelper()->parseUserDateTime(
                            $values['dateToFinish'],
                            'end'
                        )->formatDateTimeForDb();
                    }
                }
            } catch (\Exception) {
                $values['dateToFinish'] = '';
                unset($values['timeToFinish']);
            }
        }

        if (! empty($values['editFrom'])) {

            try {
                if ($values['editFrom'] instanceof CarbonImmutable) {
                    $values['editFrom'] = $values['editFrom']->formatDateTimeForDb();
                } else {
                    if (isset($values['timeFrom']) && $values['timeFrom'] != null) {
                        $values['editFrom'] = dtHelper()->parseUserDateTime(
                            $values['editFrom'],
                            $values['timeFrom'],
                        )->formatDateTimeForDb();
                        unset($values['timeFrom']);
                    } else {
                        $values['editFrom'] = dtHelper()->parseUserDateTime(
                            $values['editFrom'],
                            'start'
                        )->formatDateTimeForDb();
                    }
                }
            } catch (\Exception) {
                $values['editFrom'] = '';
                unset($values['timeFrom']);
            }
        }

        if (! empty($values['editTo'])) {

            try {

                if ($values['editTo'] instanceof CarbonImmutable) {
                    $values['editTo'] = $values['editTo']->formatDateTimeForDb();
                } else {
                    if (isset($values['timeTo']) && $values['timeTo'] != null) {
                        $values['editTo'] = dtHelper()->parseUserDateTime(
                            $values['editTo'],
                            $values['timeTo']
                        )->formatDateTimeForDb();
                        unset($values['timeTo']);
                    } else {
                        $values['editTo'] = dtHelper()->parseUserDateTime(
                            $values['editTo'],
                            'end'
                        )->formatDateTimeForDb();
                    }
                }

            } catch (\Exception) {
                $values['editTo'] = '';
                unset($values['timeTo']);
            }

        }

        return $values;
    }

    /**
     * Find milestones that contain a specific term in their headline.
     *
     * @param  string  $term  The term to search for in the headline.
     * @param  int  $projectId  The ID of the project to search milestones in.
     * @return array The array of milestones that match the search term.
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::VIEW, projectIdParam: 'projectId')]
    public function findMilestone(string $term, int $projectId)
    {

        $milestones = $this->getAllMilestones(['currentProject' => $projectId]);

        foreach ($milestones as $key => $milestone) {
            if (Str::contains($milestones[$key]['headline'], $term, ignoreCase: true)) {
                $milestones[$key] = $this->prepareDatesForApiResponse($milestone);
            } else {
                unset($milestones[$key]);
            }
        }

        return $milestones;
    }

    /**
     * Finds tickets based on search term, project ID, and optional user ID.
     *
     * @param  string  $term  The search term to match against ticket headlines.
     * @param  int  $projectId  The ID of the project to search within.
     * @param  int|null  $userId  (Optional) The ID of the user to limit the search to.
     * @return array An array of tickets matching the search criteria.
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::VIEW, projectIdParam: 'projectId')]
    public function findTicket(string $term, int $projectId, ?int $userId)
    {

        $milestones = $this->getAll([
            'currentProject' => $projectId,
            'term' => $term,
            'users' => $userId,
        ]);

        foreach ($milestones as $key => $milestone) {
            $milestones[$key] = $this->prepareDatesForApiResponse($milestone);
        }

        return $milestones;
    }

    /**
     * Retrieve milestones for a specific project and user.
     *
     * @param  int|null  $projectId  The ID of the project (optional)
     * @param  int|null  $userId  The ID of the user (optional)
     * @return array|false An array of milestones or false if an error occurred
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::VIEW, projectIdParam: 'projectId')]
    public function pollForNewAccountMilestones(?int $projectId = null, ?int $userId = null): array|false
    {
        $todos = $this->ticketRepository->getAllBySearchCriteria(
            [
                'type' => 'milestone',
                'currentProject' => $projectId,
                'users' => $userId,
            ],
            'date'
        );

        foreach ($todos as $key => $todo) {
            $todos[$key] = $this->prepareDatesForApiResponse($todo);
        }

        return $todos;
    }

    /**
     * Polls for updated account milestones.
     *
     * Retrieves all milestones based on the provided search criteria and prepares the dates for API response.
     *
     * @param  int|null  $projectId  (optional) The ID of the project to filter milestones by.
     * @param  int|null  $userId  (optional) The ID of the user to filter milestones by.
     * @return array|false An array of milestones with prepared dates for API response, or false if an error occurs.
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::VIEW, projectIdParam: 'projectId')]
    public function pollForUpdatedAccountMilestones(?int $projectId = null, ?int $userId = null): array|false
    {
        $milestones = $this->ticketRepository->getAllBySearchCriteria(
            [
                'type' => 'milestone',
                'currentProject' => $projectId,
                'users' => $userId,
            ],
            'date'
        );

        foreach ($milestones as $key => $milestone) {
            $milestones[$key] = $this->prepareDatesForApiResponse($milestone);
            $milestones[$key]['id'] = $milestone['id'].'-'.$milestone['date'];
        }

        return $milestones;
    }

    /**
     * Polls for new account todos.
     *
     * Retrieves all account todos based on the provided search criteria. If no criteria are provided,
     * it will return all todos. Optionally, a project ID and a user ID can be specified to filter the todos.
     * It excludes todos of type "milestone".
     *
     * @param  int|null  $projectId  The ID of the project to filter the todos (optional).
     * @param  int|null  $userId  The ID of the user to filter the todos (optional).
     * @return array|false The retrieved todos as an array of associative arrays.
     *                     Returns false if an error occurs during retrieval.
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::VIEW, projectIdParam: 'projectId')]
    public function pollForNewAccountTodos(?int $projectId = null, ?int $userId = null): array|false
    {
        $todos = $this->ticketRepository->getAllBySearchCriteria(
            [
                'excludeType' => 'milestone',
                'currentProject' => $projectId,
                'users' => $userId,
            ],
            'date'
        );

        foreach ($todos as $key => $todo) {
            $todos[$key] = $this->prepareDatesForApiResponse($todo);
        }

        return $todos;
    }

    /**
     * Polls for updated account todos.
     *
     * @param  int|null  $projectId  The ID of the project (optional)
     * @param  int|null  $userId  The ID of the user (optional)
     * @return array|false An array of updated account todos or false if there was an error
     *
     * @api
     */
    #[RequiresPermission(TicketsPermissions::VIEW, projectIdParam: 'projectId')]
    public function pollForUpdatedAccountTodos(?int $projectId = null, ?int $userId = null): array|false
    {
        $todos = $this->ticketRepository->getAllBySearchCriteria(
            [
                'excludeType' => 'milestone',
                'currentProject' => $projectId,
                'users' => $userId,
            ],
            'date'
        );

        foreach ($todos as $key => $todo) {
            $todos[$key] = $this->prepareDatesForApiResponse($todo);
            $todos[$key]['id'] = $todo['id'].'-'.$todo['date'];
        }

        return $todos;
    }

    private function prepareDatesForApiResponse(array $todo)
    {

        if (dtHelper()->isValidDateString($todo['date'])) {
            $todo['date'] = dtHelper()->parseDbDateTime($todo['date'])->toIso8601ZuluString();
        } else {
            $todo['date'] = null;
        }

        if (dtHelper()->isValidDateString($todo['dateToFinish'])) {
            $todo['dateToFinish'] = dtHelper()->parseDbDateTime($todo['dateToFinish'])->toIso8601ZuluString();
        } else {
            $todo['dateToFinish'] = null;
        }

        if (dtHelper()->isValidDateString($todo['editFrom'])) {
            $todo['editFrom'] = dtHelper()->parseDbDateTime($todo['editFrom'])->toIso8601ZuluString();
        } else {
            $todo['editFrom'] = null;
        }

        if (dtHelper()->isValidDateString($todo['editTo'])) {
            $todo['editTo'] = dtHelper()->parseDbDateTime($todo['editTo'])->toIso8601ZuluString();
        } else {
            $todo['editTo'] = null;
        }

        return $todo;
    }
}

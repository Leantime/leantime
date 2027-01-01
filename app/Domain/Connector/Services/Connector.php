<?php

namespace Leantime\Domain\Connector\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Events\EventDispatcher;
use Leantime\Core\Exceptions\Contracts\LeantimeExceptionInterface;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Core\Language;
use Leantime\Core\Support\DateFields;
use Leantime\Domain\Auth\Models\Roles;
use Leantime\Domain\Connector\Events\ImportFieldsFilter;
use Leantime\Domain\Connector\Events\ItemsImported;
use Leantime\Domain\Connector\Models\ImportResult;
use Leantime\Domain\Connector\Repositories\ImportedItems;
use Leantime\Domain\Connector\Repositories\LeantimeEntities;
use Leantime\Domain\Goalcanvas\Repositories\Goalcanvas;
use Leantime\Domain\Ideas\Repositories\Ideas;
use Leantime\Domain\Notifications\Services\BulkNotifications;
use Leantime\Domain\Projects\Permissions\ProjectsPermissions;
use Leantime\Domain\Projects\Services\Projects;
use Leantime\Domain\Sprints\Services\Sprints;
use Leantime\Domain\Tickets\Services\Tickets;
use Leantime\Domain\Users\Services\Users;
use Ramsey\Uuid\Uuid;

class Connector
{
    /**
     * Key of a row's spreadsheet row number, when the provider knows it (a file whose headings
     * aren't on row 1, or with empty rows). Not a column: mapping never offers it.
     */
    public const ROW_KEY = '__sheetRow';

    /** Leantime fields several columns can be mapped to; their values are combined. */
    private const MULTI_COLUMN_FIELDS = ['tags'];

    /**
     * "Keep in the description" on the matching step: the column isn't a field, its values are
     * added to the end of each to-do's or milestone's description, one line per column.
     */
    public const KEEP_IN_DESCRIPTION = 'keepInDescription';

    /**
     * The column that names each row in the tool it came from (Jira's Issue key), as a field:
     * "importSourceKey:jira". It isn't saved on the to-do; the import remembers it with the
     * to-do (see ImportedItems), so the same file can update the to-dos later.
     */
    public const SOURCE_KEY = 'importSourceKey';

    /**
     * A column the check step adds when rows were imported before and the person chose to
     * update them: the id of the to-do each row made last time.
     */
    public const IMPORTED_ID = '__importedId';

    /**
     * The column with each row's id in the tool it came from (Jira's Issue id), as a field:
     * "importSourceRef:jira". Remembered with the key, so another Jira site's WEB-1 isn't taken
     * for this one's.
     */
    public const SOURCE_REF = 'importSourceRef';

    /**
     * What a row of a recognised tool's file is in its structure (set by the check step, see
     * ImportReview): "milestone" (a Jira epic imported as a milestone) or "subtask" (a Jira
     * sub-task whose parent is found).
     */
    public const ROW_KIND = '__kind';

    /**
     * The key a row of a file without a key column is linked by within one import: its sheet
     * row number (" row:12"). Only for links between rows of the same import; never remembered.
     * Starts with a space, which a file's own key never does (it is trimmed), so the two can't mix.
     */
    public const ROW_LINK = ' row:';

    /** The key of the row (a milestone in the same file) a to-do goes into. */
    public const MILESTONE_KEY = '__milestoneKey';

    /** The id of a milestone in Leantime a to-do goes into: an earlier import made it, or the row names it. */
    public const MILESTONE_ID = '__milestoneId';

    /**
     * The id of a milestone an earlier import made from the row's list (a Trello board's lists,
     * imported as milestones then, as statuses now): an update takes the to-do out of it, and only
     * out of it, so a milestone set by hand stays.
     */
    public const LEFT_MILESTONE = '__leftMilestone';

    /** The key of the row (a to-do in the same file) a subtask belongs to. */
    public const PARENT_KEY = '__parentKey';

    /** The id of a to-do an earlier import made, which a subtask belongs to. */
    public const PARENT_ID = '__parentId';

    /** The id of the project's sprint a row's sprint name names. */
    public const SPRINT_ID = '__sprintId';

    /** A sprint name the row's project doesn't have yet: the sprint is created when the person chooses so. */
    public const NEW_SPRINT = '__newSprint';

    /**
     * Starts a project cell the person chose to create on the check step ("Create “Website v2”"),
     * followed by the name. Until the import creates the project, its rows carry a stand-in
     * project id below 0 (one per name), so statuses, sprints and previews work as for a project
     * that exists. A new project gets Leantime's defaults for statuses and visibility.
     */
    public const NEW_PROJECT = '__newProject:';

    /** The name of the project the import creates for the row (see NEW_PROJECT). */
    public const NEW_PROJECT_NAME = '__newProjectName';

    /**
     * A status the import adds to the row's project, chosen on the check step: this prefix, the
     * kind it counts as (new, inprogress or done), a colon and the name, e.g.
     * "__newStatus:inprogress:Waiting on council". A project that has a status with the name by
     * then (a second import) gets no second one: its rows use it.
     */
    public const NEW_STATUS = '__newStatus:';

    /**
     * The new status a row gets (its NEW_STATUS value), kept apart from the status id the
     * review resolves: a file column named "status" holds that id after the review.
     */
    public const NEW_STATUS_CHOSEN = '__newStatusChosen';

    /** The kinds a new status can count as, as its value names them. */
    public const NEW_STATUS_KINDS = ['new', 'inprogress', 'done'];

    /**
     * Set on a row the tool archived (Trello's archived cards) by the check step, never by a file
     * (see REVIEW_KEYS): the row gets Leantime's Archived status, which every project has,
     * whatever its status cell says. Whether it counts as done is the project's own setting.
     */
    public const ARCHIVED = '__archived';

    /**
     * The columns whose value the person skipped on the check step for this row ("Skip for
     * now"), separated by SKIPPED_SEPARATOR: the to-do is imported without those values and
     * listed on the Done page to finish.
     */
    public const SKIPPED = '__skipped';

    /** Separates the columns in a row's SKIPPED value (a column heading can hold commas). */
    public const SKIPPED_SEPARATOR = "\x1f";

    /**
     * The columns skipped on a row, from its SKIPPED value. A column called "0" counts too.
     *
     * @param  array<string, mixed>  $row
     * @return array<int, string>
     */
    public static function skippedColumns(array $row): array
    {
        return array_values(array_filter(explode(self::SKIPPED_SEPARATOR, (string) ($row[self::SKIPPED] ?? '')), fn (string $column): bool => $column !== ''));
    }

    /**
     * What the file said in each column the person skipped (column => value): the to-do keeps
     * it in its description ("Status: Waiting for customer") until someone finishes it.
     */
    public const SKIPPED_FROM = '__skippedFrom';

    /** The tag a to-do gets for each skipped value, by Leantime field: how to find them later. */
    private const SKIPPED_TAGS = [
        'editorId' => 'label.import_tag_editorId',
        'status' => 'label.import_tag_status',
        'type' => 'label.import_tag_type',
        'priority' => 'label.import_tag_priority',
        'storypoints' => 'label.import_tag_storypoints',
    ];

    /**
     * The project an update row's to-do is in, when the row names none (no Project column, or
     * an empty cell): its statuses are the ones the row's status means, and its summary counts
     * the to-dos still to finish. Only a project the person importing can open. The row's own
     * projectId stays unset, so the to-do isn't moved.
     */
    public const STORED_PROJECT = '__storedProject';

    /**
     * Starts an Assigned To cell the person chose on the check step for someone who isn't on the
     * row's project team yet, followed by their email address: the import adds them to the team
     * (Projects::addUserToProject()) before it saves the row. Only for people who may edit
     * projects company-wide, as that method requires; for anyone else the row stays a question.
     */
    public const ADD_TO_TEAM = '__addToTeam:';

    /** Set on a row whose assignee the import adds to the project team first (see ADD_TO_TEAM). */
    public const JOINS_TEAM = '__joinsTeam';

    /** Row values only the check step sets: a column of the same name in a file is dropped. */
    public const REVIEW_KEYS = [self::JOINS_TEAM, self::IMPORTED_ID, self::ROW_KIND, self::MILESTONE_KEY, self::MILESTONE_ID, self::PARENT_KEY, self::PARENT_ID, self::SPRINT_ID, self::NEW_SPRINT, self::NEW_PROJECT_NAME, self::SKIPPED, self::SKIPPED_FROM, self::STORED_PROJECT, self::NEW_STATUS_CHOSEN, self::LEFT_MILESTONE, self::ARCHIVED];

    /** Days a new sprint lasts when none of its to-dos has a date to go by. */
    private const SPRINT_DAYS = 14;

    /**
     * The person's choices about a file's structure: "newSprints" create or leave, for sprint
     * names the projects don't have yet (see withChoices()).
     *
     * @var array<string, string>
     */
    private array $choices = [];

    /**
     * Sprints the reviewed rows name that their projects don't have yet (see newSprints()).
     *
     * @var array<int, array<string, array{name: string, projectId: int, rows: int, start: string, end: string}>>
     */
    private array $newSprints = [];

    /** @var array<int, array<string, int>> Sprint ids by lower-case name, per project. */
    private array $sprintsByName = [];

    /** @var array<int|string, int> Spreadsheet row number per record index of the rows being handled. */
    private array $sheetRows = [];

    /**
     * Leantime fields that hold a date or date-time.
     */
    public const DATE_FIELDS = ['date', 'dateToFinish', 'editFrom', 'editTo'];

    /**
     * Keys the review fills in on a row (the assignee's id, the project's id, the status id),
     * each with the field whose column fills it. A file column with the same name that isn't
     * mapped is dropped from the row, so its raw value can't be saved as one of them. One that
     * is mapped to another field is flagged: the row has one place for both values.
     */
    private const RESOLVED_KEYS = ['editorId' => 'editorId', 'projectId' => 'projectName', 'status' => 'status'];

    /**
     * User ids by email, looked up once per import: a file names the same people on many rows.
     *
     * @var array<string, int|false>
     */
    private array $userIdsByEmail = [];

    public function __construct(
        private readonly Users $userService,
        private readonly Projects $projectService,
        private readonly Tickets $ticketService,
        private readonly \Leantime\Domain\Tickets\Repositories\Tickets $ticketRepository,
        private readonly Goalcanvas $goalCanvasRepo,
        private readonly Ideas $ideaRepo,
        private Language $language,
        private ?ReviewedRows $reviewedRows = null,
        private ?ImportedItems $importedItems = null,
        private ?Sprints $sprintService = null,
    ) {
        $this->reviewedRows ??= new ReviewedRows;
    }

    /**
     * The person's choices about the file's structure, for the next parseValues():
     * "newSprints" => "create" or "leave" (sprint names the projects don't have yet), or "" when
     * not chosen yet. Not exposed over JSON-RPC: the import pages and tools set it.
     *
     * @param  array<string, string>  $choices
     */
    public function withChoices(array $choices): void
    {
        $this->choices = array_map(strval(...), $choices);
    }

    /**
     * The sprints the reviewed rows name that their projects don't have yet, with the dates they
     * would get (from their to-dos' dates) and how many rows go into each.
     *
     * @return array<int, array{name: string, projectId: int, project: string, rows: int, start: string, end: string}>
     */
    public function newSprints(): array
    {
        $list = [];
        foreach ($this->newSprints as $projectId => $sprints) {
            foreach ($sprints as $sprint) {
                $list[] = $sprint + ['project' => $this->projectNames[$projectId] ?? (string) $projectId];
            }
        }

        return $list;
    }

    /**
     * The projects the reviewed rows go into that the import creates (the person chose "Create"
     * for a project name Leantime doesn't have), with how many rows go into each.
     *
     * @return array<int, array{name: string, rows: int}>
     */
    public function newProjects(): array
    {
        return array_values($this->newProjects);
    }

    /**
     * The milestone names of the reviewed rows that aren't linked: the row's project has no
     * milestone with the name, or more than one. With how many rows name each.
     *
     * @return array<int, array{name: string, project: string, rows: int}>
     */
    public function unlinkedMilestones(): array
    {
        return array_values($this->unlinkedMilestones);
    }

    /**
     * To-dos and milestones an earlier import made from these keys (Jira's Issue keys of rows'
     * parents that aren't in the file): "WEB-1" => id and whether it's a milestone. Only keys
     * that name exactly one item that still exists. Not exposed over JSON-RPC.
     *
     * @param  string  $source  The source, e.g. "jira".
     * @param  array<int, string>  $keys
     * @return array<string, array{id: int, milestone: bool}>
     */
    public function importedParents(string $source, array $keys): array
    {
        $keys = array_values(array_unique(array_filter(array_map(trim(...), $keys), fn (string $key): bool => $key !== '')));
        if ($keys === []) {
            return [];
        }

        $single = array_filter($this->importedItems()->itemsByKeys($source, 'Ticket', $keys), fn (array $items): bool => count($items) === 1);
        // Read for all of them at once, not one by one.
        $stored = $single === [] ? [] : $this->ticketRepository->getTicketsTypeAndProject(array_map(fn (array $items): int => (int) $items[0]['id'], array_values($single)));

        $parents = [];
        foreach ($single as $key => $items) {
            $id = (int) $items[0]['id'];
            if (isset($stored[$id])) {
                $parents[(string) $key] = ['id' => $id, 'milestone' => $stored[$id]['type'] === 'milestone'];
            }
        }

        return $parents;
    }

    private function sprints(): Sprints
    {
        return $this->sprintService ??= app()->make(Sprints::class);
    }

    /**
     * The to-dos and milestones imported from a source before, for the keys a file has:
     * "WEB-1" => 2140.
     *
     * A key matches only when the item's id in the other tool matches too, when the file has
     * one (Jira's Issue id: two Jira sites can both have a WEB-1). A key that points to more
     * than one item (the issue was imported as new twice) is left out: which one to update
     * isn't clear. Only items that still exist count; a deleted one is imported as new again.
     * The item must be what the row becomes this time: a milestone for the keys in
     * $milestoneKeys (epics the person brings in as milestones), a to-do for the others. An
     * epic that came in as a to-do before and as a milestone now (or the other way round) is
     * imported as new.
     *
     * @param  string  $source  The source, e.g. "jira".
     * @param  array<string, string|null>  $refsByKey  The file's keys, each with its id in the other tool or null.
     * @param  array<int, string>  $milestoneKeys  Keys of the rows that become milestones.
     * @return array<string, int> Key => to-do or milestone id.
     */
    public function importedBefore(string $source, array $refsByKey, array $milestoneKeys = []): array
    {
        $milestoneKeys = array_fill_keys(array_map(strval(...), $milestoneKeys), true);
        $refsByKey = array_filter($refsByKey, fn ($ref, $key): bool => trim((string) $key) !== '', ARRAY_FILTER_USE_BOTH);
        $known = $this->importedItems()->itemsByKeys($source, 'Ticket', array_map(strval(...), array_keys($refsByKey)));

        // What each earlier item is now, read for all of them at once: the review runs on every
        // check-step request, and a re-import of 1,000 rows would otherwise read them one by one.
        $itemIds = [];
        foreach ($known as $items) {
            foreach ($items as $item) {
                $itemIds[(int) $item['id']] = true;
            }
        }
        $stored = $itemIds === [] ? [] : $this->ticketRepository->getTicketsTypeAndProject(array_keys($itemIds));
        $userId = (int) session('userdata.id');
        $canOpen = [];
        // A to-do (or milestone) that still exists, in a project the person can open.
        $updatable = function (int $id, bool $milestone) use ($stored, $userId, &$canOpen): bool {
            if (! isset($stored[$id]) || ($stored[$id]['type'] === 'milestone') !== $milestone) {
                return false;
            }
            $projectId = $stored[$id]['projectId'];

            return $canOpen[$projectId] ??= $this->projectService->isUserAssignedToProject($userId, $projectId);
        };

        $found = [];
        foreach ($refsByKey as $key => $ref) {
            $ref = $ref !== null && trim($ref) !== '' ? trim($ref) : null;
            $ids = [];
            foreach ($known[(string) $key] ?? [] as $item) {
                if ($ref === null || $item['ref'] === null || $item['ref'] === $ref) {
                    $ids[$item['id']] = true;
                }
            }
            $milestone = isset($milestoneKeys[(string) $key]);
            $ids = array_keys(array_filter($ids, fn ($yes, $id) => $updatable((int) $id, $milestone), ARRAY_FILTER_USE_BOTH));
            if (count($ids) === 1) {
                $found[(string) $key] = $ids[0];
            }
        }

        return $found;
    }

    /**
     * The repository of where imported items came from, made when first needed.
     */
    private function importedItems(): ImportedItems
    {
        return $this->importedItems ??= app()->make(ImportedItems::class);
    }

    /**
     * What Leantime needs from a file of one entity, as the checklist of the matching step.
     * The required items are exactly the columns the review requires (requiredColumnFlags),
     * plus the project of to-dos and milestones, which can also be chosen for all rows.
     * Each item: the Leantime fields that satisfy it (any one of them), its name, whether the
     * import needs it, a one-line hint, and whether the project picker satisfies it.
     *
     * @param  string  $entity  Entity key.
     * @return array<int, array{fields: array<int, string>, label: string, required: bool, hint: string, picker: bool}>
     */
    public function getEntityGuide(string $entity): array
    {
        $items = match ($entity) {
            'tickets' => [
                [['headline'], true, 'text.import_guide_title'],
                [['projectName'], true, 'text.import_guide_project', null, true],
                [['editorId'], false, 'text.import_guide_assignee'],
                [['priority'], false, 'text.import_guide_priority'],
                [['status'], false, 'text.import_guide_status'],
                [['dateToFinish', 'editFrom', 'editTo', 'date'], false, 'text.import_guide_dates', 'label.import_guide_dates'],
                [['planHours', 'hourRemaining'], false, 'text.import_guide_hours', 'label.import_guide_hours'],
            ],
            'milestones' => [
                [['headline'], true, 'text.import_guide_title'],
                [['editFrom'], true, 'text.import_guide_dates'],
                [['editTo'], true, 'text.import_guide_dates'],
                [['projectName'], true, 'text.import_guide_project', null, true],
                [['editorId'], false, 'text.import_guide_assignee'],
                [['status'], false, 'text.import_guide_status'],
            ],
            'projects' => [
                [['name'], true, 'text.import_guide_project_name'],
                [['clientId'], true, 'text.import_guide_client'],
                [['assignedUsers'], false, 'text.import_guide_assigned_users'],
                [['psettings'], false, 'text.import_guide_permissions'],
            ],
            'users' => [
                [['user'], true, 'text.import_guide_email'],
                [['firstname'], true, 'text.import_guide_first_name'],
                [['role'], true, 'text.import_guide_role'],
                [['sendInvite'], true, 'text.import_guide_send_invite'],
            ],
            'ideas' => [
                [['description'], true, 'text.import_guide_title'],
                [['data'], true, 'text.import_guide_idea_description'],
                [['canvasId'], true, 'text.import_guide_idea_board'],
                [['author'], false, 'text.import_guide_author'],
            ],
            'goals' => [
                [['title'], true, 'text.import_guide_title'],
                [['canvasId'], true, 'text.import_guide_goal_board'],
                [['startValue'], true, 'text.import_guide_goal_values'],
                [['currentValue'], true, 'text.import_guide_goal_values'],
                [['endValue'], true, 'text.import_guide_goal_values'],
            ],
            default => [],
        };

        return array_map(fn (array $item): array => [
            'fields' => $item[0],
            'label' => isset($item[3]) ? $this->language->__($item[3]) : $this->fieldName($entity, $item[0][0]),
            'required' => $item[1],
            'hint' => $this->language->__($item[2]),
            'picker' => $item[4] ?? false,
        ], $items);
    }

    /**
     * The column matches of the matching step's form: each field_* value is "column|field".
     * Other form values (the project, choices from the check step) are not matches.
     *
     * @param  array<string, mixed>  $postParams  The posted form.
     * @return array<int, array{sourceField: string, leantimeField: string}>
     */
    public function getFieldMappings($postParams)
    {
        $fields = [];
        foreach ($postParams as $name => $fieldmapping) {
            if (! str_starts_with((string) $name, 'field_') || ! is_string($fieldmapping) || ! str_contains($fieldmapping, '|')) {
                continue;
            }

            // The heading may itself contain "|"; the field key never does.
            $split = strrpos($fieldmapping, '|');
            $fields[] = ['sourceField' => substr($fieldmapping, 0, $split), 'leantimeField' => substr($fieldmapping, $split + 1)];
        }

        return $fields;
    }

    /** The entity being reviewed; stored with the reviewed rows so the import uses the same one. */
    private string $reviewedEntity = '';

    /** Whether the review keeps its rows for the import page's import step (see parseValues()). */
    private bool $keepForImport = true;

    /** The project chosen for new rows that don't name one, or null when none was chosen. */
    private ?int $defaultProjectId = null;

    /** @var array<int, string> Project names by id, for messages. */
    private array $projectNames = [];

    /**
     * Projects the reviewed rows go into that the import creates: stand-in id (below 0) =>
     * name and how many rows go into it.
     *
     * @var array<int, array{name: string, rows: int}>
     */
    private array $newProjects = [];

    /** @var array<string, array<int, int>>|null Ids of active people by lower-case full name. */
    private ?array $peopleByName = null;

    /** @var array<string, int> Row number of each row message of the review, for listing them in row order. */
    private array $flagRows = [];

    /** @var array<int, array<string, array<int, string>>> Short messages per row number and column of the file. */
    private array $cellProblems = [];

    /** @var array<string, true> Review messages that are about one cell (shown in that cell). */
    private array $cellMessages = [];

    /** @var array<string, array<string, array<string, array<int, int>>>> Fixable problems: column => message key => cell value => row numbers. */
    private array $fixableCells = [];

    /** An unknown status: not a problem (the starting status is used), but a choice on the check step. */
    public const UNKNOWN_STATUS = 'status_unknown';

    /** Date formats of other tools' exports, tried when the user's format and the standard ones don't fit. */
    private const EXPORT_DATE_FORMATS = ['d/M/y g:i A', 'd/M/y H:i', 'd/M/y'];

    /**
     * The usual status of each kind, preferred when a status is chosen by kind: its language key
     * (how the default statuses are stored) and its English name.
     */
    private const USUAL_STATUSES = [
        'NEW' => ['status.new', 'New'],
        'INPROGRESS' => ['status.in_progress', 'In Progress'],
        'DONE' => ['status.done', 'Done'],
    ];

    /** Whether the person importing may add people to project teams (see canAddToTeams()). */
    private ?bool $canAddToTeams = null;

    /** @var array<int, array<int|string, mixed>> Status labels by project id. */
    private array $statusLabelsByProject = [];

    /** Row messages one choice can fix for every row with the same value (see ReviewFixes). */
    public const FIXABLE_PROBLEMS = [
        'notification.import_row_unknown_person',
        'notification.import_row_unknown_email',
        'notification.import_row_person_ambiguous',
        'notification.import_row_assignee_not_on_team',
        'notification.import_row_unknown_project',
        'notification.import_row_project_is_container',
        'notification.import_row_project_empty',
        'notification.import_row_invalid_priority',
        'notification.import_row_invalid_type',
        'notification.import_row_invalid_effort',
    ];

    /** @var array<string, array{name: string, project: string, rows: int}> Milestone names no milestone matches (see unlinkedMilestones()). */
    private array $unlinkedMilestones = [];

    /** @var array<int|string, array<string, mixed>> The rows as the last review read them (ids resolved, values normalised). */
    private array $reviewedValues = [];

    /**
     * Reviews the mapped rows of one import and, when nothing is flagged and $keepForImport
     * is true, stores them for the import page's import step.
     *
     * reviewedValues() holds the reviewed rows either way. An assistant's tool imports from
     * those in the same request, so it keeps nothing: its requests have no lasting session,
     * so a stored copy would stay on disk until the daily cleanup.
     *
     * @param  array  $fields  Column mappings (sourceField, leantimeField).
     * @param  array  $values  Rows from the file.
     * @param  string  $entity  Entity key (tickets, projects, users, ideas, goals, milestones).
     * @param  int|null  $defaultProjectId  Project for new to-dos and milestones whose row names none.
     * @param  bool  $keepForImport  Store the rows for the import page's import step (and clear what an earlier review stored).
     * @return array|false The review flags, or false for an unknown entity.
     */
    public function parseValues($fields, $values, $entity, ?int $defaultProjectId = null, bool $keepForImport = true)
    {
        $this->reviewedEntity = (string) $entity;
        $this->keepForImport = $keepForImport;
        $this->flagRows = [];
        $this->cellProblems = [];
        $this->cellMessages = [];
        $this->fixableCells = [];
        $this->reviewedValues = [];
        $this->unlinkedMilestones = [];
        $this->setDefaultProject($defaultProjectId);
        $this->rememberSheetRows($values);
        $values = $this->withSkippedCellsEmpty($fields, $values);

        $flags = match ($entity) {
            'tickets' => $this->parseTickets($fields, $values),
            'projects' => $this->parseProjects($fields, $values),
            'users' => $this->parseUsers($fields, $values),
            'ideas' => $this->parseIdeas($fields, $values),
            'goals' => $this->parseGoals($fields, $values),
            'milestones' => $this->parseMilestones($fields, $values),
            default => false,
        };

        if ($flags === false) {
            return false;
        }
        $flags = $this->inRowOrder(array_values($flags));

        // A field takes one value, so it can't come from two columns: only the first column was
        // checked, and the last one would be saved. A column named like a key the review fills in
        // can only feed that key's field. Nothing is stored for import.
        $mappingFlags = array_merge(
            $this->mappedTwiceFlags($fields, (string) $entity),
            $this->reservedColumnFlags($fields, (string) $entity)
        );
        if ($mappingFlags !== []) {
            if ($this->keepForImport) {
                $this->reviewedRows->forget();
            }

            return array_merge($mappingFlags, $flags);
        }

        return $flags;
    }

    /**
     * Flags a to-do or milestone column named editorId, projectId or status that is mapped to
     * another field than the one that fills it. The review writes the resolved assignee, project
     * or status under that name, so the column's own value would be overwritten, or, where
     * nothing overwrites it, be saved as the assignee, project or status.
     *
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields  Column mappings.
     * @param  string  $entity  The entity, for the fields' names.
     * @return array<int, string>
     */
    private function reservedColumnFlags(array $fields, string $entity): array
    {
        if (! in_array($entity, ['tickets', 'milestones'], true)) {
            return [];
        }

        $fieldNames = app()->make(LeantimeEntities::class)->availableLeantimeEntities[$entity]['fields'] ?? [];

        $flags = [];
        foreach ($fields as $item) {
            $ownField = self::RESOLVED_KEYS[$item['sourceField']] ?? null;
            if ($ownField !== null && $item['leantimeField'] !== $ownField) {
                $flags[] = sprintf(
                    $this->language->__('notification.import_reserved_column'),
                    $item['sourceField'],
                    $fieldNames[$ownField]['name'] ?? $ownField,
                    $fieldNames[$item['leantimeField']]['name'] ?? $item['leantimeField']
                );
            }
        }

        return $flags;
    }

    /**
     * Flags every field, other than the ones that combine values (Tags), that more than one
     * column is mapped to.
     *
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields
     * @param  string  $entity  The entity, for the fields' names.
     * @return array<int, string>
     */
    private function mappedTwiceFlags(array $fields, string $entity): array
    {
        $fieldNames = app()->make(LeantimeEntities::class)->availableLeantimeEntities[$entity]['fields'] ?? [];

        $columns = [];
        foreach ($fields as $item) {
            $columns[$item['leantimeField']][] = $item['sourceField'];
        }

        $flags = [];
        foreach ($columns as $leantimeField => $sourceFields) {
            // Sprint: Jira repeats it for every sprint an issue was in; the last one with a value counts.
            if (count($sourceFields) > 1 && ! in_array($leantimeField, [...self::MULTI_COLUMN_FIELDS, self::KEEP_IN_DESCRIPTION, 'sprint'], true)
                && ! str_starts_with((string) $leantimeField, ImportFieldsFilter::PLUGIN_PREFIX)) {
                $flags[] = sprintf(
                    $this->language->__('notification.import_mapped_twice'),
                    $fieldNames[$leantimeField]['name'] ?? $leantimeField,
                    implode(', ', $sourceFields)
                );
            }
        }

        return $flags;
    }

    /**
     * Remembers the spreadsheet row number of each record, for messages.
     *
     * @param  array<int|string, mixed>  $values  Rows, keyed as they will be looped over.
     */
    private function rememberSheetRows(array $values): void
    {
        $this->sheetRows = [];
        foreach ($values as $index => $row) {
            if (is_array($row) && isset($row[self::ROW_KEY]) && is_numeric($row[self::ROW_KEY])) {
                $this->sheetRows[$index] = (int) $row[self::ROW_KEY];
            }
        }
    }

    /**
     * Drops file columns named like a key the review fills in (editorId, projectId, status)
     * that aren't mapped: an unmapped column is never imported, and its raw value would
     * otherwise be saved as the assignee, project or status.
     *
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields  Column mappings.
     * @param  array<int|string, array<string, mixed>>  $values  Rows from the file.
     * @return array<int|string, array<string, mixed>>
     */
    private function withoutUnmappedResolvedKeys(array $fields, array $values): array
    {
        $sources = array_column($fields, 'sourceField');
        foreach ($values as &$row) {
            foreach (array_keys(self::RESOLVED_KEYS) as $key) {
                if (! in_array($key, $sources, true)) {
                    unset($row[$key]);
                }
            }
        }
        unset($row);

        return $values;
    }

    /**
     * Reviews to-do rows: required columns, people, projects, statuses, types, priorities,
     * numbers, dates and team membership. Each problem is reported with its spreadsheet row.
     *
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields  Column mappings.
     * @param  array<int, array<string, mixed>>  $values  Rows from the file.
     * @return array<int, string> What the review found; empty when the rows can be imported.
     */
    private function parseTickets($fields, $values)
    {
        $values = $this->withoutUnmappedResolvedKeys($fields, $values);
        $flags = $this->requiredColumnFlags($fields, 'tickets', ['headline']);

        $matchingSourceField = $this->columnFor($fields, 'editorId');
        $matchingIdField = $this->columnFor($fields, 'id');

        array_push($flags, ...$this->titleFlags($fields, $values, $matchingIdField));
        array_push($flags, ...$this->assigneeFlags($fields, $values, $matchingIdField));
        array_push($flags, ...$this->projectFlags($fields, $values, $matchingIdField));
        // Updates that name no project: their to-do's project, for statuses and the team check.
        // The row's own projectId stays unset, so the to-do isn't moved.
        $this->addStoredProjects($values, $matchingIdField);

        $this->resolveStatuses($fields, $values);
        $this->linkMilestonesByName($fields, $values);

        // Every mapped date column is checked, not only the first one.
        array_push($flags, ...$this->dateFlags($fields, $values));

        // Type: only the to-do types Leantime has. Subtasks need a parent, which a file can't
        // name yet, so they can't be imported.
        $matchingTypeField = '';
        foreach ($fields as $item) {
            if ($item['leantimeField'] === 'type') {
                $matchingTypeField = $item['sourceField'];
                break;
            }
        }

        if ($matchingTypeField !== '') {
            $validTypes = $this->importableTicketTypes();
            foreach ($values as $index => $typeRow) {
                // An epic imported as a milestone, or a sub-task with its parent: the check step set what it is.
                if (! empty($typeRow[self::ROW_KIND])) {
                    continue;
                }
                $type = strtolower(trim((string) ($typeRow[$matchingTypeField] ?? '')));
                if ($type !== '' && ! in_array($type, $validTypes, true)) {
                    $flags[] = $this->cellFlag($matchingTypeField, 'notification.import_row_invalid_type', $this->rowNumber($index), $typeRow[$matchingTypeField], implode(', ', $validTypes));
                }
            }
        }

        // Assignees must be on the project's team, or the save fails at import time. Checking it
        // here shows the problem on the review step, before anything is written. Like the ticket
        // service, only a new assignee is checked: an update that keeps a to-do's assignee saves
        // even if that person has left the team since.
        $onTeam = [];
        foreach ($values as $index => $teamRow) {
            $editorId = (int) ($teamRow['editorId'] ?? 0);
            $projectId = $this->projectOf($teamRow);
            if ($editorId <= 0 || $projectId <= 0) {
                continue;
            }

            // Once per person and project: a file repeats them on many rows.
            if ($onTeam[$editorId.':'.$projectId] ??= $this->projectService->isUserAssignedToProject($editorId, $projectId)) {
                continue;
            }
            // Chosen to join the team: the import adds them first, if the person importing may.
            if (! empty($teamRow[self::JOINS_TEAM]) && $this->canAddToTeams()) {
                continue;
            }

            $ticketId = $matchingIdField !== '' ? trim((string) ($teamRow[$matchingIdField] ?? '')) : '';
            if ($this->isWholeId($ticketId)) {
                $existing = $this->ticketRepository->getTicket((int) $ticketId);
                if ($existing && (int) ($existing->editorId ?? 0) === $editorId) {
                    continue;
                }
            }

            $flags[] = $this->cellFlag(
                $matchingSourceField,
                'notification.import_row_assignee_not_on_team',
                $this->rowNumber($index),
                $matchingSourceField !== '' ? (string) ($teamRow[$matchingSourceField] ?? $editorId) : (string) $editorId,
                // A project the row doesn't name (an update's own project) is read by its name here.
                $this->projectNames[$projectId] ??= (string) ($this->projectService->getProjectName($projectId) ?: $projectId)
            );
        }

        // Storypoints/Effort Field Validation
        // Only a fixed set of values is renderable (see Tickets repository efforts).
        // An out-of-range value (e.g. "4") imports fine but later crashes ticket/dashboard views.
        $matchingStorypointsField = '';
        foreach ($fields as $item) {
            if ($item['leantimeField'] === 'storypoints') {
                $matchingStorypointsField = $item['sourceField'];
                break;
            }
        }

        if ($matchingStorypointsField !== '') {
            // Cast keys to strings: PHP coerces numeric-string array keys (e.g. '1')
            // to ints, which would break the strict comparison below against the
            // string CSV value.
            $validStorypoints = array_map(strval(...), array_keys($this->ticketService->getEffortLabels()));
            foreach ($values as $index => $effortRow) {
                $storypoints = trim((string) ($effortRow[$matchingStorypointsField] ?? ''));
                // Number fields come as "3.0" from Jira: read them as the effort they are.
                if (is_numeric($storypoints)) {
                    $storypoints = (string) (0 + $storypoints);
                    $values[$index][$matchingStorypointsField] = $storypoints;
                }
                if ($storypoints !== '' && ! in_array($storypoints, $validStorypoints, true)) {
                    $flags[] = $this->cellFlag($matchingStorypointsField, 'notification.import_row_invalid_effort', $this->rowNumber($index), $storypoints, implode(', ', $validStorypoints));
                }
            }
        }

        array_push($flags, ...$this->priorityFlags($fields, $values));
        array_push($flags, ...$this->numberFlags($fields, $values, 'tickets', ['planHours', 'hourRemaining']));
        array_push($flags, ...$this->sprintFlags($fields, $values));

        $this->cacheSerializedFieldValues($fields, $values, $flags);

        return $flags;
    }

    /**
     * Reads the Sprint column by name: a sprint of the row's project with that name (or id) is
     * the row's sprint. Jira repeats the column for every sprint an issue was in; the last one
     * with a value is where the work ended. Names the project doesn't have yet are listed (see
     * newSprints()); the person chooses whether they are created, and until they do, nothing can
     * be imported.
     *
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields  Column mappings.
     * @param  array<int, array<string, mixed>>  $values  Rows; each gets its sprint id or new sprint name.
     * @return array<int, string> The question, while new sprints aren't decided on.
     */
    private function sprintFlags(array $fields, array &$values): array
    {
        $this->newSprints = [];
        $columns = array_values(array_map(fn (array $item) => $item['sourceField'], array_filter($fields, fn (array $item): bool => $item['leantimeField'] === 'sprint')));
        if ($columns === []) {
            return [];
        }

        $choice = $this->choices['newSprints'] ?? '';
        foreach ($values as $index => &$row) {
            unset($row[self::SPRINT_ID], $row[self::NEW_SPRINT]);
            $name = '';
            foreach ($columns as $column) {
                $cell = trim((string) ($row[$column] ?? ''));
                $name = $cell !== '' ? $cell : $name;
            }
            // A project the import creates (below 0) has no sprints yet: all of its sprints are new.
            $projectId = $this->projectOf($row);
            if ($name === '' || $projectId === 0) {
                continue;
            }

            $sprintId = $projectId > 0 ? $this->sprintIdByName($projectId, $name) : null;
            if ($sprintId !== null) {
                $row[self::SPRINT_ID] = $sprintId;

                continue;
            }

            $this->newSprints[$projectId][mb_strtolower($name)] ??= ['name' => $name, 'projectId' => $projectId, 'rows' => 0, 'start' => '', 'end' => ''];
            $this->newSprints[$projectId][mb_strtolower($name)]['rows']++;
            if ($choice !== 'leave') {
                $row[self::NEW_SPRINT] = $name;
            }
        }
        unset($row);

        if ($this->newSprints === []) {
            return [];
        }

        // Their dates: from the to-dos that go into them (shown on the check step, set at import).
        $dates = $this->newSprintDates($fields, $values);
        foreach ($this->newSprints as $projectId => &$sprints) {
            foreach ($sprints as $lowerName => &$sprint) {
                $sprint['start'] = $dates[$projectId][$lowerName]['start'] ?? '';
                $sprint['end'] = $dates[$projectId][$lowerName]['end'] ?? '';
            }
            unset($sprint);
        }
        unset($sprints);

        if (! in_array($choice, ['create', 'leave'], true)) {
            $count = count($this->newSprints(), COUNT_NORMAL);

            return [$this->flag($count === 1 ? 'text.import_sprints_choose_one' : 'text.import_sprints_choose', $count)];
        }

        return [];
    }

    /**
     * The id of a project's sprint by its name (case doesn't matter) or by its id.
     */
    private function sprintIdByName(int $projectId, string $name): ?int
    {
        if (! isset($this->sprintsByName[$projectId])) {
            $this->sprintsByName[$projectId] = [];
            foreach ($this->sprints()->getAllSprints($projectId) as $sprint) {
                $this->sprintsByName[$projectId][mb_strtolower(trim((string) $sprint->name))] ??= (int) $sprint->id;
                $this->sprintsByName[$projectId]['#'.(int) $sprint->id] = (int) $sprint->id;
            }
        }

        return $this->sprintsByName[$projectId][mb_strtolower($name)]
            ?? (is_numeric($name) ? ($this->sprintsByName[$projectId]['#'.(int) $name] ?? null) : null);
    }

    /**
     * The dates of the sprints rows name that don't exist yet, from the to-dos that go into
     * them: from the earliest work start (or creation date) to the latest due date (or work
     * end). Without dates, two weeks from today; an end before the start is two weeks after it.
     *
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields  Column mappings.
     * @param  array<int, array<string, mixed>>  $rows  Rows with NEW_SPRINT set.
     * @return array<int, array<string, array{start: string, end: string}>> Y-m-d dates by project and lower-case name.
     */
    private function newSprintDates(array $fields, array $rows): array
    {
        $starts = array_filter([$this->columnFor($fields, 'editFrom'), $this->columnFor($fields, 'date')]);
        $ends = array_filter([$this->columnFor($fields, 'dateToFinish'), $this->columnFor($fields, 'editTo')]);
        $read = function (array $row, array $columns): ?CarbonImmutable {
            foreach ($columns as $column) {
                $cell = trim((string) ($row[$column] ?? ''));
                if ($cell === '') {
                    continue;
                }
                try {
                    return $this->parseImportDate($cell);
                } catch (\Exception) {
                    continue;
                }
            }

            return null;
        };

        $span = [];
        foreach ($rows as $row) {
            $name = (string) ($row[self::NEW_SPRINT] ?? $this->lastSprintName($fields, $row));
            $projectId = $this->projectOf($row);
            if ($name === '' || $projectId === 0) {
                continue;
            }
            $key = mb_strtolower($name);
            $span[$projectId][$key] ??= ['start' => null, 'end' => null];
            $start = $read($row, $starts);
            $end = $read($row, $ends);
            if ($start !== null && ($span[$projectId][$key]['start'] === null || $start->lt($span[$projectId][$key]['start']))) {
                $span[$projectId][$key]['start'] = $start;
            }
            if ($end !== null && ($span[$projectId][$key]['end'] === null || $end->gt($span[$projectId][$key]['end']))) {
                $span[$projectId][$key]['end'] = $end;
            }
        }

        $dates = [];
        foreach ($span as $projectId => $sprints) {
            foreach ($sprints as $key => $dateSpan) {
                $start = $dateSpan['start'] ?? ($dateSpan['end'] !== null ? $dateSpan['end']->subDays(self::SPRINT_DAYS - 1) : dtHelper()->userNow());
                $end = $dateSpan['end'] !== null && $dateSpan['end']->gte($start) ? $dateSpan['end'] : $start->addDays(self::SPRINT_DAYS - 1);
                $dates[$projectId][$key] = ['start' => $start->format('Y-m-d'), 'end' => $end->format('Y-m-d')];
            }
        }

        return $dates;
    }

    /**
     * The last sprint name a row's Sprint columns hold, or "".
     *
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields
     * @param  array<string, mixed>  $row
     */
    private function lastSprintName(array $fields, array $row): string
    {
        $name = '';
        foreach ($fields as $item) {
            if ($item['leantimeField'] === 'sprint') {
                $cell = trim((string) ($row[$item['sourceField']] ?? ''));
                $name = $cell !== '' ? $cell : $name;
            }
        }

        return $name;
    }

    private function parseProjects($fields, $values)
    {
        $matchingProjectNameSourceField = '';
        $matchingClientIdSourceField = '';
        $matchingUsersSourceField = '';
        $flags = [];

        foreach ($fields as $item) {
            if ($item['leantimeField'] === 'name') {
                $matchingProjectNameSourceField = $item['sourceField'];
            }
            if ($item['leantimeField'] === 'clientId') {
                $matchingClientIdSourceField = $item['sourceField'];
            }
            if ($item['leantimeField'] === 'assignedUsers') {
                $matchingUsersSourceField = $item['sourceField'];
            }
        }
        if ($matchingUsersSourceField !== '') {
            foreach ($values as $index => $row) {
                $emails = explode(',', $row[$matchingUsersSourceField]);
                $users = [];

                foreach ($emails as $email) {
                    if (trim($email) === '') {
                        continue;
                    }
                    $user = $this->userService->getUserByEmail(trim($email));
                    if ($user) {
                        $users[] = $user;
                    } else {
                        $flags[] = $this->cellFlag($matchingUsersSourceField, 'notification.import_row_unknown_email', $this->rowNumber($index), trim($email));
                    }
                }
                $row[$matchingUsersSourceField] = $users;
            }
        }

        array_push($flags, ...$this->requiredColumnFlags($fields, 'projects', ['name', 'clientId']));

        $this->cacheSerializedFieldValues($fields, $values, $flags);

        return $flags;
    }

    private function parseUsers($fields, $values)
    {
        $matchingUsernameSourceField = '';
        $matchingRoleSourceField = '';
        $matchingSendInviteSourceField = '';
        $matchingFirstNameSourceField = '';
        $flags = [];

        foreach ($fields as $item) {
            if ($item['leantimeField'] === 'firstname') {
                $matchingFirstNameSourceField = $item['sourceField'];
            }
            if ($item['leantimeField'] === 'user') {
                $matchingUsernameSourceField = $item['sourceField'];
            }
            if ($item['leantimeField'] === 'role') {
                $matchingRoleSourceField = $item['sourceField'];
            }
            if ($item['leantimeField'] === 'sendInvite') {
                $matchingSendInviteSourceField = $item['sourceField'];
            }
        }

        if ($matchingSendInviteSourceField !== '' && $matchingUsernameSourceField !== '' && $matchingRoleSourceField !== '' && $matchingFirstNameSourceField !== '') {
            foreach ($values as $index => &$row) {
                if (strtolower($row[$matchingSendInviteSourceField]) == 'yes') {
                    $row['sendInvite'] = true;
                } elseif (strtolower($row[$matchingSendInviteSourceField]) == 'no') {
                    $row['sendInvite'] = false;
                } else {
                    $flags[] = $this->cellFlag($matchingSendInviteSourceField, 'notification.import_row_yes_or_no', $this->rowNumber($index), $row[$matchingSendInviteSourceField], $this->fieldName('users', 'sendInvite'));
                }
                if (str_contains($row[$matchingUsernameSourceField], '@')) {
                    $user = $this->userService->getUserByEmail(
                        email: trim($row[$matchingUsernameSourceField]),
                        status: ''
                    );
                    if ($user) {
                        $row['id'] = $user['id'];
                    }
                } else {
                    $flags[] = $this->cellFlag($matchingUsernameSourceField, 'notification.import_row_not_an_email', $this->rowNumber($index), $row[$matchingUsernameSourceField]);
                }
                $rolesKey = array_search(
                    strtolower(trim($row[$matchingRoleSourceField])),
                    Roles::getRoles()
                );
                if (! $rolesKey) {
                    $flags[] = $this->cellFlag($matchingRoleSourceField, 'notification.import_row_invalid_role', $this->rowNumber($index), $row[$matchingRoleSourceField], implode(', ', Roles::getRoles()));
                } else {
                    $row[$matchingRoleSourceField] = $rolesKey;
                }
            }
        }
        unset($row);
        array_push($flags, ...$this->requiredColumnFlags($fields, 'users', ['user', 'firstname', 'role', 'sendInvite']));

        $this->cacheSerializedFieldValues($fields, $values, $flags);

        return $flags;
    }

    private function parseIdeas($fields, $values)
    {

        $matchingAuthorSourceField = '';
        $matchingCanvasIdSourceField = '';
        $matchingDataSourceField = '';
        $matchingDescriptionSourceField = '';
        $flags = [];

        foreach ($fields as $item) {
            if ($item['leantimeField'] === 'author') {
                $matchingAuthorSourceField = $item['sourceField'];
            }
            if ($item['leantimeField'] === 'canvasId') {
                $matchingCanvasIdSourceField = $item['sourceField'];
            }
            if ($item['leantimeField'] === 'description') {
                $matchingDescriptionSourceField = $item['sourceField'];
            }
            if ($item['leantimeField'] === 'data') {
                $matchingDataSourceField = $item['sourceField'];
            }
        }

        if ($matchingAuthorSourceField !== '') {
            foreach ($values as $index => &$row) {
                $person = trim((string) ($row[$matchingAuthorSourceField] ?? ''));
                $found = $person === '' ? (int) session('userdata.id') : $this->findPerson($person);
                if (is_int($found)) {
                    $row['author'] = $found;
                } else {
                    $flags[] = $this->cellFlag($matchingAuthorSourceField, $found, $this->rowNumber($index), $person);
                }
            }
            unset($row);
        } else {
            $id = session('userdata.id');
            foreach ($values as &$row) {
                $row['author'] = $id;
            }
        }
        if ($matchingCanvasIdSourceField !== '') {
            foreach ($values as $index => $boardRow) {
                // A board id is a whole number: the lookup would read 5abc as board 5.
                $canvasId = trim((string) ($boardRow[$matchingCanvasIdSourceField] ?? ''));
                if (! $this->isWholeId($canvasId) || ! $this->ideaRepo->getSingleCanvas((int) $canvasId)) {
                    $flags[] = $this->cellFlag($matchingCanvasIdSourceField, 'notification.import_row_unknown_board', $this->rowNumber($index), $boardRow[$matchingCanvasIdSourceField]);
                }
            }
        }
        array_push($flags, ...$this->requiredColumnFlags($fields, 'ideas', ['description', 'data', 'canvasId']));

        $this->cacheSerializedFieldValues($fields, $values, $flags);

        return $flags;
    }

    private function parseGoals($fields, $values)
    {
        // TODO add import logic and validation
        $matchingStartValueSourceField = '';
        $matchingCurrentValueSourceField = '';
        $matchingCanvasIdSourceField = '';
        $matchingEndValueSourceField = '';
        $matchingTitleSourceField = '';
        $flags = [];

        foreach ($fields as $item) {
            if ($item['leantimeField'] === 'title') {
                $matchingTitleSourceField = $item['sourceField'];
            }
            if ($item['leantimeField'] === 'canvasId') {
                $matchingCanvasIdSourceField = $item['sourceField'];
            }
            if ($item['leantimeField'] === 'currentValue') {
                $matchingCurrentValueSourceField = $item['sourceField'];
            }
            if ($item['leantimeField'] === 'startValue') {
                $matchingStartValueSourceField = $item['sourceField'];
            }
            if ($item['leantimeField'] === 'endValue') {
                $matchingEndValueSourceField = $item['sourceField'];
            }
        }

        if ($matchingCanvasIdSourceField !== '') {
            foreach ($values as $index => $boardRow) {
                // A board id is a whole number: the lookup would read 5abc as board 5.
                $canvasId = trim((string) ($boardRow[$matchingCanvasIdSourceField] ?? ''));
                if (! $this->isWholeId($canvasId) || ! $this->goalCanvasRepo->getSingleCanvas((int) $canvasId)) {
                    $flags[] = $this->cellFlag($matchingCanvasIdSourceField, 'notification.import_row_unknown_board', $this->rowNumber($index), $boardRow[$matchingCanvasIdSourceField]);
                }
            }
        }

        array_push($flags, ...$this->requiredColumnFlags($fields, 'goals', ['title', 'canvasId', 'startValue', 'currentValue', 'endValue']));

        $this->cacheSerializedFieldValues($fields, $values, $flags);

        return $flags;
    }

    /**
     * Reads the Status column: each row gets the id of the status its cell means in its project.
     *
     * An unresolved status stays null: a new to-do or milestone then gets its project's NEW status
     * and an existing one keeps its stored status (instead of being forced to 3, which may not
     * exist in a project with a custom status set). It isn't a problem, but the check step asks
     * what it means.
     *
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields  Column mappings.
     * @param  array<int, array<string, mixed>>  $values  Rows; "status" is set on them.
     * @param  bool  $milestones  The rows are a milestone file's: a status id counts too (see milestoneStatusId()).
     */
    private function resolveStatuses(array $fields, array &$values, bool $milestones = false): void
    {
        $column = $this->columnFor($fields, 'status');
        if ($column === '') {
            return;
        }

        foreach ($values as $index => &$row) {
            $cell = trim((string) ($row[$column] ?? ''));
            $projectId = $this->projectOf($row) ?: null;
            $archived = ! empty($row[self::ARCHIVED]);
            $statusId = match (true) {
                $archived => $this->archivedStatusId($projectId),
                $milestones => $this->milestoneStatusId($cell, $projectId),
                default => $this->statusIdFor($cell, $projectId),
            };
            unset($row[self::NEW_STATUS_CHOSEN]);
            if (self::newStatus($cell) !== null) {
                $row[self::NEW_STATUS_CHOSEN] = $cell;
            }
            $row['status'] = $statusId;
            if ($statusId === null && ! $archived && $cell !== '' && ! str_starts_with($cell, 'kind:') && self::newStatus($cell) === null) {
                $this->fixableCells[$column][self::UNKNOWN_STATUS][$cell][] = $this->rowNumber($index);
            }
        }
        unset($row);
    }

    /**
     * The status a milestone file's cell means. The ticket service reads it (an id, a name or a
     * type, in any spelling), so a file that names its statuses by id keeps working. What the
     * check step chose ("kind:done", a new status) is read like a to-do's.
     *
     * @param  string  $cell  The cell value.
     * @param  int|null  $projectId  The row's project.
     */
    private function milestoneStatusId(string $cell, ?int $projectId): ?int
    {
        if ($cell === '' || $projectId === null) {
            return null;
        }

        // What was chosen on the check step comes first: a status may be named like a choice.
        if (str_starts_with($cell, 'kind:') || self::newStatus($cell) !== null) {
            return $this->statusIdFor($cell, $projectId);
        }

        $statusId = $this->ticketService->findStatusId($cell, $projectId);

        // A number is a status id only, never the name of another status.
        return $statusId !== null || is_numeric($cell) ? $statusId : $this->statusIdFor($cell, $projectId);
    }

    /**
     * Links rows whose Milestone cell is a name to the milestone with that name in the row's own
     * project. The Milestone field takes an id, so a name no milestone there has, or more than
     * one, stays unlinked and is noted for the check step (see unlinkedMilestones()).
     *
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields  Column mappings.
     * @param  array<int, array<string, mixed>>  $values  Rows; MILESTONE_ID is set on the linked ones.
     */
    private function linkMilestonesByName(array $fields, array &$values): void
    {
        $column = $this->columnFor($fields, 'milestoneid');
        $projectOfRow = [];
        foreach ($column !== '' ? $values : [] as $index => $row) {
            $cell = trim((string) ($row[$column] ?? ''));
            // Not a row the file's own structure places (an epic, or a to-do under one).
            if ($cell !== '' && ! ctype_digit($cell) && $this->projectOf($row) !== 0
                && ($row[self::ROW_KIND] ?? '') !== 'milestone' && ! isset($row[self::MILESTONE_KEY]) && ! isset($row[self::MILESTONE_ID])) {
                $projectOfRow[$index] = $this->projectOf($row);
            }
        }
        // A project the import creates (below 0) has no milestones yet, and nothing is read from
        // a project the person can't open.
        $userId = (int) session('userdata.id');
        $projectIds = array_values(array_filter(array_unique($projectOfRow), fn (int $projectId) => $projectId > 0 && $this->projectService->isUserAssignedToProject($userId, $projectId)));
        $idsByName = [];
        foreach ($projectIds === [] ? [] : $this->ticketRepository->getMilestoneNames($projectIds) as $projectId => $names) {
            foreach ($names as $id => $name) {
                $idsByName[$projectId][self::statusName($name)][] = $id;
            }
        }

        foreach ($projectOfRow as $index => $projectId) {
            $name = trim((string) $values[$index][$column]);
            $ids = $idsByName[$projectId][self::statusName($name)] ?? [];
            if (count($ids) === 1) {
                $values[$index][self::MILESTONE_ID] = $ids[0];

                continue;
            }
            $key = $projectId."\0".self::statusName($name);
            $this->unlinkedMilestones[$key] ??= [
                'name' => $name,
                'project' => $values[$index][self::NEW_PROJECT_NAME] ?? ($this->projectNames[$projectId] ??= (string) ($this->projectService->getProjectName($projectId) ?: $projectId)),
                'rows' => 0,
            ];
            $this->unlinkedMilestones[$key]['rows']++;
        }
    }

    /**
     * Reviews milestone rows: required columns, people, projects, statuses and dates.
     *
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields  Column mappings.
     * @param  array<int, array<string, mixed>>  $values  Rows from the file.
     * @return array<int, string> What the review found; empty when the rows can be imported.
     */
    private function parseMilestones($fields, $values)
    {
        $values = $this->withoutUnmappedResolvedKeys($fields, $values);
        $flags = $this->requiredColumnFlags($fields, 'milestones', ['headline', 'editFrom', 'editTo']);

        $matchingIdField = $this->columnFor($fields, 'id');
        array_push($flags, ...$this->titleFlags($fields, $values, $matchingIdField));
        array_push($flags, ...$this->assigneeFlags($fields, $values, $matchingIdField));
        array_push($flags, ...$this->projectFlags($fields, $values, $matchingIdField));
        $this->addStoredProjects($values, $matchingIdField);
        $this->resolveStatuses($fields, $values, milestones: true);

        array_push($flags, ...$this->dateFlags($fields, $values));

        $this->cacheSerializedFieldValues($fields, $values, $flags);

        return $flags;
    }

    /**
     * Imports the reviewed rows into the chosen Leantime entity.
     *
     * Every row is attempted. A row that can't be saved is reported with its spreadsheet row
     * number and the reason; it doesn't stop the rows after it. To-do notifications are held
     * while the rows are saved and sent as one summary per project afterwards (see
     * BulkNotifications), so an import doesn't notify the team once per row.
     *
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields  Column mappings.
     * @param  array<int, array<string, mixed>>  $values  Rows as returned by the parse step, each
     *                                                    with its sheet row under ROW_KEY.
     * @param  string  $entity  Entity key (tickets, projects, users, ideas, goals, milestones).
     * @return ImportResult|false The outcome per row, or false for an unknown entity.
     */
    public function importValues(array $fields, array $values, string $entity): ImportResult|false
    {

        $finalMappings = [];
        foreach ($fields as $field) {
            array_push($finalMappings, $field['sourceField']);
            array_push($finalMappings, $field['leantimeField']);
        }

        $values = array_values($values);
        $this->rememberSheetRows($values);

        // One summary per project instead of a notification per row (see BulkNotifications).
        return app()->make(BulkNotifications::class)->hold(fn (): ImportResult|false => match ($entity) {
            'tickets' => $this->importTickets($finalMappings, $values),
            'projects' => $this->importProjects($finalMappings, $values),
            'users' => $this->importUsers($finalMappings, $values),
            'ideas' => $this->importIdeas($finalMappings, $values),
            'goals' => $this->importGoals($finalMappings, $values),
            'milestones' => $this->importMilestones($finalMappings, $values),
            default => false,
        });
    }

    /**
     * Imports to-dos. A row with a numeric Id updates that to-do; any other row adds one.
     *
     * Columns that aren't mapped are left out of the save, so updating a to-do keeps its stored
     * values for them (updateTicket() preserves omitted fields).
     *
     * @param  array<int, string>  $finalMappings  Pairs of source column, Leantime field.
     * @param  array<int, array<string, mixed>>  $finalValues  Rows from the parse step.
     */
    private function importTickets(array $finalMappings, array $finalValues): ImportResult
    {
        $this->storedTickets = [];
        $result = new ImportResult;
        $items = [];
        $milestoneItems = [];
        $fields = $this->fieldsOf($finalMappings);

        // Projects the person chose to create, their new statuses, then sprints, before the rows that go into them.
        $finalValues = $this->createNewProjects($finalValues, $result);
        $this->addChosenPeopleToTeams($finalValues);
        $finalValues = $this->createNewStatuses($finalValues, $result);
        $sprintIds = $this->createNewSprints($fields, $finalValues, $result);

        // Milestones first, then to-dos, then subtasks: each can then name the one it belongs to.
        $order = [];
        foreach ($finalValues as $index => $row) {
            $order[match ($row[self::ROW_KIND] ?? '') {
                'milestone' => 0, 'subtask' => 2, default => 1
            }][] = $index;
        }
        ksort($order);
        $idsByKey = [];
        // The project of each item a row can link to, so a to-do is only linked to a milestone,
        // and a subtask to a parent, in its own project: in-file items as they're saved, items
        // an earlier import made read for all of them at once.
        $projectByKey = [];
        $linkedIds = [];
        foreach ($finalValues as $row) {
            foreach ([self::MILESTONE_ID, self::PARENT_ID] as $linkKey) {
                if (isset($row[$linkKey]) && (int) $row[$linkKey] > 0) {
                    $linkedIds[] = (int) $row[$linkKey];
                }
            }
        }
        $projectOfId = $linkedIds === [] ? [] : $this->ticketRepository->getProjectIdsOfTickets($linkedIds);
        // The stored type of each update the file says is a to-do without a parent (Asana's).
        $idColumn = null;
        for ($i = 0; $i < count($finalMappings); $i += 2) {
            if ($finalMappings[$i + 1] === 'id') {
                $idColumn = $finalMappings[$i];
            }
        }
        $todoIds = [];
        foreach ($idColumn !== null ? $finalValues : [] as $row) {
            if (($row[self::ROW_KIND] ?? '') === 'todo' && (int) ($row[$idColumn] ?? 0) > 0) {
                $todoIds[] = (int) $row[$idColumn];
            }
        }
        $storedTodos = $todoIds === [] ? [] : $this->ticketRepository->getTicketsTypeAndProject($todoIds);
        $leftOut = 0;

        foreach (array_merge(...array_values($order ?: [[]])) as $index) {
            $row = $finalValues[$index];
            $kind = (string) ($row[self::ROW_KIND] ?? '');
            $skippedFields = $this->skippedFields($finalMappings, $row);
            $ticket = $this->withKeptColumns($this->withSkippedValuesKept($this->mapRow($finalMappings, $row), $row, $skippedFields));
            $source = $ticket[self::SOURCE_KEY] ?? null;
            $sourceRef = $ticket[self::SOURCE_REF] ?? null;
            unset($ticket[self::SOURCE_KEY], $ticket[self::SOURCE_REF]);
            // A to-do's tags as Leantime searches them; a milestone's "tags" is its colour.
            if ($kind !== 'milestone' && isset($ticket['tags'])) {
                $ticket['tags'] = self::tagList((string) $ticket['tags']);
            }

            // The review sets these only where the row gives them; an update row without them keeps its own.
            unset($ticket['editorId'], $ticket['projectId']);
            foreach (['editorId', 'projectId'] as $key) {
                if (array_key_exists($key, $row)) {
                    $ticket[$key] = $row[$key];
                }
            }
            // Only send a status that was resolved to an id of the ticket's project. Without one,
            // addTicket() uses the project's NEW status and updateTicket() keeps the stored status
            // (omitted fields are preserved), so a re-import never fails on a default id.
            unset($ticket['status']);
            if (isset($row['status']) && $row['status'] !== '') {
                $ticket['status'] = $row['status'];
            }

            $ticket = $this->withoutEmptyUpdateTitle($ticket);

            // The parse step only lets known types through. An epic made a milestone and a
            // sub-task under its parent get their kind. Otherwise, without a type (a blank cell or
            // no Type column) a new to-do is a task, and an update keeps the to-do's own type
            // (updateTicket() keeps omitted fields), so a story stays a story.
            $type = match ($kind) {
                'milestone' => 'milestone',
                'subtask' => 'subtask',
                default => strtolower(trim((string) ($ticket['type'] ?? ''))),
            };
            unset($ticket['type']);
            if ($type !== '') {
                $ticket['type'] = $type;
            } elseif (! $this->hasId($ticket['id'] ?? null)) {
                $ticket['type'] = 'task';
            }

            // Created On: a new to-do keeps the file's creation date (stored in UTC); without one it
            // is the import day (see Tickets::addTicket()). An update keeps the to-do's own.
            $created = trim((string) ($ticket['date'] ?? ''));
            unset($ticket['date']);
            if ($created !== '') {
                try {
                    $ticket['date'] = $this->parseImportDate($created)->formatDateTimeForDb();
                } catch (\Exception) {
                    // The check step flags a date it can't read; the import day is used.
                }
            }

            $ticket = $this->withSkippedLeftOut($ticket, $skippedFields, tagged: $kind !== 'milestone');

            $ticket = $this->withoutEmptyUpdateDates($ticket);

            if (array_key_exists('dateToFinish', $ticket)) {
                try {
                    $ticket['dateToFinish'] = $this->parseImportDate((string) $ticket['dateToFinish'])->formatDateForUser();
                } catch (\Exception $e) {
                    $ticket['dateToFinish'] = '';
                }
            }

            $ticket = $this->withWorkDates($ticket);

            // A milestone needs a start and an end (see milestoneDates()). One the file updates keeps
            // its dates when the epic's row has none of its own: dates worked out from its to-dos
            // (or today) must not replace the ones set in Leantime.
            if ($kind === 'milestone') {
                if ($this->hasId($ticket['id'] ?? null) && ! $this->hasOwnMilestoneDates($fields, $row)) {
                    unset($ticket['editFrom'], $ticket['editTo']);
                } else {
                    [$ticket['editFrom'], $ticket['editTo']] = $this->milestoneDates($fields, $finalValues, $row);
                }
            }

            // The Milestone field takes a milestone's Id. A name there ("Release 1") can't be saved: the
            // review links it by MILESTONE_ID (see linkMilestonesByName()), or says it isn't linked.
            if (isset($ticket['milestoneid'])) {
                if (ctype_digit((string) $ticket['milestoneid'])) {
                    $ticket['milestoneid'] = (int) $ticket['milestoneid'];
                } else {
                    unset($ticket['milestoneid']);
                }
            }

            // Where it belongs: the milestone of its epic, the to-do a subtask is part of, its sprint.
            unset($ticket['sprint']);
            if (isset($row[self::SPRINT_ID])) {
                $ticket['sprint'] = (int) $row[self::SPRINT_ID];
            } elseif (isset($row[self::NEW_SPRINT]) && isset($sprintIds[$this->projectOf($row)][mb_strtolower((string) $row[self::NEW_SPRINT])])) {
                $ticket['sprint'] = $sprintIds[$this->projectOf($row)][mb_strtolower((string) $row[self::NEW_SPRINT])];
            }
            // Linked only within the row's own project: milestones and parents never cross projects.
            $rowProject = $this->projectOf($row);
            $sameProject = function (?string $key, mixed $id) use ($projectByKey, $projectOfId, $rowProject): bool {
                $linked = $key !== null ? ($projectByKey[$key] ?? 0) : ($projectOfId[(int) $id] ?? 0);

                return $rowProject > 0 && $linked === $rowProject;
            };
            $milestoneKey = isset($row[self::MILESTONE_KEY]) ? (string) $row[self::MILESTONE_KEY] : null;
            $milestoneId = $milestoneKey !== null ? ($idsByKey[$milestoneKey] ?? null) : ($row[self::MILESTONE_ID] ?? null);
            if ($milestoneId !== null) {
                if ($sameProject($milestoneKey, $milestoneId)) {
                    $ticket['milestoneid'] = (int) $milestoneId;
                } else {
                    $leftOut++;
                }
            } elseif (isset($row[self::LEFT_MILESTONE]) && $this->hasId($ticket['id'] ?? null)) {
                $stored = $this->storedTicket((int) $ticket['id']);
                if ($stored && (int) ($stored->milestoneid ?? 0) === (int) $row[self::LEFT_MILESTONE]) {
                    $ticket['milestoneid'] = 0;
                }
            }
            if ($kind === 'subtask') {
                $parentKey = isset($row[self::PARENT_KEY]) ? (string) $row[self::PARENT_KEY] : null;
                $parentId = $parentKey !== null ? ($idsByKey[$parentKey] ?? null) : ($row[self::PARENT_ID] ?? null);
                if ($parentId !== null && ! $sameProject($parentKey, $parentId)) {
                    $leftOut++;
                    $parentId = null;
                }
                if ($parentId !== null) {
                    $ticket['dependingTicketId'] = (int) $parentId;
                } else {
                    // Its parent row couldn't be saved: it comes in as a to-do of its own.
                    $ticket['type'] = 'task';
                }
            }
            // A to-do without a parent in the file: an update leaves its old parent, and one that
            // was a subtask becomes a task. Other types (a story) stay.
            if ($kind === 'todo' && $this->hasId($ticket['id'] ?? null)) {
                $ticket['dependingTicketId'] = 0;
                if (($storedTodos[(int) $ticket['id']]['type'] ?? '') === 'subtask') {
                    $ticket['type'] = 'task';
                }
            }

            try {
                if ($this->hasId($ticket['id'] ?? null)) {
                    // updateTicket() answers "not allowed" for an Id that doesn't exist, and would turn
                    // a milestone into a to-do; neither is what the row asked for.
                    if (! $this->isTicketToUpdate($ticket['id'], milestone: $kind === 'milestone')) {
                        $result->addFailure($this->rowNumber($index), $this->idNotFoundMessage($ticket['id']));

                        continue;
                    }

                    $saved = $this->ticketService->updateTicket($ticket);
                } else {
                    unset($ticket['id']);
                    $ticket['origin'] = 'import';
                    $saved = $this->ticketService->addTicket($ticket);
                }
            } catch (ValidationException $e) {
                // Refused before anything was saved, e.g. a move into a strategy or program (#4015).
                $result->addFailure($this->rowNumber($index), $e->getClientMessage());

                continue;
            } catch (\Exception $e) {
                Log::error($e);
                $result->addFailure($this->rowNumber($index), $this->exceptionMessage($e));

                continue;
            }

            if (is_array($saved) || $saved === false) {
                $result->addFailure($this->rowNumber($index), $this->saveErrorMessage($saved));

                continue;
            }

            if ($kind === 'milestone') {
                $result->addMilestone(isset($ticket['id']));
            } else {
                $result->addImported(isset($ticket['id']));
            }

            // Where it came from, so importing the same file again can update it.
            $ticketId = isset($ticket['id']) ? (int) $ticket['id'] : (is_numeric($saved) ? (int) $saved : 0);

            $this->recordSkipped($result, $fields, $row, $ticket, $ticketId);
            if ($ticketId > 0) {
                $item = $this->importedItem($ticketId, ! isset($ticket['id']), $source, $finalMappings, $row);
                if ($kind === 'milestone') {
                    $milestoneItems[] = $item;
                } else {
                    $items[] = $item;
                }
                if ($source !== null) {
                    $idsByKey[$source[1]] = $ticketId;
                    $projectByKey[$source[1]] = $this->projectOf($row);
                }
                if (isset($row[self::ROW_KEY])) {
                    $idsByKey[self::ROW_LINK.$row[self::ROW_KEY]] = $ticketId;
                    $projectByKey[self::ROW_LINK.$row[self::ROW_KEY]] = $this->projectOf($row);
                }
            }
            if ($source !== null && $ticketId > 0) {
                try {
                    $this->importedItems()->remember($ticketId, 'Ticket', $source[0], $source[1], $sourceRef, $this->unmappedValues($finalMappings, $row), (int) session('userdata.id'));
                } catch (\Throwable $e) {
                    // The to-do is saved; a later import just won't recognise it.
                    Log::warning($e);
                }
            }
        }

        $this->announceImported('milestones', $milestoneItems, $result);
        $this->announceImported('tickets', $items, $result);

        if ($leftOut > 0) {
            $result->notes[] = sprintf($this->language->__($leftOut === 1 ? 'text.import_links_left_out_one' : 'text.import_links_left_out'), $leftOut);
        }

        return $result;
    }

    /**
     * Column mappings from the pairs importValues() works with.
     *
     * @param  array<int, string>  $finalMappings  Pairs of source column, Leantime field.
     * @return array<int, array{sourceField: string, leantimeField: string}>
     */
    private function fieldsOf(array $finalMappings): array
    {
        $fields = [];
        for ($i = 0; $i + 1 < count($finalMappings); $i += 2) {
            $fields[] = ['sourceField' => (string) $finalMappings[$i], 'leantimeField' => (string) $finalMappings[$i + 1]];
        }

        return $fields;
    }

    /**
     * Creates the sprints rows name that their projects don't have yet (the person chose so on
     * the check step), with the dates of the to-dos that go into them.
     *
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, int>> Sprint id by project and lower-case name.
     */
    private function createNewSprints(array $fields, array $rows, ImportResult $result): array
    {
        $wanted = [];
        foreach ($rows as $row) {
            $name = trim((string) ($row[self::NEW_SPRINT] ?? ''));
            $projectId = $this->projectOf($row);
            if ($name !== '' && $projectId > 0) {
                $wanted[$projectId][mb_strtolower($name)] ??= $name;
            }
        }
        if ($wanted === []) {
            return [];
        }

        $dates = $this->newSprintDates($fields, $rows);
        $ids = [];
        foreach ($wanted as $projectId => $names) {
            foreach ($names as $key => $name) {
                // Made by a row before (another import of the same file): use it.
                $existing = $this->sprintIdByName($projectId, $name);
                if ($existing !== null) {
                    $ids[$projectId][$key] = $existing;

                    continue;
                }
                try {
                    $id = $this->sprints()->addSprint([
                        'name' => $name,
                        'projectId' => $projectId,
                        'startDate' => $dates[$projectId][$key]['start'] ?? dtHelper()->userNow()->format('Y-m-d'),
                        'endDate' => $dates[$projectId][$key]['end'] ?? dtHelper()->userNow()->addDays(self::SPRINT_DAYS - 1)->format('Y-m-d'),
                    ]);
                } catch (\Throwable $e) {
                    // The to-dos still come in, without the sprint.
                    Log::warning($e);
                    $id = false;
                }
                if ($id) {
                    $ids[$projectId][$key] = (int) $id;
                    $this->sprintsByName[$projectId][$key] = (int) $id;
                    $result->addSprint();
                }
            }
        }

        return $ids;
    }

    /**
     * A milestone's start and end (an epic's, a board list's): its own work start (or creation
     * date) and due date (or work end); without an end, the latest due date of the to-dos in it;
     * without a start, the earliest work start (or creation date) of the to-dos in it, else its
     * end. Without any due date it has no end, and then only a work start starts it: a date it
     * was created on would make a milestone that is due before the import.
     *
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields
     * @param  array<int, array<string, mixed>>  $rows  All rows of the import.
     * @param  array<string, mixed>  $row  The milestone's row.
     * @return array{0: string, 1: string} Dates in the user's format, "" for none.
     */
    private function milestoneDates(array $fields, array $rows, array $row): array
    {
        [$start, $end] = $this->milestoneDateRange($fields, $rows, $row);

        return [$start?->formatDateForUser() ?? '', $end?->formatDateForUser() ?? ''];
    }

    /**
     * The due date an epic's milestone will get (see milestoneDates()), for the check step's
     * preview, in the database's format. Not exposed over JSON-RPC.
     *
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields  The review's fields, with the file's key column.
     * @param  array<int|string, array<string, mixed>>  $rows  The reviewed rows.
     * @param  array<string, mixed>  $row  The milestone's reviewed row.
     */
    public function milestoneDueDate(array $fields, array $rows, array $row): string
    {
        // An epic the file updates without dates of its own keeps its milestone's (see importTickets()).
        $idColumn = $this->columnFor($fields, 'id');
        $id = $idColumn !== '' ? trim((string) ($row[$idColumn] ?? '')) : '';
        if ($this->isWholeId($id) && ! $this->hasOwnMilestoneDates($fields, $row)) {
            $stored = $this->ticketService->getTicket((int) $id);

            return $stored ? (string) ($stored->editTo ?? $stored->dateToFinish ?? '') : '';
        }

        return $this->milestoneDateRange($fields, array_values($rows), $row)[1]?->formatDateTimeForDb() ?? '';
    }

    /**
     * Whether an epic's row has a start or end date of its own that can be read. The date it was
     * created on isn't one: importing again must not replace the dates set in Leantime with it.
     *
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields
     * @param  array<string, mixed>  $row
     */
    private function hasOwnMilestoneDates(array $fields, array $row): bool
    {
        foreach (['editFrom', 'dateToFinish', 'editTo'] as $field) {
            $column = $this->columnFor($fields, $field);
            $cell = $column !== '' ? trim((string) ($row[$column] ?? '')) : '';
            if ($cell === '') {
                continue;
            }
            try {
                $this->parseImportDate($cell);

                return true;
            } catch (\Exception) {
                continue;
            }
        }

        return false;
    }

    /**
     * A milestone's start and end, see milestoneDates().
     *
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields
     * @param  array<int, array<string, mixed>>  $rows  All rows of the import.
     * @param  array<string, mixed>  $row  The milestone's row.
     * @return array{0: ?CarbonImmutable, 1: ?CarbonImmutable} Null for a date it doesn't get.
     */
    private function milestoneDateRange(array $fields, array $rows, array $row): array
    {
        $read = function (array $source, array $columns): ?CarbonImmutable {
            foreach (array_filter($columns) as $column) {
                $cell = trim((string) ($source[$column] ?? ''));
                if ($cell === '') {
                    continue;
                }
                try {
                    return $this->parseImportDate($cell);
                } catch (\Exception) {
                    continue;
                }
            }

            return null;
        };
        $workStartColumns = [$this->columnFor($fields, 'editFrom')];
        $startColumns = [...$workStartColumns, $this->columnFor($fields, 'date')];
        $endColumns = [$this->columnFor($fields, 'dateToFinish'), $this->columnFor($fields, 'editTo')];

        $start = $read($row, $startColumns);
        $workStart = $read($row, $workStartColumns);
        $end = $read($row, $endColumns);
        // Missing dates come from the to-dos in it: the latest due date ends it, the earliest
        // work start (or creation date) starts it, so it spans their work instead of one day.
        if ($start === null || $end === null) {
            $key = $this->sourceKeyOf($fields, $row);
            $childStart = null;
            $childWorkStart = null;
            $childEnd = null;
            $earliest = fn (?CarbonImmutable $date, ?CarbonImmutable $than): ?CarbonImmutable => $date !== null && ($than === null || $date->lt($than)) ? $date : $than;
            foreach ($key !== '' ? $rows : [] as $child) {
                if ((string) ($child[self::MILESTONE_KEY] ?? '') !== $key) {
                    continue;
                }
                $thisEnd = $read($child, $endColumns);
                if ($thisEnd !== null && ($childEnd === null || $thisEnd->gt($childEnd))) {
                    $childEnd = $thisEnd;
                }
                $childStart = $earliest($read($child, $startColumns), $childStart);
                $childWorkStart = $earliest($read($child, $workStartColumns), $childWorkStart);
            }
            $end ??= $childEnd;
            $start ??= $childStart;
            $workStart ??= $childWorkStart;
        }
        if ($end === null) {
            // No due date anywhere: no end, and only a planned start (not a creation date).
            return [$workStart, null];
        }
        $start ??= $end;

        return [$start, $end->gte($start) ? $end : $start];
    }

    /**
     * A row's key in the tool it came from (the column mapped to the source key), or "".
     *
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields
     * @param  array<string, mixed>  $row
     */
    private function sourceKeyOf(array $fields, array $row): string
    {
        foreach ($fields as $item) {
            if (str_starts_with($item['leantimeField'], self::SOURCE_KEY.':')) {
                return trim((string) ($row[$item['sourceField']] ?? ''));
            }
        }

        return '';
    }

    /**
     * Imports projects. A row with a numeric Id edits that project; any other row adds one.
     *
     * @param  array<int, string>  $finalMappings  Pairs of source column, Leantime field.
     * @param  array<int, array<string, mixed>>  $finalValues  Rows from the parse step.
     */
    private function importProjects(array $finalMappings, array $finalValues): ImportResult
    {
        $result = new ImportResult;
        $psettings = ['all', 'clients', 'restricted'];

        foreach ($finalValues as $index => $row) {
            $values = $this->mapRow($finalMappings, $row);
            if (isset($values['psettings']) && ! in_array($values['psettings'], $psettings, true)) {
                $values['psettings'] = 'restricted';
            }

            try {
                if ($this->hasId($values['id'] ?? null)) {
                    // editProject() returns nothing and doesn't report a missing project, so check first.
                    if (! $this->isWholeId($values['id']) || $this->projectService->getProject((int) $values['id']) === false) {
                        $result->addFailure($this->rowNumber($index), $this->idNotFoundMessage($values['id']));

                        continue;
                    }

                    // Dates in a file are the person's own time, also when a cell holds a time.
                    $this->projectService->editProject(
                        DateFields::forDb($values, ['start' => 'start', 'end' => 'end']),
                        (int) $values['id']
                    );
                    $saved = true;
                } else {
                    unset($values['id']);
                    $saved = $this->projectService->addProject($values);
                }
            } catch (ValidationException $e) {
                // Refused before anything was saved, such as a row without a name.
                $result->addFailure($this->rowNumber($index), $e->getClientMessage());

                continue;
            } catch (\Exception $e) {
                Log::error($e);
                $result->addFailure($this->rowNumber($index), $this->exceptionMessage($e));

                continue;
            }

            $this->recordSave($result, $index, $saved);
        }

        return $result;
    }

    /**
     * Imports users: edits a user whose email already exists, otherwise invites or adds one.
     *
     * @param  array<int, string>  $finalMappings  Pairs of source column, Leantime field.
     * @param  array<int, array<string, mixed>>  $finalValues  Rows from the parse step.
     */
    private function importUsers(array $finalMappings, array $finalValues): ImportResult
    {
        $result = new ImportResult;

        foreach ($finalValues as $index => $row) {
            // sendInvite only decides how the user is created and id is resolved from the email
            // by the parse step; neither is a user value.
            $values = array_diff_key($this->mapRow($finalMappings, $row), array_flip(['sendInvite', 'id']));
            $values['notifications'] = 1;
            $values['source'] = 'csvImport'; // TODO: will have to change when other integrations are added

            try {
                if (isset($row['id']) && $row['id'] > 0) {
                    $currentUser = $this->userService->getUser($row['id']);
                    $currentUser['user'] = $values['user'];
                    foreach ($currentUser as $key => &$userValues) {
                        if (isset($values[$key])) {
                            $userValues = $values[$key];
                        }
                    }
                    unset($userValues);
                    $saved = $this->userService->editUser($currentUser, $row['id']);
                } elseif (isset($row['sendInvite']) && $row['sendInvite'] == true) {
                    $saved = $this->userService->createUserInvite($values);
                } else {
                    $values['status'] = 'a';
                    $values['password'] ??= Uuid::uuid4()->toString();
                    $saved = $this->userService->addUser($values);
                }
            } catch (\Exception $e) {
                Log::error($e);
                $result->addFailure($this->rowNumber($index), $this->exceptionMessage($e));

                continue;
            }

            $this->recordSave($result, $index, $saved);
        }

        return $result;
    }

    /**
     * Imports ideas. A row with an Id edits that idea; any other row adds one.
     *
     * @param  array<int, string>  $finalMappings  Pairs of source column, Leantime field.
     * @param  array<int, array<string, mixed>>  $finalValues  Rows from the parse step.
     */
    private function importIdeas(array $finalMappings, array $finalValues): ImportResult
    {
        $result = new ImportResult;

        foreach ($finalValues as $index => $row) {
            $values = $this->mapRow($finalMappings, $row);

            try {
                if ($this->hasId($values['itemId'] ?? null)) {
                    // editCanvasItem() doesn't report a missing item, so check that the idea exists
                    // on the board the row names (the review checked that board is an idea board).
                    $existing = $this->isWholeId($values['itemId']) ? $this->ideaRepo->getSingleCanvasItem((int) $values['itemId']) : false;
                    if (! $this->isItemOnBoard($existing, $values)) {
                        $result->addFailure($this->rowNumber($index), $this->idNotFoundMessage($values['itemId']));

                        continue;
                    }

                    $this->ideaRepo->editCanvasItem($values);
                    $saved = true;
                } else {
                    unset($values['itemId']);
                    $saved = $this->ideaRepo->addCanvasItem($values);
                }
            } catch (\Exception $e) {
                Log::error($e);
                $result->addFailure($this->rowNumber($index), $this->exceptionMessage($e));

                continue;
            }

            $this->recordSave($result, $index, $saved);
        }

        return $result;
    }

    /**
     * Imports goals. A row with an Id edits that goal; any other row adds one.
     *
     * @param  array<int, string>  $finalMappings  Pairs of source column, Leantime field.
     * @param  array<int, array<string, mixed>>  $finalValues  Rows from the parse step.
     */
    private function importGoals(array $finalMappings, array $finalValues): ImportResult
    {
        $result = new ImportResult;

        foreach ($finalValues as $index => $row) {
            $values = $this->mapRow($finalMappings, $row);
            $values['box'] = 'goal';
            $values['author'] ??= session('userdata.id');

            try {
                if ($this->hasId($values['itemId'] ?? null)) {
                    // editCanvasItem() doesn't report a missing goal, so check that the goal exists
                    // on the board the row names (the review checked that board is a goal board).
                    $existing = $this->isWholeId($values['itemId']) ? $this->goalCanvasRepo->getSingleCanvasItem((int) $values['itemId']) : false;
                    if (! $this->isItemOnBoard($existing, $values) || ($existing['box'] ?? '') !== 'goal') {
                        $result->addFailure($this->rowNumber($index), $this->idNotFoundMessage($values['itemId']));

                        continue;
                    }

                    $this->goalCanvasRepo->editCanvasItem($values);
                    $saved = true;
                } else {
                    unset($values['itemId']);
                    $saved = $this->goalCanvasRepo->addCanvasItem($values);
                }
            } catch (\Exception $e) {
                Log::error($e);
                $result->addFailure($this->rowNumber($index), $this->exceptionMessage($e));

                continue;
            }

            $this->recordSave($result, $index, $saved);
        }

        return $result;
    }

    /**
     * An update's empty date cells left out, so the item keeps its dates, as its empty person or
     * project does (and as the check step shows: "Stays as it is"). A new item keeps them as given.
     *
     * @param  array<string, mixed>  $ticket  The values to save.
     * @return array<string, mixed>
     */
    private function withoutEmptyUpdateDates(array $ticket): array
    {
        if (! $this->hasId($ticket['id'] ?? null)) {
            return $ticket;
        }
        foreach (['dateToFinish', 'editFrom', 'editTo'] as $dateField) {
            if (array_key_exists($dateField, $ticket) && trim((string) $ticket[$dateField]) === '') {
                unset($ticket[$dateField]);
            }
        }

        return $ticket;
    }

    /**
     * Imports milestones. A row with a numeric Id updates that milestone; any other row adds one.
     *
     * @param  array<int, string>  $finalMappings  Pairs of source column, Leantime field.
     * @param  array<int, array<string, mixed>>  $finalValues  Rows from the parse step.
     */
    private function importMilestones(array $finalMappings, array $finalValues): ImportResult
    {
        $this->storedTickets = [];
        $result = new ImportResult;
        $items = [];
        $finalValues = $this->createNewProjects($finalValues, $result);
        $this->addChosenPeopleToTeams($finalValues);
        $finalValues = $this->createNewStatuses($finalValues, $result);

        foreach ($finalValues as $index => $row) {
            $skippedFields = $this->skippedFields($finalMappings, $row);
            $ticket = $this->withKeptColumns($this->withSkippedValuesKept($this->mapRow($finalMappings, $row), $row, $skippedFields));
            // The review sets these only where the row gives them; an update row without them keeps its own.
            unset($ticket['editorId'], $ticket['projectId']);
            foreach (['editorId', 'projectId'] as $key) {
                if (array_key_exists($key, $row)) {
                    $ticket[$key] = $row[$key];
                }
            }
            // Only a status the review resolved: without one, a new milestone gets the project's NEW
            // status and an existing one keeps its stored status.
            unset($ticket['status']);
            if (isset($row['status']) && $row['status'] !== '') {
                $ticket['status'] = $row['status'];
            }
            $ticket = $this->withSkippedLeftOut($ticket, $skippedFields, tagged: false);
            $ticket = $this->withoutEmptyUpdateDates($ticket);
            $ticket = $this->withoutEmptyUpdateTitle($ticket);
            $ticket['type'] = 'milestone';
            // Read like a to-do's, so a time the check step accepted (2026-11-25T09:00:00.000Z) is saved.
            $ticket = $this->withWorkDates($ticket);

            try {
                if ($this->hasId($ticket['id'] ?? null)) {
                    if (! $this->isTicketToUpdate($ticket['id'], milestone: true)) {
                        $result->addFailure($this->rowNumber($index), $this->idNotFoundMessage($ticket['id']));

                        continue;
                    }

                    $saved = $this->ticketService->updateTicket($ticket);
                } else {
                    unset($ticket['id']);
                    $ticket['origin'] = 'import';
                    $saved = $this->ticketService->addTicket($ticket);
                }
            } catch (ValidationException $e) {
                // Refused before anything was saved, e.g. a move into a strategy or program (#4015).
                $result->addFailure($this->rowNumber($index), $e->getClientMessage());

                continue;
            } catch (\Exception $e) {
                Log::error($e);
                $result->addFailure($this->rowNumber($index), $this->exceptionMessage($e));

                continue;
            }

            $this->recordSave($result, $index, $saved, isset($ticket['id']));
            $milestoneId = isset($ticket['id']) ? (int) $ticket['id'] : (is_numeric($saved) ? (int) $saved : 0);
            if (! is_array($saved) && $saved !== false && $milestoneId > 0) {
                $items[] = $this->importedItem($milestoneId, ! isset($ticket['id']), null, $finalMappings, $row);
                $this->recordSkipped($result, $this->fieldsOf($finalMappings), $row, $ticket, $milestoneId);
            }
        }

        $this->announceImported('milestones', $items, $result);

        return $result;
    }

    /**
     * Builds the Leantime values of one row from the column mappings.
     *
     * @param  array<int, string>  $finalMappings  Pairs of source column, Leantime field.
     * @param  array<string, mixed>  $row  One row from the parse step.
     * @return array<string, mixed> Leantime field => cell value.
     */
    private function mapRow(array $finalMappings, array $row): array
    {
        $values = [];
        for ($i = 0; $i < count($finalMappings); $i = $i + 2) {
            $field = $finalMappings[$i + 1];
            $cell = $row[$finalMappings[$i]] ?? '';

            // A plugin's field: the plugin gets its values after the import (see ItemsImported).
            if (str_starts_with((string) $field, ImportFieldsFilter::PLUGIN_PREFIX)) {
                continue;
            }

            if (str_starts_with((string) $field, self::SOURCE_REF.':')) {
                if (trim((string) $cell) !== '') {
                    $values[self::SOURCE_REF] = trim((string) $cell);
                }

                continue;
            }

            if (str_starts_with((string) $field, self::SOURCE_KEY.':')) {
                if (trim((string) $cell) !== '') {
                    $values[self::SOURCE_KEY] = [substr((string) $field, strlen(self::SOURCE_KEY) + 1), trim((string) $cell)];
                }

                continue;
            }

            if ($field === self::KEEP_IN_DESCRIPTION) {
                // Empty ones too: a re-import must still know the line it added for that column.
                $values[self::KEEP_IN_DESCRIPTION][] = [(string) $finalMappings[$i], trim((string) $cell)];

                continue;
            }

            // Several columns mapped to Tags (Jira's repeated Labels) are combined.
            if (in_array($field, self::MULTI_COLUMN_FIELDS, true) && isset($values[$field])) {
                $values[$field] = implode(',', array_filter([trim((string) $values[$field]), trim((string) $cell)], fn (string $v): bool => $v !== ''));

                continue;
            }

            $values[$field] = $cell;
        }

        return $values;
    }

    /**
     * Tags as Leantime stores and searches them: separated by commas without spaces, each once.
     * Exports separate them with ", " (Trello, ClickUp) or ";" (Planner, Outlook), and the tag
     * filter compares the exact text between commas: "Repairs; Outdoor" becomes "Repairs,Outdoor".
     *
     * @param  string  $tags  The tags as in the file.
     */
    public static function tagList(string $tags): string
    {
        $list = [];
        foreach (preg_split('/[,;]/', $tags) ?: [] as $tag) {
            $tag = trim($tag);
            if ($tag !== '' && ! in_array(mb_strtolower($tag), array_map(mb_strtolower(...), $list), true)) {
                $list[] = $tag;
            }
        }

        return implode(',', $list);
    }

    /**
     * One saved item for ItemsImported.
     *
     * @param  int  $id  The saved to-do or milestone.
     * @param  bool  $isNew  Whether the row added it.
     * @param  array{0: string, 1: string}|null  $source  Where it came from (e.g. "jira", "WEB-1").
     * @param  array<int, string>  $finalMappings  Pairs of source column, Leantime field.
     * @param  array<string, mixed>  $row  The row as reviewed.
     * @return array{id: int, isNew: bool, source: ?string, key: ?string, pluginValues: array<string, array<string, string>>, unmatched: array<string, string>}
     */
    private function importedItem(int $id, bool $isNew, ?array $source, array $finalMappings, array $row): array
    {
        $pluginValues = [];
        for ($i = 0; $i < count($finalMappings); $i = $i + 2) {
            $field = (string) $finalMappings[$i + 1];
            if (str_starts_with($field, ImportFieldsFilter::PLUGIN_PREFIX)) {
                $pluginValues[$field][(string) $finalMappings[$i]] = trim((string) ($row[$finalMappings[$i]] ?? ''));
            }
        }

        return [
            'id' => $id,
            'isNew' => $isNew,
            'source' => $source[0] ?? null,
            'key' => $source[1] ?? null,
            'pluginValues' => $pluginValues,
            'unmatched' => $this->unmappedValues($finalMappings, $row),
        ];
    }

    /**
     * Tells plugins what an import saved (see ItemsImported) and keeps the notes they add for
     * the Done page. A failing listener never turns the saved rows into an error.
     *
     * @param  string  $entity  tickets or milestones.
     * @param  array<int, array<string, mixed>>  $items  From importedItem().
     * @param  ImportResult  $result  The import's result, which gets the listeners' notes.
     */
    private function announceImported(string $entity, array $items, ImportResult $result): void
    {
        if ($items === []) {
            return;
        }

        $event = new ItemsImported(entity: $entity, items: $items);
        try {
            EventDispatcher::dispatch_event($event);
        } catch (\Throwable $e) {
            Log::error($e);
        }
        // Notes added before a listener failed still show.
        $result->notes = array_values(array_unique([...$result->notes, ...$event->notes()]));
    }

    /**
     * What earlier imports remembered about to-dos: where each came from and the values of the
     * file's columns nobody matched. A plugin installed after the import can use them, e.g. to
     * create and fill custom fields, without importing the file again.
     *
     * @param  string|null  $source  Only items from this source (e.g. "jira"), or all.
     * @return array<int, array{id: int, source: string, key: string, values: array<string, string>}>
     */
    public function importedItemsWithValues(?string $source = null): array
    {
        return $this->importedItems()->all('Ticket', $source);
    }

    /**
     * The row's values in columns that weren't matched to anything, by heading: kept with the
     * imported item, so a plugin installed later can still use them.
     *
     * @param  array<int, string>  $finalMappings  Pairs of source column, Leantime field.
     * @param  array<string, mixed>  $row  A row as reviewed.
     * @return array<string, string>
     */
    private function unmappedValues(array $finalMappings, array $row): array
    {
        $mapped = [];
        for ($i = 0; $i < count($finalMappings); $i = $i + 2) {
            $mapped[(string) $finalMappings[$i]] = true;
        }

        $values = [];
        foreach ($row as $heading => $value) {
            $heading = (string) $heading;
            // Not the review's own keys (the resolved assignee, project and status) either.
            if (isset($mapped[$heading]) || str_starts_with($heading, '__') || in_array($heading, ['editorId', 'projectId', 'status'], true)
                || ! is_scalar($value) || trim((string) $value) === '') {
                continue;
            }
            $values[$heading] = trim((string) $value);
        }

        return $values;
    }

    /**
     * Adds the values of the columns kept in the description to the end of it, under "From the
     * import file", one line per column ("Team: Platform"). An update without a Description
     * column adds them to the stored description, and a re-import replaces the lines it added
     * before instead of adding them twice, keeping what the person wrote around them.
     *
     * @param  array<string, mixed>  $ticket  A mapped row; its kept columns are removed.
     * @return array<string, mixed>
     */
    private function withKeptColumns(array $ticket): array
    {
        $kept = (array) ($ticket[self::KEEP_IN_DESCRIPTION] ?? []);
        unset($ticket[self::KEEP_IN_DESCRIPTION]);
        if ($kept === []) {
            return $ticket;
        }

        $heading = '<p><strong>'.e($this->language->__('text.import_kept_heading')).'</strong></p>';
        $lines = '';
        $names = [];
        foreach ($kept as [$column, $value]) {
            // Jira names its custom fields "Custom field (Team)": the line says "Team".
            $name = preg_replace('/^custom field \((.+)\)$/i', '$1', trim((string) $column)) ?? (string) $column;
            $names[] = preg_quote(e($name), '/');
            // An empty cell adds no line, but its old line is still replaced below.
            if ((string) $value !== '') {
                $lines .= '<p><strong>'.e($name).':</strong> '.e((string) $value).'</p>';
            }
        }
        $block = $lines === '' ? '' : $heading.$lines;

        if (array_key_exists('description', $ticket)) {
            $description = (string) $ticket['description'];
        } elseif (isset($ticket['id']) && $this->isWholeId($ticket['id']) && ($stored = $this->ticketService->getTicket((int) $ticket['id']))) {
            $description = (string) ($stored->description ?? '');
        } else {
            $description = '';
        }

        // A re-import replaces the block it added before: the heading and the lines right under
        // it that name these columns. Anything else, before or after it, is the person's own
        // text (or a line they changed) and stays.
        $pattern = '/'.preg_quote($heading, '/').'(?:\s*<p><strong>(?:'.implode('|', $names).'):<\/strong>[^<]*<\/p>)*/u';
        if (preg_match($pattern, $description, $previous, PREG_OFFSET_CAPTURE) === 1) {
            $at = (int) $previous[0][1];
            $ticket['description'] = substr($description, 0, $at).$block.substr($description, $at + strlen($previous[0][0]));
        } elseif ($block !== '') {
            $ticket['description'] = rtrim($description).$block;
        }

        return $ticket;
    }

    /**
     * Records a save as imported, or as failed when the service returned an error array or false.
     *
     * @param  int  $index  Zero-based record index.
     * @param  mixed  $saved  What the save call returned.
     */
    private function recordSave(ImportResult $result, int $index, mixed $saved, bool $update = false): void
    {
        if (is_array($saved) || $saved === false) {
            $result->addFailure($this->rowNumber($index), $this->saveErrorMessage($saved));

            return;
        }

        $result->addImported($update);
    }

    /**
     * Keeps the file's value of each skipped column in the description ("Status: Waiting for
     * customer"), next to the columns kept there.
     *
     * @param  array<string, mixed>  $mapped  The row mapped to Leantime fields.
     * @param  array<string, mixed>  $row  The reviewed row.
     * @param  array<string, string>  $skippedFields  From skippedFields().
     * @return array<string, mixed>
     */
    private function withSkippedValuesKept(array $mapped, array $row, array $skippedFields): array
    {
        foreach (array_keys($skippedFields) as $column) {
            $from = trim((string) ($row[self::SKIPPED_FROM][$column] ?? ''));
            if ($from !== '') {
                $mapped[self::KEEP_IN_DESCRIPTION][] = [$column, $from];
            }
        }

        return $mapped;
    }

    /**
     * Skipped values: an update keeps what the to-do or milestone has (a new one gets the skip
     * value: its project's New status, no person, …), and each gets a tag to find it by.
     *
     * @param  array<string, mixed>  $ticket  What will be saved.
     * @param  array<string, string>  $skippedFields  From skippedFields().
     * @param  bool  $tagged  Whether it gets the tags: not a milestone, whose "tags" is its colour.
     * @return array<string, mixed>
     */
    private function withSkippedLeftOut(array $ticket, array $skippedFields, bool $tagged): array
    {
        if ($skippedFields === []) {
            return $ticket;
        }
        if ($this->hasId($ticket['id'] ?? null)) {
            foreach ($skippedFields as $field) {
                unset($ticket[$field]);
            }
        }

        return $tagged ? $this->withSkippedTags($ticket, array_values($skippedFields)) : $ticket;
    }

    /**
     * The columns the person skipped on the check step for this row, with the Leantime field
     * each is matched to (column => field). Only fields that can be skipped.
     *
     * @param  array<int, string>  $finalMappings  Pairs of source column, Leantime field.
     * @param  array<string, mixed>  $row
     * @return array<string, string>
     */
    private function skippedFields(array $finalMappings, array $row): array
    {
        $columns = self::skippedColumns($row);
        if ($columns === []) {
            return [];
        }

        $fields = [];
        for ($i = 0; $i < count($finalMappings); $i = $i + 2) {
            $column = (string) $finalMappings[$i];
            $field = (string) $finalMappings[$i + 1];
            if (in_array($column, $columns, true) && isset(self::SKIPPED_TAGS[$field])) {
                $fields[$column] = $field;
            }
        }

        return $fields;
    }

    /**
     * Adds a tag for each skipped value ("status to check") to the to-do's tags: the file's
     * tags when it has a Tags column, else, for an update, the to-do's own.
     *
     * @param  array<string, mixed>  $ticket  A mapped row.
     * @param  array<int, string>  $fields  The Leantime fields that were skipped.
     * @return array<string, mixed>
     */
    private function withSkippedTags(array $ticket, array $fields): array
    {
        if (array_key_exists('tags', $ticket)) {
            $tags = (string) $ticket['tags'];
        } elseif ($this->hasId($ticket['id'] ?? null) && $this->isWholeId($ticket['id']) && ($stored = $this->ticketService->getTicket((int) $ticket['id']))) {
            $tags = (string) ($stored->tags ?? '');
        } else {
            $tags = '';
        }

        $list = array_values(array_filter(array_map(trim(...), explode(',', $tags)), fn (string $tag): bool => $tag !== ''));
        foreach ($fields as $field) {
            $tag = $this->language->__(self::SKIPPED_TAGS[$field]);
            if (! in_array(mb_strtolower($tag), array_map(mb_strtolower(...), $list), true)) {
                $list[] = $tag;
            }
        }
        $ticket['tags'] = implode(',', $list);

        return $ticket;
    }

    /**
     * Records what the person skipped on the check step for a saved row ("Skip for now"), for
     * the Done page's "To finish" and the summary notification. An item counts once, with the
     * fields its last row skipped: a later row that gives the value clears it.
     *
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields  Column matches.
     * @param  array<string, mixed>  $row  The row as reviewed.
     * @param  array<string, mixed>  $ticket  What was saved.
     * @param  int  $itemId  The saved to-do's or milestone's id.
     */
    private function recordSkipped(ImportResult $result, array $fields, array $row, array $ticket, int $itemId): void
    {
        if ($itemId <= 0) {
            return;
        }

        $skipped = [];
        foreach (self::skippedColumns($row) as $column) {
            foreach ($fields as $match) {
                if ($match['sourceField'] === $column) {
                    $skipped[] = $match['leantimeField'];
                }
            }
        }
        $skipped = array_values(array_unique($skipped));
        // An update without a project stays in the project it's in.
        $projectId = (int) ($ticket['projectId'] ?? $row['projectId'] ?? $row[self::STORED_PROJECT] ?? 0);

        $result->setSkipped($itemId, (string) ($ticket['headline'] ?? ''), $projectId, $skipped);
        BulkNotifications::recordUnfinished($itemId, $skipped !== [] ? $projectId : 0);
    }

    /**
     * Turns a failed save's return value into a message for the person importing.
     *
     * The ticket service returns ['msg' => language key or text, 'type' => 'error'].
     *
     * @param  array|false  $saved  What the save call returned.
     */
    private function saveErrorMessage(array|false $saved): string
    {
        if (is_array($saved) && ! empty($saved['msg'])) {
            return $this->language->__((string) $saved['msg']);
        }

        return $this->language->__('notification.import_row_not_saved');
    }

    /**
     * Message for a row whose save threw.
     *
     * The services save first and notify afterwards, so an error can come after the row was
     * stored. The message says so, so the person checks before importing the row again.
     */
    private function exceptionMessage(\Exception $e): string
    {
        return sprintf($this->language->__('notification.import_row_save_uncertain'), $e->getMessage());
    }

    /**
     * Message for a row whose Id doesn't match an item that can be updated.
     */
    private function idNotFoundMessage(mixed $id): string
    {
        return sprintf($this->language->__('notification.import_row_id_not_found'), (string) $id);
    }

    /**
     * The id of the active user with this email, or false when there is none.
     *
     * Each email is looked up once per import: a file names the same people on many rows.
     *
     * @param  string  $email  The email as the file has it.
     */
    private function userIdByEmail(string $email): int|false
    {
        $email = trim($email);

        return $this->userIdsByEmail[$email] ??= (int) ($this->userService->getUserByEmail($email)['id'] ?? 0) ?: false;
    }

    /**
     * Whether a row has an Id: any value but a blank one. A row with an Id updates the item it
     * names, or fails when that Id names nothing; it never adds a new item, so a mistyped Id
     * (#12, 12a) can't create a copy of the item the row meant to update.
     *
     * @param  mixed  $id  The row's Id.
     */
    private function hasId(mixed $id): bool
    {
        return trim((string) $id) !== '';
    }

    /**
     * Whether a row's Id is a whole number above 0, so it can name an item.
     *
     * An Id such as 12.9 or 1e2 passes is_numeric() but would be cut to 12 or 1 by an int cast,
     * and the row would update another item than the one it names.
     *
     * @param  mixed  $id  The row's Id.
     */
    private function isWholeId(mixed $id): bool
    {
        $id = trim((string) $id);

        return preg_match('/^\d+$/', $id) === 1 && (int) $id > 0;
    }

    /** @var array<int, mixed> The to-dos and milestones the import read, by id: each is read once. */
    private array $storedTickets = [];

    /**
     * A to-do or milestone as stored, read once per import (an update's checks read it twice).
     *
     * @return mixed The ticket, or false when there is none the person can see.
     */
    private function storedTicket(int $id): mixed
    {
        if (! array_key_exists($id, $this->storedTickets)) {
            $this->storedTickets[$id] = $this->ticketService->getTicket($id);
        }

        return $this->storedTickets[$id];
    }

    /**
     * Whether an Id names a to-do (or, for a milestone import, a milestone) that the person
     * can see, so the row updates what it means to.
     *
     * @param  mixed  $id  The row's Id.
     * @param  bool  $milestone  True for a milestone import, false for a to-do import.
     */
    private function isTicketToUpdate(mixed $id, bool $milestone): bool
    {
        $existing = $this->isWholeId($id) ? $this->storedTicket((int) $id) : false;
        if (! $existing) {
            return false;
        }

        return ($existing->type === 'milestone') === $milestone;
    }

    /**
     * Whether a board item exists and belongs to the board the row names. The ids are compared
     * as numbers, so a CanvasId written 005 names board 5, as it did in the review.
     *
     * @param  mixed  $item  The stored item, or false when there is none.
     * @param  array<string, mixed>  $values  The row's values.
     */
    private function isItemOnBoard(mixed $item, array $values): bool
    {
        return is_array($item)
            && isset($values['canvasId'])
            && $this->isWholeId($values['canvasId'])
            && (int) $item['canvasId'] === (int) trim((string) $values['canvasId']);
    }

    /**
     * Flags every cell of a mapped date column that isn't a valid date.
     *
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields  Column mappings.
     * @param  array<int, array<string, mixed>>  $values  Rows.
     * @return array<int, string> One message per invalid cell.
     */
    private function dateFlags(array $fields, array &$values): array
    {
        $flags = [];

        foreach ($fields as $item) {
            if (! in_array($item['leantimeField'], self::DATE_FIELDS, true)) {
                continue;
            }

            $sourceField = $item['sourceField'];
            foreach ($values as $index => &$dateRow) {
                $value = self::withoutFractionalSeconds(trim((string) ($dateRow[$sourceField] ?? '')));
                if ($value === '') {
                    continue;
                }
                try {
                    $this->parseImportDate($value);
                } catch (\Exception) {
                    // Another tool's format (Jira's 01/Dec/26 9:00 AM) becomes a standard date and time.
                    $exported = self::exportDate($value);
                    if ($exported === null) {
                        $flags[] = $this->cellFlag($sourceField, 'notification.import_row_invalid_date', $this->rowNumber($index), $sourceField, $value);
                    } else {
                        $value = $exported;
                    }
                }

                // The import reads the same cell, so it gets the value that was checked.
                $dateRow[$sourceField] = $value;
            }
            unset($dateRow);
        }

        return $flags;
    }

    /**
     * A date-time without its fraction of a second ("2026-01-25T09:00:00.000Z" →
     * "2026-01-25T09:00:00Z"), which Trello and other tools write and Leantime's date reader
     * doesn't accept.
     *
     * @param  string  $value  A date cell.
     */
    public static function withoutFractionalSeconds(string $value): string
    {
        return preg_replace('/(T\d{2}:\d{2}:\d{2})\.\d+(?=Z|[+-]\d{2}:?\d{2}|$)/', '$1', $value) ?? $value;
    }

    /**
     * A date in one of the export formats other tools use, as Y-m-d H:i:s in the user's timezone
     * (Y-m-d when the value has no time, so a Work End stays a whole day), or null when it is in
     * none of them.
     */
    public static function exportDate(string $value): ?string
    {
        $timezone = dtHelper()->userNow()->getTimezone();
        foreach (self::EXPORT_DATE_FORMATS as $format) {
            try {
                $date = CarbonImmutable::createFromFormat('!'.$format, $value, $timezone);
            } catch (\Exception) {
                continue;
            }
            $errors = CarbonImmutable::getLastErrors();
            if ($date instanceof CarbonImmutable && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                // A date without a time stays a date: "00:00:00" would read as midnight.
                return $date->format(preg_match('/[gGhHi]/', $format) === 1 ? 'Y-m-d H:i:s' : 'Y-m-d');
            }
        }

        return null;
    }

    /**
     * The id of a status in a project: "kind:done" (from a preset or a check-step choice) is the
     * project's first status of that kind; anything else is a status name, ignoring case.
     *
     * @param  string  $value  The cell value.
     * @param  int|null  $projectId  The row's project.
     */
    private function statusIdFor(string $value, ?int $projectId): ?int
    {
        if ($value === '' || $projectId === null || $projectId === 0) {
            return null;
        }

        // A status the import adds: its id once the project has it, by its name as written (a
        // file's "kind:done" is a name there, not a kind).
        $newStatus = self::newStatus($value);
        if ($newStatus !== null) {
            return $this->statusIdByName($newStatus['name'], $projectId);
        }

        // A project the import creates (below 0) gets Leantime's default statuses.
        $labels = $this->statusLabels($projectId);

        if (str_starts_with($value, 'kind:')) {
            // The usual status of that kind (New, In Progress, Done), else the first of that kind.
            // In the default set the first in-progress status is Blocked and the first done one
            // Archived. The usual status is found by its language key, by its name in the
            // install's language ("In Arbeit") or by its English name.
            $kind = strtoupper(substr($value, 5));
            $usualNames = [];
            foreach (self::USUAL_STATUSES[$kind] ?? [] as $name) {
                $usualNames[] = mb_strtolower($name);
            }
            if (isset(self::USUAL_STATUSES[$kind])) {
                $usualNames[] = mb_strtolower($this->language->__(self::USUAL_STATUSES[$kind][0]));
            }
            $first = null;
            foreach ($labels as $id => $label) {
                if (strtoupper((string) ($label['statusType'] ?? '')) !== $kind) {
                    continue;
                }
                $name = (string) ($label['name'] ?? '');
                if (in_array(self::statusName($name), $usualNames, true) || in_array(self::statusName($this->language->__($name)), $usualNames, true)) {
                    return (int) $id;
                }
                $first ??= (int) $id;
            }

            return $first;
        }

        return $this->statusIdByName($value, $projectId);
    }

    /**
     * The status of a row the tool archived (see ARCHIVED): the project's Archived status, which
     * Leantime keeps in every project, by its id; its done status only when it's missing.
     *
     * @param  int|null  $projectId  The row's project.
     */
    private function archivedStatusId(?int $projectId): ?int
    {
        if ($projectId === null || $projectId === 0) {
            return null;
        }

        return isset($this->statusLabels($projectId)[Tickets::ARCHIVED_STATUS]) ? Tickets::ARCHIVED_STATUS : $this->statusIdFor('kind:done', $projectId);
    }

    /**
     * A project's statuses, read once (a project the import creates, below 0, gets Leantime's defaults).
     *
     * @return array<int|string, array<string, mixed>>
     */
    private function statusLabels(int $projectId): array
    {
        return $this->statusLabelsByProject[$projectId] ??= $projectId < 0 ? $this->ticketService->getDefaultStatusLabels() : $this->ticketService->getStatusLabels($projectId);
    }

    /**
     * The id of the project's status with this name (as statusName() compares names), or null.
     */
    private function statusIdByName(string $name, int $projectId): ?int
    {
        $wanted = self::statusName($name);
        foreach ($this->statusLabels($projectId) as $id => $label) {
            $labelName = (string) ($label['name'] ?? '');
            if (self::statusName($labelName) === $wanted || self::statusName($this->language->__($labelName)) === $wanted) {
                return (int) $id;
            }
        }

        return null;
    }

    /**
     * A status the import adds (see NEW_STATUS): its kind and name, or null when the value isn't one.
     *
     * @return array{kind: string, name: string}|null
     */
    public static function newStatus(string $value): ?array
    {
        if (! str_starts_with($value, self::NEW_STATUS)) {
            return null;
        }
        $parts = explode(':', substr($value, strlen(self::NEW_STATUS)), 2);
        $name = trim($parts[1] ?? '');
        if ($name === '' || ! in_array($parts[0], self::NEW_STATUS_KINDS, true)) {
            return null;
        }

        return ['kind' => $parts[0], 'name' => $name];
    }

    /**
     * Adds the statuses the person chose to add on the check step, once per project and name,
     * after the import made its new projects, and gives their rows the new status. A status the
     * project has by now is used instead. When one can't be added (no right to edit the project,
     * someone else changing its statuses), its rows get the project's usual status of that kind
     * and the Done page says so.
     *
     * @param  array<int, array<string, mixed>>  $values  Rows from the parse step (NEW_STATUS_CHOSEN).
     * @param  ImportResult  $result  Counts the added statuses and notes the ones not added.
     * @return array<int, array<string, mixed>>
     */
    private function createNewStatuses(array $values, ImportResult $result): array
    {
        $statusOf = [];
        foreach ($values as &$row) {
            $new = self::newStatus((string) ($row[self::NEW_STATUS_CHOSEN] ?? ''));
            $projectId = (int) ($row['projectId'] ?? $row[self::STORED_PROJECT] ?? 0);
            if ($new === null || $projectId <= 0 || (($row['status'] ?? null) !== null && $row['status'] !== '')) {
                continue;
            }

            $key = $projectId."\0".self::statusName($new['name']);
            if (! array_key_exists($key, $statusOf)) {
                $statusOf[$key] = $this->statusIdByName($new['name'], $projectId);
                if ($statusOf[$key] === null) {
                    try {
                        $statusOf[$key] = $this->ticketService->addStatusLabel($projectId, $new['name'], strtoupper($new['kind']));
                        $result->statuses++;
                    } catch (LeantimeExceptionInterface $e) {
                        // Someone may have added it since the review (another import): use theirs.
                        unset($this->statusLabelsByProject[$projectId]);
                        $statusOf[$key] = $this->statusIdByName($new['name'], $projectId);
                        if ($statusOf[$key] === null) {
                            $result->notes[] = sprintf($this->language->__('notification.import_status_not_added'), $new['name'], $e->getClientMessage());
                            $statusOf[$key] = $this->statusIdFor('kind:'.$new['kind'], $projectId);
                        }
                    }
                    // Read the project's statuses again for the next lookup.
                    unset($this->statusLabelsByProject[$projectId]);
                }
            }
            $row['status'] = $statusOf[$key];
        }
        unset($row);

        return $values;
    }

    /**
     * A status name as names are compared: entities read (older names were stored escaped, so
     * "R&D" may be "R&amp;D") and lower case in any script. Tickets::addStatusLabel() compares
     * names the same way.
     */
    private static function statusName(string $name): string
    {
        return mb_strtolower(html_entity_decode(trim($name), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * Edit From / Edit To as the ticket service saves them. They come from their own columns;
     * without a value they are left out, so a new item has no work dates and an existing one
     * keeps its own.
     *
     * @param  array<string, mixed>  $ticket  The row, mapped to Leantime fields.
     * @return array<string, mixed>
     */
    private function withWorkDates(array $ticket): array
    {
        foreach (['editFrom', 'editTo'] as $workDate) {
            if (! array_key_exists($workDate, $ticket)) {
                continue;
            }

            $workDateValue = $this->workDateValue((string) $ticket[$workDate]);
            if ($workDateValue === null) {
                unset($ticket[$workDate]);
            } else {
                $ticket[$workDate] = $workDateValue;
            }
        }

        return $ticket;
    }

    /**
     * Prepares an Edit From / Edit To cell for the ticket service.
     *
     * A cell with a time keeps it (the parsed date-time is passed on). A date-only cell is
     * passed in the user's date format, so the service sets the start of the day for Edit From
     * and the end of the day for Edit To; an ISO date-only string would otherwise pick up the
     * current time of day.
     *
     * @param  string  $value  The cell value.
     * @return CarbonImmutable|string|null The value to save, or null for a blank or unreadable cell.
     */
    private function workDateValue(string $value): CarbonImmutable|string|null
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        try {
            $date = $this->parseImportDate($value);
        } catch (\Exception) {
            return null;
        }

        // A time looks like 09:00, or 090000 in compact ISO 8601 (20261125T090000Z).
        $hasTime = preg_match('/\d{1,2}:\d{2}|\d{8}T\d{4}/i', $value) === 1;

        return $hasTime ? $date : $date->formatDateForUser();
    }

    /**
     * Reads a date or time from the file (see ImportDates::parse()).
     *
     * An impossible date or time (2026-02-31T09:00Z, 2026-02-31 09:00, 2026-11-25 25:00) is
     * refused, not rolled over to the next month or day, so the check step flags it for
     * correction.
     *
     * @throws \Exception When the value isn't a date.
     */
    private function parseImportDate(string $value): CarbonImmutable
    {
        return (new ImportDates)->parse($value);
    }

    /**
     * To-do types a file can set: every ticket type except subtask, which needs a parent.
     *
     * @return array<int, string>
     */
    private function importableTicketTypes(): array
    {
        return array_values(array_diff($this->ticketService->getTicketTypes(), ['subtask']));
    }

    /**
     * Keeps the chosen project for rows that don't name one, if it exists.
     *
     * @param  int|null  $projectId  The chosen project, or null.
     */
    private function setDefaultProject(?int $projectId): void
    {
        $this->defaultProjectId = null;
        $this->projectNames = [];
        $this->newProjects = [];

        if ($projectId === null || $projectId <= 0) {
            return;
        }

        $project = $this->projectService->getProject($projectId);
        if (is_array($project) && isset($project['id'])) {
            $this->defaultProjectId = (int) $project['id'];
            $this->projectNames[$this->defaultProjectId] = (string) ($project['name'] ?? $projectId);
        }
    }

    /**
     * The file column matched to a Leantime field, or '' when none is.
     *
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields  Column mappings.
     * @param  string  $leantimeField  The Leantime field.
     */
    private function columnFor(array $fields, string $leantimeField): string
    {
        foreach ($fields as $item) {
            if ($item['leantimeField'] === $leantimeField) {
                return (string) $item['sourceField'];
            }
        }

        return '';
    }

    /**
     * A review message in the person's language.
     *
     * @param  string  $key  Language key of the message.
     * @param  mixed  ...$args  Values for its placeholders.
     */
    private function flag(string $key, mixed ...$args): string
    {
        $message = sprintf($this->language->__($key), ...$args);

        // Row messages take the row number first; the review lists them in row order.
        if (str_starts_with($key, 'notification.import_row_') && is_int($args[0] ?? null)) {
            $this->flagRows[$message] = $args[0];
        }

        return $message;
    }

    /**
     * Puts the messages about the whole file first, then the row messages in row order, so all
     * problems of one row are listed together. Messages of one row keep their order.
     *
     * @param  array<int, string>  $flags  Review messages.
     * @return array<int, string>
     */
    private function inRowOrder(array $flags): array
    {
        $order = array_keys($flags);
        usort($order, fn (int $a, int $b): int => [$this->flagRows[$flags[$a]] ?? 0, $a] <=> [$this->flagRows[$flags[$b]] ?? 0, $b]);

        return array_map(fn (int $key) => $flags[$key], $order);
    }

    /**
     * A row message about one cell. Besides the full message, the review page shows a short one
     * (the notification.import_cell_* twin of the key, same arguments) in that cell.
     *
     * @param  string  $column  The column of the file the cell is in; '' when there is none.
     * @param  string  $key  A notification.import_row_* key; its first argument is the row number.
     */
    private function cellFlag(string $column, string $key, mixed ...$args): string
    {
        $message = $this->flag($key, ...$args);

        if ($column !== '' && is_int($args[0] ?? null)) {
            $cellKey = str_replace('notification.import_row_', 'notification.import_cell_', $key);
            $this->cellProblems[$args[0]][$column][] = sprintf($this->language->__($cellKey), ...$args);
            $this->cellMessages[$message] = true;

            if (in_array($key, self::FIXABLE_PROBLEMS, true)) {
                // The second argument is the cell's value (the project of an empty Project cell has none).
                $value = $key === 'notification.import_row_project_empty' ? '' : trim((string) ($args[1] ?? ''));
                $this->fixableCells[$column][$key][$value][] = $args[0];
            }
        }

        return $message;
    }

    /**
     * A skipped value ("Skip for now" on the check step, ReviewFixes::EMPTY) leaves the cell
     * empty. Only the assignee keeps the marker: an empty assignee cell on a row that updates
     * a to-do keeps its assignee, the marker clears it.
     *
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields  Column matches.
     * @param  array<int|string, array<string, mixed>>  $values  Rows.
     * @return array<int|string, array<string, mixed>>
     */
    private function withSkippedCellsEmpty(array $fields, array $values): array
    {
        $columns = [];
        foreach ($fields as $match) {
            if ($match['leantimeField'] !== 'editorId') {
                $columns[] = $match['sourceField'];
            }
        }

        foreach ($values as &$row) {
            foreach ($columns as $column) {
                if (($row[$column] ?? null) === ReviewFixes::EMPTY) {
                    $row[$column] = '';
                }
            }
        }
        unset($row);

        return $values;
    }

    /**
     * What the last review found, for the review page: short messages per cell, and the
     * messages about the whole file or a row without a column of its own.
     *
     * @param  array<int, string>  $flags  The messages parseValues() returned.
     * @return array{cells: array<int, array<string, array<int, string>>>, general: array<int, string>, fixable: array<string, array<string, array<string, array<int, int>>>>}
     */
    public function reviewProblems(array $flags): array
    {
        return [
            'cells' => $this->cellProblems,
            'fixable' => $this->fixableCells,
            'general' => array_values(array_filter(array_unique($flags), fn (string $flag): bool => ! isset($this->cellMessages[$flag]))),
        ];
    }

    /**
     * The rows as the last review read them: people, projects and statuses resolved to ids,
     * priorities and numbers normalised. Keyed like the rows given to parseValues().
     *
     * @return array<int|string, array<string, mixed>>
     */
    public function reviewedValues(): array
    {
        return $this->reviewedValues;
    }

    /**
     * The name of a Leantime field as the matching step shows it.
     *
     * @param  string  $entity  Entity key.
     * @param  string  $field  Field key.
     */
    private function fieldName(string $entity, string $field): string
    {
        return app()->make(LeantimeEntities::class)->availableLeantimeEntities[$entity]['fields'][$field]['name'] ?? $field;
    }

    /**
     * Flags each required field that no column is matched to.
     *
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields  Column mappings.
     * @param  string  $entity  Entity key.
     * @param  array<int, string>  $required  Required field keys.
     * @return array<int, string>
     */
    private function requiredColumnFlags(array $fields, string $entity, array $required): array
    {
        $flags = [];
        foreach ($required as $field) {
            if ($this->columnFor($fields, $field) === '') {
                $flags[] = $this->flag('notification.import_column_required', $this->fieldName($entity, $field));
            }
        }

        return $flags;
    }

    /**
     * The project of each of the given to-dos or milestones, read for all of them at once, only
     * where the person importing can open that project. Ids that don't exist, or are in a project
     * they can't open, are left out. Not exposed over JSON-RPC.
     *
     * @param  array<int, int>  $itemIds
     * @return array<int, int> Item id => project id.
     */
    public function projectsOfItems(array $itemIds): array
    {
        $itemIds = array_values(array_unique(array_filter(array_map(intval(...), $itemIds), fn (int $id): bool => $id > 0)));
        if ($itemIds === []) {
            return [];
        }

        $userId = (int) session('userdata.id');
        $canOpen = [];
        $projects = [];
        foreach ($this->ticketRepository->getProjectIdsOfTickets($itemIds) as $itemId => $projectId) {
            if ($projectId > 0 && ($canOpen[$projectId] ??= $this->projectService->isUserAssignedToProject($userId, $projectId))) {
                $projects[(int) $itemId] = (int) $projectId;
            }
        }

        return $projects;
    }

    /**
     * The stored status and project of each of the given to-dos, read for all of them at once, only
     * where the person importing can open that project: an update that sets no status keeps this
     * one. Ids that don't exist, or are in a project they can't open, are left out. Not exposed
     * over JSON-RPC.
     *
     * @param  array<int, int>  $itemIds
     * @return array<int, array{status: int, projectId: int}> Item id => its status and project.
     */
    public function storedStatuses(array $itemIds): array
    {
        $itemIds = array_values(array_unique(array_filter(array_map(intval(...), $itemIds), fn (int $id): bool => $id > 0)));
        if ($itemIds === []) {
            return [];
        }

        $userId = (int) session('userdata.id');
        $canOpen = [];
        $statuses = [];
        foreach ($this->ticketRepository->getTicketsStatusAndProject($itemIds) as $itemId => $stored) {
            $projectId = $stored['projectId'];
            if ($projectId > 0 && ($canOpen[$projectId] ??= $this->projectService->isUserAssignedToProject($userId, $projectId))) {
                $statuses[(int) $itemId] = $stored;
            }
        }

        return $statuses;
    }

    /**
     * The project a row's to-dos are in: its own (Project column or the chosen project), or for an
     * update that names none, the one its to-do is in (STORED_PROJECT). 0 when neither is known.
     *
     * @param  array<string, mixed>  $row  One row after the check step.
     */
    public function projectOf(array $row): int
    {
        return (int) ($row['projectId'] ?? $row[self::STORED_PROJECT] ?? 0);
    }

    /**
     * Notes the project of each update row that names none (STORED_PROJECT), read for all of
     * them at once. A to-do the person can't open gets none, as before: its update is refused
     * at import. A file column of the same name is dropped first, so only this sets it.
     *
     * @param  array<int, array<string, mixed>>  $values  Rows; STORED_PROJECT is set on them.
     * @param  string  $idColumn  The column matched to Id, or ''.
     */
    private function addStoredProjects(array &$values, string $idColumn): void
    {
        $ids = [];
        foreach ($values as &$row) {
            unset($row[self::STORED_PROJECT]);
            if (! isset($row['projectId']) && $this->isUpdateRow($row, $idColumn) && $this->isWholeId($row[$idColumn])) {
                $ids[] = (int) $row[$idColumn];
            }
        }
        unset($row);
        if ($ids === []) {
            return;
        }

        $stored = $this->ticketRepository->getProjectIdsOfTickets($ids);
        $userId = (int) session('userdata.id');
        $canOpen = [];
        foreach ($values as &$row) {
            if (isset($row['projectId']) || ! $this->isUpdateRow($row, $idColumn) || ! $this->isWholeId($row[$idColumn])) {
                continue;
            }
            $projectId = $stored[(int) $row[$idColumn]] ?? 0;
            if ($projectId > 0 && ($canOpen[$projectId] ??= $this->projectService->isUserAssignedToProject($userId, $projectId))) {
                $row[self::STORED_PROJECT] = $projectId;
            }
        }
        unset($row);
    }

    /**
     * Whether a row updates an existing item: its Id cell isn't blank (see hasId()).
     *
     * @param  array<string, mixed>  $row  One row.
     * @param  string  $idColumn  The column matched to Id, or ''.
     */
    private function isUpdateRow(array $row, string $idColumn): bool
    {
        return $idColumn !== '' && $this->hasId($row[$idColumn] ?? null);
    }

    /**
     * Rows that would add a to-do or milestone without a title: Leantime can't save one, so the
     * check step names the row before anything is imported. An update with an empty title keeps
     * the one it has (see withoutEmptyUpdateTitle()).
     *
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields  Column mappings.
     * @param  array<int|string, array<string, mixed>>  $values  Rows from the file.
     * @param  string  $idColumn  The column matched to Id ('' when none).
     * @return array<int, string>
     */
    private function titleFlags(array $fields, array $values, string $idColumn): array
    {
        $column = $this->columnFor($fields, 'headline');
        if ($column === '') {
            return [];
        }

        $flags = [];
        foreach ($values as $index => $row) {
            if (trim((string) ($row[$column] ?? '')) === '' && ! $this->isUpdateRow($row, $idColumn)) {
                $flags[] = $this->cellFlag($column, 'notification.import_row_title_empty', $this->rowNumber($index));
            }
        }

        return $flags;
    }

    /**
     * An update whose title cell is empty keeps the to-do's or milestone's own title:
     * updateTicket() would otherwise save it without one.
     *
     * @param  array<string, mixed>  $ticket  The row, mapped to Leantime fields.
     * @return array<string, mixed>
     */
    private function withoutEmptyUpdateTitle(array $ticket): array
    {
        if (array_key_exists('headline', $ticket) && trim((string) $ticket['headline']) === '' && $this->hasId($ticket['id'] ?? null)) {
            unset($ticket['headline']);
        }

        return $ticket;
    }

    /**
     * Sets each row's assignee from the column matched to it: an email address or a person's
     * full name. A new row with an empty cell is left unassigned; an update row with an empty
     * cell, or without the column, keeps its assignee. Without the column, new rows are
     * assigned to the person importing. A cell chosen as ADD_TO_TEAM marks the row JOINS_TEAM.
     *
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields  Column mappings.
     * @param  array<int, array<string, mixed>>  $values  Rows; editorId is set on them.
     * @param  string  $idColumn  The column matched to Id, or ''.
     * @return array<int, string> A message for each person that can't be found.
     */
    private function assigneeFlags(array $fields, array &$values, string $idColumn): array
    {
        $column = $this->columnFor($fields, 'editorId');
        $flags = [];

        foreach ($values as $index => &$row) {
            // The cell is read first: the column itself may be called editorId.
            $person = $column !== '' ? trim((string) ($row[$column] ?? '')) : '';
            unset($row['editorId'], $row[self::JOINS_TEAM]);
            $isUpdate = $this->isUpdateRow($row, $idColumn);
            // Chosen on the check step for someone the import adds to the project team first.
            $joinsTeam = str_starts_with($person, self::ADD_TO_TEAM);
            if ($joinsTeam) {
                $person = trim(substr($person, strlen(self::ADD_TO_TEAM)));
            }

            if ($column === '') {
                if (! $isUpdate) {
                    $row['editorId'] = session('userdata.id');
                }

                continue;
            }

            // "Leave unassigned" chosen on the check step: clear the assignee, on updates too.
            if ($person === ReviewFixes::EMPTY) {
                $row['editorId'] = '';

                continue;
            }
            if ($person === '') {
                if (! $isUpdate) {
                    $row['editorId'] = '';
                }

                continue;
            }

            $found = $this->findPerson($person);
            if (is_int($found)) {
                $row['editorId'] = $found;
                if ($joinsTeam) {
                    $row[self::JOINS_TEAM] = true;
                }
            } else {
                $flags[] = $this->cellFlag($column, $found, $this->rowNumber($index), $person);
            }
        }
        unset($row);

        return $flags;
    }

    /**
     * Finds an active person by email address or by full name.
     *
     * @param  string  $person  An email address or a full name.
     * @return int|string The person's id, or the language key of why no one matched.
     */
    private function findPerson(string $person): int|string
    {
        if (str_contains($person, '@')) {
            return $this->userIdByEmail($person) ?: 'notification.import_row_unknown_email';
        }

        $ids = $this->peopleByName()[self::normalisedName($person)] ?? [];

        if (count($ids) === 1) {
            return $ids[0];
        }

        return $ids === [] ? 'notification.import_row_unknown_person' : 'notification.import_row_person_ambiguous';
    }

    /**
     * Active people by lower-case full name ("ada lovelace"), loaded once per review.
     *
     * @return array<string, array<int, int>>
     */
    private function peopleByName(): array
    {
        if ($this->peopleByName !== null) {
            return $this->peopleByName;
        }

        $this->peopleByName = [];
        foreach ($this->userService->getAll(true) ?: [] as $user) {
            $name = self::normalisedName(($user['firstname'] ?? '').' '.($user['lastname'] ?? ''));
            if ($name !== '') {
                $this->peopleByName[$name][] = (int) $user['id'];
            }
        }

        return $this->peopleByName;
    }

    /**
     * A name in lower case with single spaces, for comparing people's names.
     *
     * @param  string  $name  A name.
     */
    public static function normalisedName(string $name): string
    {
        return mb_strtolower(preg_replace('/\s+/u', ' ', trim($name)) ?? '');
    }

    /**
     * Sets each row's project from the column matched to Project, or from the project chosen
     * on the matching step for new rows that don't name one. Update rows without a project
     * keep theirs.
     *
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields  Column mappings.
     * @param  array<int, array<string, mixed>>  $values  Rows; projectId is set on them.
     * @param  string  $idColumn  The column matched to Id, or ''.
     * @return array<int, string>
     */
    private function projectFlags(array $fields, array &$values, string $idColumn): array
    {
        $column = $this->columnFor($fields, 'projectName');
        $allProjects = $column !== '' ? $this->projectService->getAllProjects() : [];
        // Strategies and programs don't hold to-dos or milestones (#4015). New rows naming one are
        // flagged; an update row keeps its project and the save decides.
        $todoProjectIds = array_map('intval', array_column($this->projectService->todoProjects($allProjects), 'id'));
        $flags = [];
        $needsProject = false;

        foreach ($values as $index => &$row) {
            // The cell is read first: the column itself may be called projectId.
            $name = $column !== '' ? trim((string) ($row[$column] ?? '')) : '';
            unset($row['projectId'], $row[self::NEW_PROJECT_NAME]);

            if ($name === '') {
                if ($this->isUpdateRow($row, $idColumn)) {
                    continue;
                }

                if ($this->defaultProjectId !== null) {
                    $row['projectId'] = $this->defaultProjectId;
                } elseif ($column !== '') {
                    $flags[] = $this->cellFlag($column, 'notification.import_row_project_empty', $this->rowNumber($index));
                } else {
                    $needsProject = true;
                }

                continue;
            }

            // "Create “Website v2”": a stand-in id until the import creates it (see NEW_PROJECT).
            if (str_starts_with($name, self::NEW_PROJECT)) {
                $newName = trim(substr($name, strlen(self::NEW_PROJECT)));
                $existing = $newName !== '' ? $this->projectService->getProjectIdByName($allProjects, $newName) : false;
                if ($existing && ! in_array((int) $existing, $todoProjectIds, true) && ! $this->isUpdateRow($row, $idColumn)) {
                    $flags[] = $this->cellFlag($column, 'notification.import_row_project_is_container', $this->rowNumber($index), $newName);
                } elseif ($existing) {
                    $row['projectId'] = (int) $existing;
                    $this->projectNames[(int) $existing] = $newName;
                } elseif ($newName !== '' && $this->canCreateProjects()) {
                    $row['projectId'] = $this->newProjectId($newName);
                    $row[self::NEW_PROJECT_NAME] = $this->newProjects[$row['projectId']]['name'];
                    // An update row without a person, or whose person was skipped, keeps its
                    // assignee, who joins the new project's team with the others (else they
                    // couldn't open their to-do).
                    $personColumn = $this->columnFor($fields, 'editorId');
                    $personSkipped = $personColumn !== '' && in_array($personColumn, self::skippedColumns($row), true);
                    if ((! array_key_exists('editorId', $row) || $personSkipped) && $this->isUpdateRow($row, $idColumn)) {
                        $stored = $this->ticketService->getTicket((int) $row[$idColumn]);
                        if ($stored && (int) ($stored->editorId ?? 0) > 0) {
                            $row['editorId'] = (int) $stored->editorId;
                        }
                    }
                } else {
                    $flags[] = $this->cellFlag($column, 'notification.import_row_unknown_project', $this->rowNumber($index), $newName);
                }

                continue;
            }

            $projectId = $this->projectService->getProjectIdByName($allProjects, $name);
            if (! $projectId) {
                $flags[] = $this->cellFlag($column, 'notification.import_row_unknown_project', $this->rowNumber($index), $name);

                continue;
            }

            if (! in_array((int) $projectId, $todoProjectIds, true) && ! $this->isUpdateRow($row, $idColumn)) {
                $flags[] = $this->cellFlag($column, 'notification.import_row_project_is_container', $this->rowNumber($index), $name);

                continue;
            }

            $row['projectId'] = (int) $projectId;
            $this->projectNames[(int) $projectId] = $name;
        }
        unset($row);

        if ($needsProject) {
            array_unshift($flags, $this->flag('notification.import_choose_project'));
        }

        return $flags;
    }

    /**
     * The stand-in id (below 0) of a project the import creates, the same for every row that
     * names it, ignoring case. Counts its rows.
     *
     * @param  string  $name  The new project's name.
     */
    private function newProjectId(string $name): int
    {
        foreach ($this->newProjects as $id => $project) {
            if (mb_strtolower($project['name']) === mb_strtolower($name)) {
                $this->newProjects[$id]['rows']++;

                return $id;
            }
        }

        $id = -(count($this->newProjects) + 1);
        $this->newProjects[$id] = ['name' => $name, 'rows' => 1];
        $this->projectNames[$id] = $name;

        return $id;
    }

    /**
     * Whether the person importing may create projects (the import only creates them for people
     * who could create them by hand).
     */
    private function canCreateProjects(): bool
    {
        return app()->make(PermissionService::class)->currentUserCan(ProjectsPermissions::CREATE, null, true);
    }

    /**
     * Creates the projects the person chose to create on the check step, once per name, and
     * puts their rows into them. Each gets Leantime's defaults for a new project, visible only to
     * its team: the person importing and the people its rows are assigned to. Rows whose project
     * can't be created are not imported and are listed as failed.
     *
     * @param  array<int, array<string, mixed>>  $values  Rows from the parse step.
     * @param  ImportResult  $result  Gets the new projects and the rows that failed.
     * @return array<int, array<string, mixed>> The rows to import, with their new project's id.
     */
    private function createNewProjects(array $values, ImportResult $result): array
    {
        $names = [];
        $teams = [];
        // Leantime adds whoever creates a project to its team; they aren't added twice.
        $importer = (int) session('userdata.id');
        foreach ($values as $row) {
            $standIn = (int) ($row['projectId'] ?? 0);
            if ($standIn >= 0) {
                continue;
            }
            $names[$standIn] ??= trim((string) ($row[self::NEW_PROJECT_NAME] ?? ''));
            $editorId = (int) ($row['editorId'] ?? 0);
            if ($editorId > 0 && $editorId !== $importer) {
                $teams[$standIn][$editorId] = ['id' => $editorId, 'projectRole' => ''];
            }
        }
        if ($names === []) {
            return $values;
        }

        $ids = [];
        foreach ($names as $standIn => $name) {
            try {
                $id = $name !== '' ? $this->projectService->addProject([
                    'name' => $name,
                    'clientId' => 0,
                    'assignedUsers' => array_values($teams[$standIn] ?? []),
                    'psettings' => 'restricted',
                ]) : false;
            } catch (\Exception $e) {
                Log::error($e);
                $id = false;
            }
            if ($id !== false && $id > 0) {
                $ids[$standIn] = (int) $id;
                $result->projects[(int) $id] = $name;
            }
        }

        $kept = [];
        foreach ($values as $index => $row) {
            $standIn = (int) ($row['projectId'] ?? 0);
            if ($standIn < 0) {
                if (! isset($ids[$standIn])) {
                    $result->addFailure($this->rowNumber($index), sprintf($this->language->__('notification.import_project_not_created'), $names[$standIn] ?? ''));

                    continue;
                }
                $row['projectId'] = $ids[$standIn];
            }
            $kept[$index] = $row;
        }

        return $kept;
    }

    /**
     * Adds the people chosen to join a project team (JOINS_TEAM) to the team of their row's
     * project, once per person and project, through Projects::addUserToProject(). Only when the
     * person importing may edit projects company-wide, the permission that method declares (it
     * isn't enforced on calls inside the app, so it's checked here). Someone who can't be added
     * stays off the team, and the save of their row is refused as before.
     *
     * @param  array<int|string, array<string, mixed>>  $values  Rows with their projects created.
     */
    private function addChosenPeopleToTeams(array $values): void
    {
        $added = [];
        foreach ($values as $row) {
            $editorId = (int) ($row['editorId'] ?? 0);
            $projectId = $this->projectOf($row);
            if (empty($row[self::JOINS_TEAM]) || $editorId <= 0 || $projectId <= 0 || isset($added[$editorId.':'.$projectId])) {
                continue;
            }
            $added[$editorId.':'.$projectId] = true;
            if (! $this->canAddToTeams()) {
                return;
            }
            try {
                $this->projectService->addUserToProject($editorId, $projectId);
            } catch (\Exception $e) {
                Log::error($e);
            }
        }
    }

    /**
     * Whether the person importing may add people to project teams: company-wide projects.edit,
     * as Projects::addUserToProject() requires.
     */
    private function canAddToTeams(): bool
    {
        return $this->canAddToTeams ??= app()->make(PermissionService::class)->currentUserCan(ProjectsPermissions::EDIT, null, true);
    }

    /**
     * Turns priority names (Critical … Lowest) into Leantime's numbers and flags values that
     * are neither.
     *
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields  Column mappings.
     * @param  array<int, array<string, mixed>>  $values  Rows; the priority cell is rewritten.
     * @return array<int, string>
     */
    private function priorityFlags(array $fields, array &$values): array
    {
        $column = $this->columnFor($fields, 'priority');
        if ($column === '') {
            return [];
        }

        $labels = $this->ticketService->getPriorityLabels();
        $byName = [];
        foreach ($labels as $number => $label) {
            $byName[mb_strtolower((string) $label)] = (string) $number;
        }

        $flags = [];
        foreach ($values as $index => &$row) {
            $priority = trim((string) ($row[$column] ?? ''));
            if ($priority === '' || isset($labels[$priority])) {
                continue;
            }

            if (isset($byName[mb_strtolower($priority)])) {
                $row[$column] = $byName[mb_strtolower($priority)];

                continue;
            }

            $choices = [];
            foreach ($labels as $number => $label) {
                $choices[] = $number.' '.$label;
            }
            $flags[] = $this->cellFlag($column, 'notification.import_row_invalid_priority', $this->rowNumber($index), $priority, implode(', ', $choices));
        }
        unset($row);

        return $flags;
    }

    /**
     * Reads number cells written with a decimal comma (1,5) or thousands separators
     * (1.234,5 or 1,234.5) and flags cells that aren't numbers.
     *
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields  Column mappings.
     * @param  array<int, array<string, mixed>>  $values  Rows; number cells are rewritten.
     * @param  string  $entity  Entity key, for the field names.
     * @param  array<int, string>  $numberFields  Field keys that hold numbers.
     * @return array<int, string>
     */
    private function numberFlags(array $fields, array &$values, string $entity, array $numberFields): array
    {
        $flags = [];
        foreach ($numberFields as $field) {
            $column = $this->columnFor($fields, $field);
            if ($column === '') {
                continue;
            }

            foreach ($values as $index => &$row) {
                $cell = trim((string) ($row[$column] ?? ''));
                if ($cell === '') {
                    continue;
                }

                $number = self::normalisedNumber($cell);
                if ($number === null) {
                    $flags[] = $this->cellFlag($column, 'notification.import_row_not_a_number', $this->rowNumber($index), $cell, $this->fieldName($entity, $field));
                } else {
                    $row[$column] = $number;
                }
            }
            unset($row);
        }

        return $flags;
    }

    /**
     * A number cell as a plain decimal ("1,5" → "1.5", "1.234,5" → "1234.5",
     * "1,234.5" → "1234.5"), or null when it isn't a number. A single comma is read as a
     * decimal comma.
     *
     * @param  string  $cell  The cell value.
     */
    public static function normalisedNumber(string $cell): ?string
    {
        $cell = str_replace([' ', "\u{00A0}", "\u{202F}"], '', trim($cell));

        if (preg_match('/^-?\d+(\.\d+)?$/', $cell) === 1) {
            return $cell;
        }
        if (preg_match('/^-?\d+,\d+$/', $cell) === 1) {
            return str_replace(',', '.', $cell);
        }
        if (preg_match('/^-?\d{1,3}(\.\d{3})+(,\d+)?$/', $cell) === 1) {
            return str_replace(['.', ','], ['', '.'], $cell);
        }
        if (preg_match('/^-?\d{1,3}(,\d{3})+(\.\d+)?$/', $cell) === 1) {
            return str_replace(',', '', $cell);
        }

        return null;
    }

    /**
     * Spreadsheet row number of a record: the row the provider recorded (ROW_KEY) or, without
     * one, headings on row 1 and the first record on row 2.
     *
     * @param  int|string  $index  Record index in the rows being handled.
     */
    private function rowNumber(int|string $index): int
    {
        return $this->sheetRows[$index] ?? (int) $index + 2;
    }

    /**
     * Keeps the reviewed rows and, for the import page, stores them for the import step, with
     * a token the import step claims once.
     *
     * Rows the review flagged are not stored (and an earlier clean review is cleared), so a
     * request straight to the import step can't import rows the review rejected.
     *
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields  Column mappings.
     * @param  array<int, array<string, mixed>>  $values  Rows after the parse step.
     * @param  array<int, string>  $flags  What the review found; empty when the rows can be imported.
     */
    private function cacheSerializedFieldValues(array $fields, array $values, array $flags): void
    {
        $this->reviewedValues = $values;

        // An assistant's review imports from reviewedValues(); nothing is stored or cleared.
        if (! $this->keepForImport) {
            return;
        }

        if ($flags !== []) {
            $this->reviewedRows->forget();

            return;
        }

        $this->reviewedRows->store($fields, $values, $this->reviewedEntity);
    }
}

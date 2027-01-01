<?php

namespace Leantime\Domain\Connector\Services;

use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Language;
use Leantime\Domain\Auth\Models\Roles;
use Leantime\Domain\Projects\Permissions\ProjectsPermissions;
use Leantime\Domain\Projects\Services\Projects;
use Leantime\Domain\Tickets\Services\Tickets;
use Leantime\Domain\Users\Services\Users;

/**
 * Choices on the check step that change every row with the same value at once: assign
 * "Zed Nobody" to a person, treat "Urgent" as Critical, treat "Waiting" as an in-progress status,
 * put the rows of an unknown project into one, set a due date where the file has none. The file itself isn't changed: the choices are
 * applied to the rows before they are reviewed again, and imported with them.
 */
class ReviewFixes
{
    /** A choice that empties the cells (leave unassigned). */
    public const EMPTY = '__empty__';

    /** Which kind of choice each fixable problem gets. */
    private const KIND_OF_PROBLEM = [
        'notification.import_row_unknown_person' => 'person',
        'notification.import_row_unknown_email' => 'person',
        'notification.import_row_person_ambiguous' => 'person',
        'notification.import_row_assignee_not_on_team' => 'person',
        'notification.import_row_unknown_project' => 'project',
        'notification.import_row_project_is_container' => 'project',
        'notification.import_row_project_empty' => 'project',
        'notification.import_row_invalid_priority' => 'priority',
        'notification.import_row_invalid_type' => 'type',
        'notification.import_row_invalid_effort' => 'effort',
        Connector::UNKNOWN_STATUS => 'status',
    ];

    /**
     * What "Skip for now" saves for each kind of choice: the row is imported without the value
     * (a person's to-do stays unassigned, a status becomes the project's New status, a type
     * becomes Task) and listed on the Done page. A project can't be skipped: a row needs one.
     */
    private const SKIP_VALUES = [
        'person' => self::EMPTY,
        'status' => 'kind:new',
        'effort' => self::EMPTY,
        'priority' => self::EMPTY,
        'type' => 'task',
    ];

    /**
     * "Use one status for all of these": the answer for every value of the question left at
     * "Choose…". This one, followed by a kind, adds each value as a new status of that kind.
     */
    public const EACH_NEW_STATUS = '__eachNewStatus:';

    /** Entities whose empty Assigned To and Due Date cells can be filled in for all rows. */
    private const FILLABLE_ENTITIES = ['tickets', 'milestones'];

    /** The language key of the usual status of each kind, as the to-dos show it. */
    private const STATUS_KIND_NAMES = ['new' => 'status.new', 'inprogress' => 'status.in_progress', 'done' => 'status.done'];

    /** @var array<string, array<string, string>> Options per kind: value to save => label. */
    private array $options = [];

    /** @var array<int, array<string, true>> Email addresses of the people each project's to-dos can be assigned to. */
    private array $assignable = [];

    /** @var array<string, true>|null The people whose role sees all projects (see seeingAllProjects()). */
    private ?array $seeingAllProjects = null;

    public function __construct(
        private readonly Users $userService,
        private readonly Projects $projectService,
        private readonly Tickets $ticketService,
        private Language $language,
        private ?PermissionService $permissions = null,
    ) {}

    /**
     * The choices sent from the check step, without the one being undone. Choices already made
     * come as fixes[…]; choices made now come as choose[…] and replace a made choice for the same
     * file value. A choice left at "Choose…" changes nothing, so the made choice stays, unless
     * the question's "Use one for all" (chooseAll) answers it.
     *
     * A new status is named after the file's value: a "to" that names another one is dropped.
     *
     * @param  array<string, mixed>  $params  The posted form: fixes[hash][column|from|to], choose[hash][column|from|to], chooseAll, undoFix.
     * @return array<string, array{column: string, from: string, to: string, skipped?: bool}> Keyed by fixKey().
     */
    public function fromRequest(array $params): array
    {
        $fixes = [];
        $all = is_string($params['chooseAll'] ?? null) ? trim($params['chooseAll']) : '';
        foreach (['fixes', 'choose'] as $group) {
            foreach ((array) ($params[$group] ?? []) as $fix) {
                // A value left at "Choose…" arrives as null (ConvertEmptyStringsToNull).
                if (! is_array($fix) || ! isset($fix['column']) || ! is_string($fix['column']) || ! (is_string($fix['to'] ?? null) || ($fix['to'] ?? null) === null)) {
                    continue;
                }
                $to = trim((string) ($fix['to'] ?? ''));
                $from = trim((string) ($fix['from'] ?? ''));
                if ($to === '' && $group === 'choose' && $all !== '') {
                    // "Add each as a new status": each value becomes a status of its own name.
                    $to = str_starts_with($all, self::EACH_NEW_STATUS)
                        ? ($from !== '' ? Connector::NEW_STATUS.substr($all, strlen(self::EACH_NEW_STATUS)).':'.$from : '')
                        : $all;
                }
                if ($to === '' || ! self::isAllowed($from, $to)) {
                    continue;
                }
                $fixes[self::fixKey($fix['column'], $from)] = ['column' => $fix['column'], 'from' => $from, 'to' => $to]
                    + (! empty($fix['skipped']) ? ['skipped' => true] : []);
            }
        }

        unset($fixes[(string) ($params['undoFix'] ?? '')]);

        return $fixes;
    }

    /**
     * Whether a choice may be made for a file value: a new status must be one of the kinds and
     * named after the value it answers, so no choice can add a status of another name. Every
     * caller (the check step, JSON-RPC and the MCP tools) checks choices with this.
     */
    public static function isAllowed(string $from, string $to): bool
    {
        if (! str_starts_with($to, Connector::NEW_STATUS)) {
            return true;
        }

        return (Connector::newStatus($to)['name'] ?? null) === trim($from);
    }

    /**
     * The rows with the choices applied: each cell whose value in the file is a choice's "from"
     * gets its "to". Choices are matched against the file's values, not against values another
     * choice wrote, so they can't overwrite each other and their order doesn't matter.
     *
     * "Leave unassigned" stays in the cell as EMPTY, so the review can clear the assignee of a
     * row that updates a to-do (an empty cell there keeps the current assignee).
     *
     * An answer for empty cells (the project, person or due date of rows without one) is for
     * new rows only: on a row that updates a to-do, an empty cell keeps what the to-do has, so
     * the answer doesn't move it to another project or overwrite its person or date.
     *
     * @param  array<int|string, array<string, mixed>>  $values  The rows as in the file.
     * @param  array<string, array{column: string, from: string, to: string, skipped?: bool}>  $fixes
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields  Column matches; the one matched to Id says which rows are updates.
     * @return array<int|string, array<string, mixed>>
     */
    public function apply(array $values, array $fixes, array $fields = []): array
    {
        $idColumn = '';
        foreach ($fields as $match) {
            if ($match['leantimeField'] === 'id') {
                $idColumn = $match['sourceField'];
                break;
            }
        }

        // Column => file value => the choice: one lookup per cell instead of a pass per choice.
        $byColumn = [];
        foreach ($fixes as $fix) {
            // Leaving empty cells empty changes nothing.
            if ($fix['from'] === '' && $fix['to'] === self::EMPTY) {
                continue;
            }
            $byColumn[$fix['column']][$fix['from']] = $fix;
        }
        if ($byColumn === []) {
            return $values;
        }

        foreach ($values as &$row) {
            $isUpdate = $idColumn !== '' && trim((string) ($row[$idColumn] ?? '')) !== '';
            foreach ($byColumn as $column => $fixOf) {
                if (! array_key_exists($column, $row)) {
                    continue;
                }
                // The file's value: each cell is read once, so one choice can't overwrite another's.
                $inFile = trim((string) $row[$column]);
                $fix = $fixOf[$inFile] ?? null;
                // An update's empty cell keeps what the to-do has.
                if ($fix === null || ($inFile === '' && $isUpdate)) {
                    continue;
                }
                $row[$column] = $fix['to'];
                // "Skip for now": the import keeps the file's value in the to-do's description,
                // tags it, and lists it on the Done page to finish.
                if (! empty($fix['skipped'])) {
                    $marked = Connector::skippedColumns($row);
                    $marked[] = (string) $column;
                    $row[Connector::SKIPPED] = implode(Connector::SKIPPED_SEPARATOR, array_unique($marked));
                    $row[Connector::SKIPPED_FROM][$column] = $fix['from'];
                }
            }
        }
        unset($row);

        return $values;
    }

    /**
     * Whether a cell has a problem no question answers (a due date that isn't a date, a number
     * too big): the file has to be fixed, so that comes before the questions.
     *
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields  Column matches.
     * @param  array<int, array<string, array<int, string>>>  $cells  Messages per row and column, from Connector::reviewProblems().
     * @param  array<string, array<string, array<string, array<int, int>>>>  $fixable  From Connector::reviewProblems().
     */
    public function hasUnanswerableCells(array $fields, array $cells, array $fixable): bool
    {
        $fieldOf = array_column($fields, 'leantimeField', 'sourceField');
        $answerable = [];
        foreach ($fixable as $column => $byProblem) {
            foreach ($byProblem as $problem => $byValue) {
                if ($this->kindOf((string) $problem, (string) $column, $fieldOf) === null) {
                    continue;
                }
                foreach ($byValue as $rows) {
                    // One message per flag, like the cell's messages.
                    foreach ($rows as $rowNumber) {
                        $answerable[$rowNumber][$column] = ($answerable[$rowNumber][$column] ?? 0) + 1;
                    }
                }
            }
        }

        foreach ($cells as $rowNumber => $byColumn) {
            foreach ($byColumn as $column => $messages) {
                if (count($messages) > ($answerable[$rowNumber][$column] ?? 0)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The kind of question a problem gets (person, project, status, …), or null when none does.
     * A person question only for the assignee column (an idea's author is fixed in the file).
     *
     * @param  string  $problem  The problem's language key.
     * @param  string  $column  The file's column.
     * @param  array<string, string>  $fieldOf  Column => Leantime field.
     */
    private function kindOf(string $problem, string $column, array $fieldOf): ?string
    {
        $kind = self::KIND_OF_PROBLEM[$problem] ?? null;

        return $kind === 'person' && ($fieldOf[$column] ?? '') !== 'editorId' ? null : $kind;
    }

    /**
     * The choices to offer: one per fixable problem value, and for to-dos and milestones one for
     * the empty cells of Assigned To and Due Date. Choices already made are listed separately;
     * one whose result has a problem is offered again (and marked replaced).
     *
     * @param  string  $entity  Entity key.
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields  Column matches.
     * @param  array<int|string, array<string, mixed>>  $rawValues  The rows as in the file.
     * @param  array<string, array<string, array<string, array<int, int>>>>  $fixable  From Connector::reviewProblems().
     * @param  array<string, array{column: string, from: string, to: string, skipped?: bool}>  $applied  Choices already made.
     * @param  array<string, array<string, mixed>>  $leantimeFields  The entity's fields (names).
     * @param  array<int|string, array<string, mixed>>  $reviewedValues  The rows as the review read them (Connector::reviewedValues()), keyed like $rawValues: their projects say whose team a person question offers.
     * @return array{open: array<int, array{key: string, column: string, from: string, label: string, rows: int, milestones: int, kind: string, options: array<string, string>, skip: ?string, optional: bool, chosen: ?string, fieldName: string, problem?: string, teamOnly?: bool}>, applied: array<int, array{key: string, column: string, from: string, to: string, skipped: bool, kind: string, optional: bool, label: string, fieldName: string, toLabel: string, replaced: bool, options?: array<string, string>}>}
     */
    public function choices(string $entity, array $fields, array $rawValues, array $fixable, array $applied, array $leantimeFields, array $reviewedValues = []): array
    {
        $open = [];
        // Each row's project: a person question offers the team of its rows' projects.
        $projectOfRow = [];
        foreach ($rawValues as $index => $row) {
            $projectOfRow[(int) ($row[Connector::ROW_KEY] ?? ((int) $index + 2))] = (int) ($reviewedValues[$index]['projectId'] ?? $reviewedValues[$index][Connector::STORED_PROJECT] ?? 0);
        }
        $fieldOf = [];
        foreach ($fields as $match) {
            $fieldOf[(string) $match['sourceField']] = (string) $match['leantimeField'];
        }

        // The file's rows by spreadsheet row number, to find what a flagged cell said in the file.
        $rawByRow = [];
        foreach ($rawValues as $index => $row) {
            $rawByRow[(int) ($row[Connector::ROW_KEY] ?? ((int) $index + 2))] = $row;
        }

        foreach ($fixable as $column => $byProblem) {
            foreach ($byProblem as $problem => $byValue) {
                $kind = $this->kindOf((string) $problem, (string) $column, $fieldOf);
                if ($kind === null) {
                    continue;
                }
                foreach ($byValue as $value => $rows) {
                    // A choice is about the value in the file. When an earlier choice put this value
                    // there (Ben, who isn't on the team, for "Zed Nobody"), the new choice replaces it.
                    foreach (array_unique($rows) as $rowNumber) {
                        $from = isset($rawByRow[$rowNumber]) ? trim((string) ($rawByRow[$rowNumber][$column] ?? '')) : (string) $value;
                        $key = self::fixKey($column, $from);
                        // Why it needs an answer (no one has the name, not on the team, …).
                        $open[$key] ??= ['problem' => $problem] + $this->choice($key, $column, $from, $kind, 0, $leantimeFields[$fieldOf[$column] ?? '']['name'] ?? $column);
                        // A project Leantime doesn't have can be created, first in the list.
                        if ($problem === 'notification.import_row_unknown_project' && $from !== '' && ! isset($open[$key]['options'][Connector::NEW_PROJECT.$from]) && $this->canCreateProjects()) {
                            $open[$key]['options'] = [Connector::NEW_PROJECT.$from => $this->createLabel($from)] + $open[$key]['options'];
                        }
                        // A status the project doesn't have can be added to it, after the usual ones.
                        if ($problem === Connector::UNKNOWN_STATUS && $from !== '' && $this->canEditProjects()) {
                            $open[$key]['options'] += $this->newStatusOptions($from);
                        }
                        $open[$key]['rows']++;
                        // A row that becomes a milestone (a milestone file's, a board's list, an epic) is counted as one.
                        if ($entity === 'milestones' || ($rawByRow[$rowNumber][Connector::ROW_KIND] ?? '') === 'milestone') {
                            $open[$key]['milestones']++;
                        }
                    }
                }
            }
        }

        if (in_array($entity, self::FILLABLE_ENTITIES, true)) {
            foreach (['editorId' => 'person', 'dateToFinish' => 'date'] as $field => $kind) {
                $column = array_search($field, $fieldOf, true);
                if ($column === false) {
                    continue;
                }
                $key = self::fixKey($column, '');
                // New rows only: an update's empty cell keeps what its to-do has (see apply()).
                $idColumn = (string) array_search('id', $fieldOf, true);
                $empty = count(array_filter($rawValues, fn (array $row): bool => trim((string) ($row[$column] ?? '')) === ''
                    && ($idColumn === '' || trim((string) ($row[$idColumn] ?? '')) === '')));
                if ($empty > 0 && ! isset($open[$key]) && ! isset($applied[$key])) {
                    // Filling empty cells is optional: the rows import without it (Customize offers it).
                    $open[$key] = ['optional' => true] + $this->choice($key, $column, '', $kind, $empty, $leantimeFields[$field]['name'] ?? $column);
                }
            }
        }

        // People: the team of the rows' projects first, then the others, whom the import adds
        // to the team, only for someone who may; for anyone else, only the team. The projects
        // are those of every row the answer changes (apply() changes each cell with the file's
        // value, not only the flagged ones), so the answer fits all of them.
        $idColumn = (string) array_search('id', $fieldOf, true);
        $projectsOf = [];
        foreach ($open as $key => $choice) {
            if ($choice['kind'] === 'person') {
                foreach ($rawValues as $index => $row) {
                    if (! array_key_exists($choice['column'], $row) || trim((string) $row[$choice['column']]) !== $choice['from']
                        || ($choice['from'] === '' && $idColumn !== '' && trim((string) ($row[$idColumn] ?? '')) !== '')) {
                        continue;
                    }
                    $projectsOf[$key][$projectOfRow[(int) ($row[Connector::ROW_KEY] ?? ((int) $index + 2))] ?? 0] = true;
                }
                [$open[$key]['options'], $leftOut] = $this->personOptions(array_keys($projectsOf[$key] ?? []), $choice['from']);
                $open[$key]['teamOnly'] = $leftOut;
            }
        }

        $appliedList = [];
        foreach ($applied as $key => $fix) {
            $field = $fieldOf[$fix['column']] ?? '';
            $kind = match ($field) {
                'editorId' => 'person',
                'projectName' => 'project',
                'priority' => 'priority',
                'type' => 'type',
                'storypoints' => 'effort',
                'status' => 'status',
                'dateToFinish' => 'date',
                default => '',
            };
            $toLabel = match (true) {
                ! empty($fix['skipped']) => $this->language->__('label.import_fix_skipped'),
                $fix['to'] === self::EMPTY => $this->language->__('label.import_fix_unassigned'),
                str_starts_with($fix['to'], Connector::ADD_TO_TEAM) => $this->addToTeamLabel(substr($fix['to'], strlen(Connector::ADD_TO_TEAM))),
                str_starts_with($fix['to'], Connector::NEW_PROJECT) => $this->createLabel(substr($fix['to'], strlen(Connector::NEW_PROJECT))),
                Connector::newStatus($fix['to']) !== null => $this->newStatusOptions($fix['from'])[$fix['to']] ?? $fix['to'],
                default => $this->options($kind)[$fix['to']] ?? $fix['to'],
            };
            $appliedList[] = $fix + [
                'skipped' => false,
                'kind' => $kind,
                // Filling empty people or dates is optional; the project of rows without one isn't.
                'optional' => $fix['from'] === '' && $kind !== 'project',
                'key' => $key,
                // Being chosen again above, because what was chosen has a problem.
                'replaced' => isset($open[$key]),
                'label' => $this->label($fix['from'], $leantimeFields[$field]['name'] ?? $fix['column']),
                'fieldName' => (string) ($leantimeFields[$field]['name'] ?? $fix['column']),
                'toLabel' => $toLabel,
            ];
            // A project the file names can still be created instead of the one chosen.
            if ($kind === 'project' && $fix['from'] !== '' && $this->canCreateProjects()) {
                $appliedList[array_key_last($appliedList)]['options'] = [Connector::NEW_PROJECT.$fix['from'] => $this->createLabel($fix['from'])] + $this->options('project');
            }
            // A status can still be added instead of the one chosen, and the other way round.
            if ($kind === 'status' && $fix['from'] !== '' && $this->canEditProjects()) {
                $appliedList[array_key_last($appliedList)]['options'] = $this->options('status') + $this->newStatusOptions($fix['from']);
            }
            if (isset($open[$key])) {
                $open[$key]['chosen'] = $toLabel;
            }
        }

        return ['open' => array_values($open), 'applied' => $appliedList];
    }

    /**
     * A choice for each Assigned To cell that names several people ("Sam Rivera, Priya Nair"):
     * the first of them Leantime knows, by email address or full name. A to-do has one person,
     * so the others aren't assigned. The choice shows on "Ready" and under Customize, where the
     * person can change it. A cell naming no one Leantime knows stays a question.
     *
     * @param  string  $entity  Entity key.
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields  Column matches.
     * @param  array<int|string, array<string, mixed>>  $rows  The rows as in the file.
     * @return array<string, array{column: string, from: string, to: string}> Keyed by fixKey().
     */
    public function firstKnownPeople(string $entity, array $fields, array $rows): array
    {
        $column = null;
        foreach ($fields as $match) {
            if ($match['leantimeField'] === 'editorId') {
                $column = (string) $match['sourceField'];
                break;
            }
        }
        if ($column === null || ! in_array($entity, self::FILLABLE_ENTITIES, true)) {
            return [];
        }

        $choices = [];
        $people = null;
        foreach ($rows as $row) {
            $cell = trim((string) ($row[$column] ?? ''));
            $names = preg_split('/\s*[,;\n]\s*/', $cell, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $key = self::fixKey($column, $cell);
            if (count($names) < 2 || isset($choices[$key])) {
                continue;
            }

            // Loaded once, and only for a file that has such a cell: email and full name => username.
            if ($people === null) {
                $people = ['email' => [], 'name' => []];
                foreach ((array) $this->userService->getAll(true) as $user) {
                    $username = (string) ($user['username'] ?? '');
                    if ($username === '') {
                        continue;
                    }
                    $people['email'][mb_strtolower($username)] = $username;
                    $name = Connector::normalisedName(($user['firstname'] ?? '').' '.($user['lastname'] ?? ''));
                    if ($name !== '') {
                        $people['name'][$name][] = $username;
                    }
                }
            }

            foreach ($names as $name) {
                // Two people with the same name can't tell who is meant, like a cell with one name.
                $byName = $people['name'][Connector::normalisedName($name)] ?? [];
                $username = str_contains($name, '@')
                    ? ($people['email'][mb_strtolower($name)] ?? null)
                    : (count($byName) === 1 ? $byName[0] : null);
                if ($username !== null) {
                    $choices[$key] = ['column' => $column, 'from' => $cell, 'to' => $username];
                    break;
                }
            }
        }

        return $choices;
    }

    /**
     * The key of a choice: its column and the value it replaces.
     */
    public static function fixKey(string $column, string $from): string
    {
        return md5($column."\0".trim($from));
    }

    /**
     * One choice to offer.
     *
     * @return array{key: string, column: string, from: string, label: string, fieldName: string, rows: int, milestones: int, kind: string, options: array<string, string>, skip: ?string, optional: bool, chosen: ?string}
     */
    private function choice(string $key, string $column, string $from, string $kind, int $rows, string $fieldName): array
    {
        return [
            'key' => $key,
            'column' => $column,
            'from' => $from,
            'label' => $this->label($from, $fieldName),
            'fieldName' => $fieldName,
            'rows' => $rows,
            // Of those, the rows that become milestones.
            'milestones' => 0,
            'kind' => $kind,
            'options' => $kind === 'date' ? [] : $this->options($kind),
            // What "Skip for now" saves; null when the value can't be skipped (a project).
            'skip' => $from !== '' ? (self::SKIP_VALUES[$kind] ?? null) : null,
            'optional' => false,
            // What was chosen before, when this choice replaces it.
            'chosen' => null,
        ];
    }

    /**
     * The people a person question offers for rows in these projects: those who can be assigned
     * to-dos in every one of them (as the review checks it, Projects::isUserAssignedToProject())
     * first. The others follow as "Name (adds them to the project team)" (Connector::ADD_TO_TEAM)
     * when the person importing may add people to teams; otherwise they're left out. The one
     * the file names comes first among them. A project the import creates (below 0) gets
     * everyone it assigns on its team, so rows only there offer everyone.
     *
     * @param  array<int, int>  $projectIds  The rows' projects (0: none yet).
     * @param  string  $from  The file's value the question is about.
     * @return array{0: array<string, string>, 1: bool} The options, and whether people were left out.
     */
    private function personOptions(array $projectIds, string $from): array
    {
        $everyone = $this->options('person');
        $projectIds = array_values(array_filter(array_unique($projectIds), fn (int $id): bool => $id > 0));
        if ($projectIds === []) {
            return [$everyone, false];
        }

        $team = null;
        foreach ($projectIds as $projectId) {
            $assignable = $this->assignableTo($projectId);
            $team = $team === null ? $assignable : array_intersect_key($team, $assignable);
        }
        $options = array_intersect_key($everyone, $team);
        $others = array_diff_key($everyone, $team);
        if ($others === []) {
            return [$options, false];
        }
        // The same permission as Connector::canAddToTeams() and Projects::addUserToProject().
        if (! $this->canEditProjects()) {
            return [$options, true];
        }

        // The person the file names first: "Zed isn't on the team" is answered by adding Zed.
        $named = array_filter($others, fn ($label, $username): bool => mb_strtolower((string) $username) === mb_strtolower(trim($from))
            || ($from !== '' && Connector::normalisedName((string) $label) === Connector::normalisedName($from)), ARRAY_FILTER_USE_BOTH);
        foreach ($named + $others as $username => $label) {
            $options[Connector::ADD_TO_TEAM.$username] = $this->addToTeamLabel((string) $username, $label);
        }

        return [$options, false];
    }

    /**
     * The email addresses of the people a project's to-dos can be assigned to, as
     * Projects::isUserAssignedToProject() decides it: its team, everyone (or the client's
     * people) when the project is open to them, and the roles that see all projects.
     *
     * @return array<string, true>
     */
    private function assignableTo(int $projectId): array
    {
        if (isset($this->assignable[$projectId])) {
            return $this->assignable[$projectId];
        }

        $usernames = [];
        foreach ($this->projectService->getUsersWithAccessToProject($projectId) as $user) {
            $usernames[(string) ($user['username'] ?? '')] = true;
        }
        $usernames += $this->seeingAllProjects();
        unset($usernames['']);

        return $this->assignable[$projectId] = $usernames;
    }

    /**
     * The email addresses of the people whose role sees all projects, read once per review with
     * the people's list (options('person')): they can be assigned to-dos in every project.
     *
     * @return array<string, true>
     */
    private function seeingAllProjects(): array
    {
        if ($this->seeingAllProjects === null) {
            // Read with the people's list, which loads everyone once.
            $this->options('person');
        }

        return $this->seeingAllProjects ?? [];
    }

    /**
     * The option that assigns someone the import first adds to the project team:
     * "Zed Nobody (adds them to the project team)".
     *
     * @param  string  $username  Their email address.
     * @param  string|null  $name  How they're shown; found by the address when not given.
     */
    private function addToTeamLabel(string $username, ?string $name = null): string
    {
        return sprintf($this->language->__('label.import_person_add_to_team'), $name ?? $this->options('person')[$username] ?? $username);
    }

    /**
     * The option that creates a project Leantime doesn't have: "Create “Website v2”".
     */
    private function createLabel(string $name): string
    {
        return sprintf($this->language->__('label.import_project_create'), $name);
    }

    /**
     * The options that add a file's status to the project, one per kind it can count as:
     * "New status “Waiting on council” (in progress)".
     *
     * @return array<string, string>
     */
    private function newStatusOptions(string $name): array
    {
        $options = [];
        foreach (Connector::NEW_STATUS_KINDS as $kind) {
            $options[Connector::NEW_STATUS.$kind.':'.$name] = sprintf($this->language->__('label.import_status_add_'.$kind), $name);
        }

        return $options;
    }

    /**
     * Whether the person importing may edit projects: only they are offered new statuses, as
     * Tickets::addStatusLabel() requires.
     */
    private function canEditProjects(): bool
    {
        $this->permissions ??= app()->make(PermissionService::class);

        return $this->permissions->currentUserCan(ProjectsPermissions::EDIT, null, true);
    }

    /**
     * Whether the person importing may create projects: only they are offered "Create".
     */
    private function canCreateProjects(): bool
    {
        $this->permissions ??= app()->make(PermissionService::class);

        return $this->permissions->currentUserCan(ProjectsPermissions::CREATE, null, true);
    }

    /**
     * What a choice is about: "“Zed Nobody” in Assigned To", or "Empty Due Date".
     */
    private function label(string $from, string $fieldName): string
    {
        return $from === ''
            ? sprintf($this->language->__('label.import_fix_empty'), $fieldName)
            : sprintf($this->language->__('label.import_fix_value'), $from, $fieldName);
    }

    /**
     * The values a kind of choice offers (person, project, priority, effort, type, status), as
     * saved in the cell => as shown: for changing a choice already made.
     *
     * @return array<string, string>
     */
    public function optionsFor(string $kind): array
    {
        return $this->options($kind);
    }

    /**
     * The values a kind of choice offers, as saved in the cell => as shown.
     *
     * @return array<string, string>
     */
    private function options(string $kind): array
    {
        if (isset($this->options[$kind])) {
            return $this->options[$kind];
        }

        $options = [];
        switch ($kind) {
            case 'person':
                // The email address finds the person again when the rows are reviewed. The same
                // list says whose role sees all projects (see seeingAllProjects()).
                $this->seeingAllProjects = [];
                foreach ((array) $this->userService->getAll(true) as $user) {
                    if (! empty($user['username']) && Roles::seesAllProjects($user['role'] ?? null)) {
                        $this->seeingAllProjects[(string) $user['username']] = true;
                    }
                    if (! empty($user['username'])) {
                        $name = trim(($user['firstname'] ?? '').' '.($user['lastname'] ?? ''));
                        // Without a name, the email address, so no option is blank.
                        $options[(string) $user['username']] = $name !== '' ? $name : (string) $user['username'];
                    }
                }
                asort($options, SORT_NATURAL | SORT_FLAG_CASE);
                break;
            case 'project':
                // Strategies and programs don't hold to-dos or milestones (#4015).
                foreach ($this->projectService->todoProjects($this->projectService->getAllProjects()) as $project) {
                    $options[(string) $project['name']] = (string) $project['name'];
                }
                uksort($options, strnatcasecmp(...));
                break;
            case 'priority':
                foreach ($this->ticketService->getPriorityLabels() as $number => $label) {
                    $options[(string) $number] = (string) $label;
                }
                break;
            case 'effort':
                foreach ($this->ticketService->getEffortLabels() as $points => $label) {
                    $options[(string) $points] = (string) $label;
                }
                break;
            case 'type':
                foreach (array_diff($this->ticketService->getTicketTypes(), ['subtask']) as $type) {
                    $options[(string) $type] = ucfirst((string) $type);
                }
                break;
            case 'status':
                // A kind of status: each row gets its own project's usual status of that kind (see
                // Connector::statusIdFor()), named as Leantime names those statuses.
                foreach (self::STATUS_KIND_NAMES as $kind => $name) {
                    $options['kind:'.$kind] = $this->language->__($name);
                }
                break;
        }

        return $this->options[$kind] = $options;
    }
}

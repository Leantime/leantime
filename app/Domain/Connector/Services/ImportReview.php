<?php

namespace Leantime\Domain\Connector\Services;

use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Domains\BaseService;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Core\Language;
use Leantime\Domain\Connector\Models\ImportResult;
use Leantime\Domain\Connector\Permissions\ConnectorPermissions;
use Leantime\Domain\CsvImport\Services\Presets;

/**
 * The check step of an import, for the import pages and for the MCP import tools alike: reads
 * the rows with the person's matching and choices, says what needs a fix, and imports the rows
 * once nothing does.
 *
 * What it adds to Connector::parseValues():
 * - the person's choices ("Change several rows at once") applied to the rows;
 * - a recognised tool's time columns read as hours (Jira's estimates are in seconds);
 * - rows a former import of the same tool's file made to-dos from: they update those to-dos or
 *   come in as new ones, as the person chooses; until they choose, nothing can be imported;
 * - the tool's key column (Jira's Issue key) passed along, so the import remembers it;
 * - the tool's structure (see structure()): Jira's epics as milestones, as the person chooses,
 *   with the work that belongs to them inside; a Trello board's lists as statuses or as
 *   milestones, as the person chooses; sub-tasks as subtasks of their to-do; and sprints by name,
 *   new ones created as the person chooses.
 */
class ImportReview extends BaseService
{
    /** Most rows one review may take. */
    public const MAX_ROWS = 5000;

    public function __construct(
        private readonly Connector $connector,
        private readonly Presets $presets,
        private readonly ReviewFixes $reviewFixes,
        private readonly ReviewTable $reviewTable,
        private readonly Integrations $integrations,
        private Language $language,
    ) {}

    /**
     * The choices the check step starts with, each one the person can change or undo: the value
     * translations of the tool a file comes from (Jira's "To Do" becomes a new status, "Highest"
     * Critical), and for a cell that names several people, the first one Leantime knows.
     *
     * @param  array<string, mixed>|null  $preset  The recognised preset, when the person matched with it.
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields  Column matches.
     * @param  array<int|string, array<string, mixed>>  $values  The rows as in the file.
     * @param  string  $entity  What the rows are (tickets, milestones, …).
     * @return array<string, array{column: string, from: string, to: string}> Keyed by ReviewFixes::fixKey().
     */
    public function startingChoices(?array $preset, array $fields, array $values, string $entity): array
    {
        // Keyed by the values the review reads, so cleaned the same way (ClickUp's "[Ada Park]").
        $values = $this->presets->cleaned($preset, $values, $fields);
        $choices = $this->reviewFixes->firstKnownPeople($entity, $fields, $values);
        foreach ($preset !== null ? $this->presets->valueChoices($preset, $fields, $values) : [] as $choice) {
            $choices[ReviewFixes::fixKey($choice['column'], $choice['from'])] = $choice;
        }

        return $choices;
    }

    /**
     * The tool a file comes from, recognised by its headings, or null.
     *
     * @param  array<int|string, array<string, mixed>>  $values  The rows as in the file.
     * @return array<string, mixed>|null
     */
    public function recognise(array $values, string $entity): ?array
    {
        return $this->presets->recognise($this->headings($values), $entity);
    }

    /**
     * Reviews the rows.
     *
     * @param  array<int|string, array<string, mixed>>  $values  The rows as in the file.
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields  Column matches.
     * @param  string  $entity  What the rows are (tickets, milestones, …).
     * @param  int|null  $projectId  The project for rows that name none.
     * @param  array<string, array{column: string, from: string, to: string}>  $fixes  The person's choices.
     * @param  string  $beforeChoice  For rows imported before: "update", "new", or "" (not chosen yet).
     * @param  array<string, string>  $choices  The file's structure: "epics" => "milestones" or "todos", "lists" => "statuses" or "milestones", "newSprints" => "create" or "leave" ("" or missing: not chosen yet), "completed" => "done" (the default) or "keep".
     * @param  bool  $keepForImport  Store rows that pass for the import page's import step. An assistant's tool imports from "reviewedValues" in the same request instead, so it keeps nothing.
     * @return array{
     *     entity: string,
     *     values: array<int|string, array<string, mixed>>,
     *     fields: array<int, array{sourceField: string, leantimeField: string}>,
     *     parseFields: array<int, array{sourceField: string, leantimeField: string}>,
     *     flags: array<int, string>,
     *     problems: array{cells: array<int, array<string, array<int, string>>>, general: array<int, string>, fixable: array<string, mixed>},
     *     projectMissing: bool,
     *     fixes: array<string, array{column: string, from: string, to: string}>,
     *     fixChoices: array{open: array<int, array<string, mixed>>, applied: array<int, array<string, mixed>>},
     *     table: array<string, mixed>,
     *     preset: array<string, mixed>|null,
     *     importedBefore: array<string, int>,
     *     importedBeforeMilestones: int,
     *     beforeChoice: string,
     *     undecided: bool,
     *     listsAsk: string|null,
     *     reviewedValues: array<int|string, array<string, mixed>>,
     *     structure: array{epics: int, epicChoice: string, inMilestones: int, subtasks: int, withoutParent: int, epicTypes: array<int, string>, subtaskTypes: array<int, string>, lists: array<int, string>, listsKnown: bool, listChoice: string, inLists: int, leavingLists: int, newSprints: array<int, array<string, mixed>>, newProjects: array<int, array{name: string, rows: int}>, unlinkedMilestones: array<int, array{name: string, project: string, rows: int}>, sprintChoice: string, completed: int, completedChoice: string, archived: int, unusedStatuses: array<int, string>, clearsParents: bool}
     * }
     */
    public function review(array $values, array $fields, string $entity, ?int $projectId, array $fixes, string $beforeChoice, array $choices = [], bool $keepForImport = false): array
    {
        $epicChoice = in_array($choices['epics'] ?? '', ['milestones', 'todos'], true) ? (string) $choices['epics'] : '';
        $listChoice = in_array($choices['lists'] ?? '', ['statuses', 'milestones'], true) ? (string) $choices['lists'] : '';
        $sprintChoice = in_array($choices['newSprints'] ?? '', ['create', 'leave'], true) ? (string) $choices['newSprints'] : '';
        // Rows completed in the tool (Asana's Completed At) are done unless the person keeps their status.
        $completedChoice = ($choices['completed'] ?? '') === 'keep' ? 'keep' : 'done';
        $headings = $this->headings($values);
        $recognised = $this->presets->recognise($headings, $entity);
        $beforeChoice = in_array($beforeChoice, ['update', 'new'], true) ? $beforeChoice : '';

        // Only the step below says which to-do a row updates: a column of that name from a file
        // or from rows an assistant passed is dropped.
        foreach ($values as &$row) {
            foreach (Connector::REVIEW_KEYS as $reviewKey) {
                unset($row[$reviewKey]);
            }
        }
        unset($row);
        // A tool's way of writing nothing, lists and times (ClickUp's "null", "[Ada Park]" and
        // dates in milliseconds) read as plain values, before anything looks at the rows.
        $values = $this->presets->cleaned($recognised, $values, $fields);
        // Only a choice on this step adds someone to a project team: a cell that already holds the
        // marker (once or more, also inside ClickUp's brackets, which the cleaning above removed)
        // reads as the person it names, who is then checked like anyone else.
        foreach ($values as &$row) {
            foreach ($row as $column => $cell) {
                if (is_string($cell)) {
                    $row[$column] = $this->withoutTeamMarker($cell);
                }
            }
        }
        unset($row);

        // Rows a former import of this tool's file made to-dos from. Not when the file's own Id
        // column is matched: that already says which to-dos to update.
        $keyColumn = $entity === 'tickets' ? $this->presets->keyColumn($recognised, $headings) : null;
        $refColumn = $keyColumn !== null ? $this->presets->refColumn($recognised, $headings) : null;
        $idMatched = in_array('id', array_column($fields, 'leantimeField'), true);
        // Epics, sub-tasks and what they belong to (the person chooses what epics become). First:
        // an epic updates the milestone an earlier import made of it, not a to-do.
        $structure = $this->structure($recognised, $fields, $values, $keyColumn, $refColumn, $entity, $epicChoice, $listChoice);
        // Cards in a list that became a milestone: their status (done, or new for new to-dos), set on the rows
        // that are imported only, so the check table still shows the list each card is in.
        $listStatuses = $structure['listStatuses'];
        unset($structure['listStatuses']);
        $importedBefore = [];
        $milestoneKeys = [];
        if ($keyColumn !== null && ! $idMatched) {
            $refsByKey = [];
            foreach ($values as $row) {
                $key = trim((string) ($row[$keyColumn] ?? ''));
                $refsByKey[$key] = $refColumn !== null ? trim((string) ($row[$refColumn] ?? '')) : null;
                if (($row[Connector::ROW_KIND] ?? '') === 'milestone') {
                    $milestoneKeys[] = $key;
                }
            }
            $importedBefore = $this->connector->importedBefore(Presets::source($recognised), $refsByKey, $milestoneKeys);
        }
        if ($importedBefore !== [] && $beforeChoice === 'update') {
            foreach ($values as &$row) {
                $id = $importedBefore[trim((string) ($row[$keyColumn] ?? ''))] ?? null;
                if ($id !== null) {
                    $row[Connector::IMPORTED_ID] = (string) $id;
                }
            }
            unset($row);
            // First, where the check table shows a file's own Id column: "Updates #2146".
            array_unshift($fields, ['sourceField' => Connector::IMPORTED_ID, 'leantimeField' => 'id']);
        }
        // Only an update can leave a list milestone (and only while it's still in it, see
        // Connector::LEFT_MILESTONE): a new row is counted for nothing.
        $idColumns = array_column(array_filter($fields, fn (array $match): bool => $match['leantimeField'] === 'id'), 'sourceField');
        $structure['leavingLists'] = count(array_filter($values, fn (array $row): bool => isset($row[Connector::LEFT_MILESTONE])
            && array_filter($idColumns, fn (string $column): bool => trim((string) ($row[$column] ?? '')) !== '') !== []));
        $this->connector->withChoices(['newSprints' => $sprintChoice]);

        // The key goes along as a field of its own, so the import remembers it with each to-do and
        // links epics and sub-tasks by it. Also when the file's own Id column is matched: that
        // says which to-do a row updates, the key still says which epic or parent it belongs to.
        $parseFields = $fields;
        $idColumns = array_column(array_filter($fields, fn (array $match): bool => $match['leantimeField'] === 'id'), 'sourceField');
        if ($keyColumn !== null && ! in_array($keyColumn, $idColumns, true)) {
            $parseFields[] = ['sourceField' => $keyColumn, 'leantimeField' => Connector::SOURCE_KEY.':'.Presets::source($recognised)];
            if ($refColumn !== null) {
                $parseFields[] = ['sourceField' => $refColumn, 'leantimeField' => Connector::SOURCE_REF.':'.Presets::source($recognised)];
            }
        }

        // Time columns of a known export (Jira's estimates, in seconds) matched to an hours field
        // are read as hours, and Trello's label colours are left out of the tags. The check table
        // still shows the file's value under each one.
        $inHours = $this->presets->withoutLabelColours($recognised, $this->presets->inHours($recognised, $this->reviewFixes->apply($values, $fixes, $fields), $fields), $fields);
        foreach ($listStatuses as $index => [$column, $status]) {
            // Only a new to-do starts as new: an update without a status keeps the one set in Leantime.
            $isUpdate = array_filter($idColumns, fn (string $idColumn): bool => trim((string) ($inHours[$index][$idColumn] ?? '')) !== '') !== [];
            $inHours[$index][$column] = $isUpdate && $status === 'kind:new' ? '' : $status;
            // The card's status comes from the card now: a "Skip for now" on its list's name
            // (given while the lists were statuses) no longer applies.
            $skipped = array_values(array_diff(Connector::skippedColumns($inHours[$index]), [$column]));
            unset($inHours[$index][Connector::SKIPPED_FROM][$column]);
            if ($skipped === []) {
                unset($inHours[$index][Connector::SKIPPED], $inHours[$index][Connector::SKIPPED_FROM]);
            } else {
                $inHours[$index][Connector::SKIPPED] = implode(Connector::SKIPPED_SEPARATOR, $skipped);
            }
        }
        $completed = $this->completedRows($recognised, $fields, $values, $inHours, $completedChoice === 'done');
        // After the completed rows: an archived row is archived, also when it was completed.
        $archivedRows = $this->archivedRows($recognised, $fields, $values, $inHours);
        $flags = $this->connector->parseValues($parseFields, $inHours, $entity, $projectId, $keepForImport);
        $flags = is_array($flags) ? $flags : [];
        $problems = $this->connector->reviewProblems($flags);

        $undecided = $importedBefore !== [] && $beforeChoice === '';
        if ($undecided) {
            $ask = sprintf($this->language->__(count($importedBefore) === 1 ? 'text.import_before_choose_one' : 'text.import_before_choose'), count($importedBefore));
            $flags[] = $ask;
            $problems['general'][] = $ask;
        }
        if ($structure['epics'] > 0 && $epicChoice === '') {
            $undecided = true;
            $ask = sprintf($this->language->__($structure['epics'] === 1 ? 'text.import_epics_choose_one' : 'text.import_epics_choose'), $structure['epics']);
            $flags[] = $ask;
            $problems['general'][] = $ask;
        }
        $listsAsk = null;
        if ($structure['lists'] !== [] && $structure['listChoice'] === '') {
            $undecided = true;
            $listsAsk = $this->language->__('text.import_lists_choose');
            $flags[] = $listsAsk;
            $problems['general'][] = $listsAsk;
        }
        $structure['newSprints'] = $this->connector->newSprints();
        $structure['newProjects'] = $this->connector->newProjects();
        $structure['unlinkedMilestones'] = $this->connector->unlinkedMilestones();
        $structure['sprintChoice'] = $sprintChoice;
        $structure['completed'] = $completed;
        $structure['completedChoice'] = $completedChoice;
        $structure['archived'] = count($archivedRows);
        // A card in a list that became a milestone and an archived card get their status set
        // above: a choice for a status only they have changes nothing.
        $structure['unusedStatuses'] = $this->unusedStatuses($fields, $values, $listStatuses + array_flip($archivedRows));
        $structure['clearsParents'] = $this->clearsParents($fields, $values);

        $leantimeFields = $this->integrations->getEntityFields($entity);
        $reviewedValues = $this->connector->reviewedValues();

        return [
            'entity' => $entity,
            'values' => $values,
            'fields' => $fields,
            'parseFields' => $parseFields,
            'flags' => $flags,
            'problems' => $problems,
            // No project chosen and no column for it: people and statuses can't be checked yet.
            'projectMissing' => in_array($this->language->__('notification.import_choose_project'), $problems['general'], true),
            'fixes' => $fixes,
            'fixChoices' => $this->reviewFixes->choices($entity, $fields, $values, $problems['fixable'], $fixes, $leantimeFields, $reviewedValues),
            'table' => $this->reviewTable->build($entity, $fields, $values, $reviewedValues, $problems, $leantimeFields),
            'preset' => $recognised,
            'importedBefore' => $importedBefore,
            // Of those, the epics that update a milestone (the others update to-dos).
            'importedBeforeMilestones' => count(array_intersect_key($importedBefore, array_flip($milestoneKeys))),
            'beforeChoice' => $beforeChoice,
            'undecided' => $undecided,
            // The lists question while it's open (also among the flags), so the check step can
            // ask it on a screen of its own.
            'listsAsk' => $listsAsk,
            'reviewedValues' => $reviewedValues,
            'structure' => $structure,
        ];
    }

    /**
     * Whether a row updates a to-do and gives it no parent: the import then clears the one it has
     * in Leantime (see Connector::importValues()), which Ready says beforehand.
     *
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields  Column matches, with the to-do a row updates as id.
     * @param  array<int|string, array<string, mixed>>  $values  The rows with their kind.
     */
    private function clearsParents(array $fields, array $values): bool
    {
        $idColumns = array_column(array_filter($fields, fn (array $match): bool => $match['leantimeField'] === 'id'), 'sourceField');
        foreach ($values as $row) {
            if (($row[Connector::ROW_KIND] ?? '') !== 'todo') {
                continue;
            }
            foreach ($idColumns as $idColumn) {
                if (trim((string) ($row[$idColumn] ?? '')) !== '') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The rows the tool archived (Trello's "Archived" is Yes or true): marked Connector::ARCHIVED,
     * so they get Leantime's Archived status whatever their list (a status cell can't ask for
     * it), and a "Skip for now" on that list dropped for them. Whether an archived to-do counts
     * as done is the project's own setting for that status. Only with a column matched to
     * Status: without one, the rows' status isn't imported.
     *
     * @param  array<string, mixed>|null  $preset  The recognised preset, if any.
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields  Column matches.
     * @param  array<int|string, array<string, mixed>>  $file  The rows as in the file.
     * @param  array<int|string, array<string, mixed>>  $values  The rows with the choices applied; the archived ones are marked.
     * @return array<int, int|string> The archived rows' indexes.
     */
    private function archivedRows(?array $preset, array $fields, array $file, array &$values): array
    {
        $archivedColumn = $this->presets->archivedColumn($preset, $this->headings($values));
        $statusColumn = null;
        foreach ($fields as $match) {
            if ($match['leantimeField'] === 'status') {
                $statusColumn = $match['sourceField'];
                break;
            }
        }
        if ($archivedColumn === null || $statusColumn === null) {
            return [];
        }

        $archived = [];
        foreach ($values as $index => &$row) {
            if (! in_array(mb_strtolower(trim((string) ($file[$index][$archivedColumn] ?? ''))), ['yes', 'true', '1'], true)) {
                continue;
            }
            $archived[] = $index;
            $row[Connector::ARCHIVED] = '1';
            $row[$statusColumn] = '';
            // "Skip for now" on its list no longer applies: the status is set, also on an update.
            $skipped = array_values(array_diff(Connector::skippedColumns($row), [$statusColumn]));
            unset($row[Connector::SKIPPED], $row[Connector::SKIPPED_FROM][$statusColumn]);
            if ($skipped !== []) {
                $row[Connector::SKIPPED] = implode(Connector::SKIPPED_SEPARATOR, $skipped);
            }
            if (($row[Connector::SKIPPED_FROM] ?? null) === []) {
                unset($row[Connector::SKIPPED_FROM]);
            }
        }
        unset($row);

        return $archived;
    }

    /**
     * The file's statuses (trimmed, as written: a choice is made for that exact value) that only
     * rows whose status the review sets have, so no row gets its status from them.
     *
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields  Column matches.
     * @param  array<int|string, array<string, mixed>>  $file  The rows as in the file.
     * @param  array<int|string, mixed>  $setRows  The rows whose status is set, by index.
     * @return array<int, string>
     */
    private function unusedStatuses(array $fields, array $file, array $setRows): array
    {
        $statusColumn = null;
        foreach ($fields as $match) {
            if ($match['leantimeField'] === 'status') {
                $statusColumn = $match['sourceField'];
                break;
            }
        }
        if ($statusColumn === null || $setRows === []) {
            return [];
        }

        $set = [];
        $used = [];
        foreach ($file as $index => $row) {
            $status = trim((string) ($row[$statusColumn] ?? ''));
            if ($status === '') {
                continue;
            }
            if (isset($setRows[$index])) {
                $set[$status] = true;
            } else {
                $used[$status] = true;
            }
        }

        // Keys like "2024" turn into ints in an array: back to the file's text.
        return array_map(strval(...), array_keys(array_diff_key($set, $used)));
    }

    /**
     * The rows the tool marks as completed (Asana's "Completed At" has a date), and when they
     * come in as done, their status set to the project's done status, whatever their section,
     * and a "Skip for now" on that section dropped for them.
     * Only with a column matched to Status: without one, the rows' status isn't imported.
     *
     * @param  array<string, mixed>|null  $preset  The recognised preset, if any.
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields  Column matches.
     * @param  array<int|string, array<string, mixed>>  $file  The rows as in the file: whether a row is
     *                                                         completed, not a date filled in on the check step.
     * @param  array<int|string, array<string, mixed>>  $values  The rows with the choices applied; their status is set when $asDone.
     * @param  bool  $asDone  Whether completed rows come in as done.
     * @return int How many rows are completed.
     */
    private function completedRows(?array $preset, array $fields, array $file, array &$values, bool $asDone): int
    {
        $doneColumn = $this->presets->doneColumn($preset, $this->headings($values));
        $statusColumn = null;
        foreach ($fields as $match) {
            if ($match['leantimeField'] === 'status') {
                $statusColumn = $match['sourceField'];
                break;
            }
        }
        if ($doneColumn === null || $statusColumn === null) {
            return 0;
        }

        $completed = 0;
        foreach ($values as $index => &$row) {
            if (trim((string) ($file[$index][$doneColumn] ?? '')) === '') {
                continue;
            }
            $completed++;
            if ($asDone) {
                $row[$statusColumn] = 'kind:done';
                // "Skip for now" on its section no longer applies: the status is set, also on an update.
                $skipped = array_values(array_diff(Connector::skippedColumns($row), [$statusColumn]));
                unset($row[Connector::SKIPPED], $row[Connector::SKIPPED_FROM][$statusColumn]);
                if ($skipped !== []) {
                    $row[Connector::SKIPPED] = implode(Connector::SKIPPED_SEPARATOR, $skipped);
                }
                if (($row[Connector::SKIPPED_FROM] ?? null) === []) {
                    unset($row[Connector::SKIPPED_FROM]);
                }
            }
        }
        unset($row);

        return $completed;
    }

    /**
     * How a recognised tool's rows hang together (the preset's "structure"), marked on the rows
     * for the import (see Connector's ROW_KIND and the keys after it):
     * - epics (by the Type column) become milestones when the person chose so; the rows whose
     *   parent is an epic go into its milestone;
     * - sub-tasks whose parent is a to-do become its subtasks; a sub-task without one comes in
     *   as a to-do;
     * - a parent that isn't in the file counts when an earlier import of the tool made it;
     * - lists (a Trello board's, by the Type column) are what the person chose: statuses (the
     *   list rows aren't imported; each card's status is its list, and it leaves a milestone an
     *   earlier import made of its list, see Connector::LEFT_MILESTONE), or milestones with their
     *   cards inside, each card done when the preset's "done" column says so; otherwise a new
     *   to-do is new and an existing one keeps its status (see review()).
     *   Lists are statuses without asking when the preset's status values know every name.
     *
     * Besides the counts, it returns: lists (the list names), listsKnown (the preset knows every
     * name), listChoice (the choice, "statuses" when none is made and the names are known),
     * leavingLists (set by review(): updates that leave a milestone an earlier import made of
     * their list, while they're still in it) and listStatuses (row index => [status column, kind]
     * of the cards in a list milestone; review() takes it out).
     *
     * @param  array<string, mixed>|null  $preset  The recognised preset.
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields  Column matches.
     * @param  array<int|string, array<string, mixed>>  $values  Rows; epics and sub-tasks get their kind and links.
     * @param  string  $listChoice  What lists become: "statuses", "milestones" or "" (not chosen yet).
     * @return array{epics: int, epicChoice: string, inMilestones: int, subtasks: int, withoutParent: int, epicTypes: array<int, string>, subtaskTypes: array<int, string>, lists: array<int, string>, listsKnown: bool, listChoice: string, inLists: int, leavingLists: int, listStatuses: array<int|string, array{0: string, 1: string}>}
     */
    private function structure(?array $preset, array $fields, array &$values, ?string $keyColumn, ?string $refColumn, string $entity, string $epicChoice, string $listChoice = ''): array
    {
        $info = ['epics' => 0, 'epicChoice' => $epicChoice, 'inMilestones' => 0, 'subtasks' => 0, 'withoutParent' => 0, 'epicTypes' => [], 'subtaskTypes' => [], 'lists' => [], 'listsKnown' => false, 'listChoice' => '', 'inLists' => 0, 'leavingLists' => 0, 'listStatuses' => []];
        $config = (array) ($preset['structure'] ?? []);
        $typeColumn = null;
        $columnOf = [];
        foreach ($fields as $item) {
            if ($item['leantimeField'] === 'type') {
                $typeColumn = $item['sourceField'];
            }
            $columnOf[$item['leantimeField']] ??= $item['sourceField'];
        }
        $titleColumn = $columnOf['headline'] ?? null;
        // Asana has no type: any task whose parent is found is a subtask.
        $subtaskWhenParent = ! empty($config['subtaskWhenParent']);
        // Without types, a file needn't name its rows (monday.com's Item ID is optional): a row
        // without a key is linked by its sheet row within this import (Connector::ROW_LINK), never
        // remembered. Only when every row has a sheet row of its own (rows an assistant passes
        // may not).
        $sheetRows = array_map(fn (array $row): string => (string) ($row[Connector::ROW_KEY] ?? ''), $values);
        $rowLinks = $subtaskWhenParent && ! in_array('', $sheetRows, true) && count(array_unique($sheetRows)) === count($sheetRows);
        if ($entity !== 'tickets' || $config === [] || ($keyColumn === null && ! $rowLinks) || ($typeColumn === null && ! $subtaskWhenParent)) {
            // Without the structure, a board's lists are no rows of their own: they'd come in as to-dos.
            $this->withoutListRows($preset, $values);

            return $info;
        }
        $keyOf = function (array $row) use ($keyColumn, $rowLinks): string {
            $key = $keyColumn !== null ? trim((string) ($row[$keyColumn] ?? '')) : '';

            return $key === '' && $rowLinks ? Connector::ROW_LINK.$row[Connector::ROW_KEY] : $key;
        };
        // monday.com's subitems sit right below their item, whose name may be on other items too:
        // the parent is the nearest row above with that name.
        $parentAbove = ! empty($config['parentAbove']);

        $headings = $this->headings($values);
        $find = function (array $names) use ($headings): ?string {
            foreach ($names as $name) {
                foreach ($headings as $heading) {
                    if (mb_strtolower(Presets::baseHeading($heading)) === mb_strtolower((string) $name)) {
                        return $heading;
                    }
                }
            }

            return null;
        };
        $parentColumn = $find((array) ($config['parent'] ?? []));
        $parentIdColumn = $find((array) ($config['parentId'] ?? []));
        // Asana's Parent task holds the parent's name: found by the title of a row in the file.
        $parentNameColumn = $titleColumn !== null ? $find((array) ($config['parentName'] ?? [])) : null;
        $lower = fn (array $list): array => array_map(fn ($value): string => mb_strtolower(trim((string) $value)), $list);
        $epicTypes = $lower((array) ($config['epics'] ?? []));
        $subtaskTypes = $lower((array) ($config['subtasks'] ?? []));
        // The types the structure handles, so the check step doesn't also list them as type translations.
        $info['epicTypes'] = $epicTypes;
        $info['subtaskTypes'] = $subtaskTypes;
        $typeOf = fn (array $row): string => $typeColumn !== null ? mb_strtolower(trim((string) ($row[$typeColumn] ?? ''))) : '';

        // A board's lists, and what they become. They're found by the board's own Type column,
        // whichever column the person matched to Type.
        $listKeys = [];
        foreach ($values as $row) {
            if ($this->isListRow($preset, $row)) {
                $listKeys[trim((string) ($row[$keyColumn] ?? ''))] = true;
                $info['lists'][] = trim((string) ($row[$columnOf['headline'] ?? $keyColumn] ?? ''));
            }
        }
        $knownStatuses = $lower(array_keys((array) ($preset['values']['status'] ?? [])));
        $info['listsKnown'] = $info['lists'] !== [] && array_diff($lower($info['lists']), $knownStatuses) === [];
        $info['listChoice'] = $listChoice === '' && $info['listsKnown'] ? 'statuses' : $listChoice;
        $listsAsMilestones = $info['listChoice'] === 'milestones';
        $doneColumn = $find((array) ($config['done'] ?? []));
        $statusColumn = $columnOf['status'] ?? null;
        $notImported = [];
        // Lists an earlier import of the board made milestones: as statuses now, their cards leave them.
        $listMilestones = [];
        if (! $listsAsMilestones && $listKeys !== []) {
            foreach ($this->connector->importedParents((string) $preset['id'], array_keys($listKeys)) as $key => $item) {
                if ($item['milestone']) {
                    $listMilestones[$key] = $item['id'];
                }
            }
        }

        $inFile = [];
        $keyOfRef = [];
        $keysOfTitle = [];
        // Each key's place in the file, for the nearest parent above.
        $placeOf = [];
        foreach ($values as $row) {
            $key = $keyOf($row);
            $placeOf[$key] ??= count($placeOf);
            if ($key === '') {
                continue;
            }
            $inFile[$key] = in_array($typeOf($row), $epicTypes, true);
            if ($refColumn !== null && trim((string) ($row[$refColumn] ?? '')) !== '') {
                $keyOfRef[trim((string) $row[$refColumn])] = $key;
            }
            $title = mb_strtolower(trim((string) ($row[$titleColumn] ?? '')));
            if ($parentNameColumn !== null && $title !== '') {
                $keysOfTitle[$title][] = $key;
            }
        }
        // The parent's key; or (Jira Cloud's Parent column holds its Issue id) the key of that id;
        // or (Asana's holds its name) the key of the one row with that title. Two rows with the
        // same title can't tell which is meant, so neither is; with parentAbove, the nearest one above.
        $parentOf = function (array $row) use ($parentColumn, $parentIdColumn, $keyOfRef, $parentNameColumn, $keysOfTitle, $parentAbove, $placeOf, $keyOf): string {
            $key = $parentColumn !== null ? trim((string) ($row[$parentColumn] ?? '')) : '';
            if ($key === '' && $parentIdColumn !== null) {
                $key = $keyOfRef[trim((string) ($row[$parentIdColumn] ?? ''))] ?? '';
            }
            $parentName = $parentNameColumn !== null ? mb_strtolower(trim((string) ($row[$parentNameColumn] ?? ''))) : '';
            if ($key === '' && $parentName !== '') {
                $keys = $keysOfTitle[$parentName] ?? [];
                if ($parentAbove) {
                    $own = $placeOf[$keyOf($row)] ?? PHP_INT_MAX;
                    $above = array_filter($keys, fn (string $candidate): bool => ($placeOf[$candidate] ?? PHP_INT_MAX) < $own);
                    $key = $above !== [] ? (string) end($above) : '';
                } else {
                    $key = count($keys) === 1 ? $keys[0] : '';
                }
            }

            return $key;
        };

        $outside = [];
        // Without types, a task whose parent has a parent too would be a subtask's subtask. It goes
        // under the top task instead, so it doesn't depend on the parent being saved first.
        $parentInFile = [];
        // And a task whose parent isn't in the file: an earlier import may have made it.
        $parentOutside = [];
        foreach ($values as $row) {
            $parentKey = $parentOf($row);
            if ($parentKey !== '' && ! isset($inFile[$parentKey])) {
                $outside[] = $parentKey;
            }
            $key = $keyOf($row);
            if ($subtaskWhenParent && $key !== '' && $parentKey !== '' && $parentKey !== $key) {
                if (isset($inFile[$parentKey])) {
                    $parentInFile[$key] = $parentKey;
                } else {
                    $parentOutside[$key] = $parentKey;
                }
            }
        }
        // The top task above a parent; '' when the parents go round in a circle.
        $topOf = function (string $parentKey) use ($parentInFile): string {
            $seen = [];
            while (isset($parentInFile[$parentKey])) {
                if (isset($seen[$parentKey])) {
                    return '';
                }
                $seen[$parentKey] = true;
                $parentKey = $parentInFile[$parentKey];
            }

            return $parentKey;
        };
        $imported = $outside !== [] ? $this->connector->importedParents(Presets::source($preset), $outside) : [];

        $asMilestones = $epicChoice === 'milestones';
        foreach ($values as $index => &$row) {
            $type = $typeOf($row);
            // A list: a milestone, or (as statuses, and until the person chooses) not imported.
            if ($this->isListRow($preset, $row)) {
                if ($listsAsMilestones) {
                    $row[Connector::ROW_KIND] = 'milestone';
                    $row[$typeColumn] = 'milestone';
                } else {
                    $notImported[] = $index;
                }

                continue;
            }
            // A card in a list that becomes a milestone goes into it, done when its due date is
            // marked complete.
            $listKey = $parentOf($row);
            if (isset($listMilestones[$listKey])) {
                $row[Connector::LEFT_MILESTONE] = (string) $listMilestones[$listKey];
            }
            if ($listsAsMilestones && isset($listKeys[$listKey])) {
                $row[Connector::MILESTONE_KEY] = $listKey;
                $info['inLists']++;
                if ($statusColumn !== null) {
                    // Yes as the board reader writes it; true, 1 or complete from rows an assistant passes.
                    $done = $doneColumn !== null && in_array(mb_strtolower(trim((string) ($row[$doneColumn] ?? ''))), ['yes', 'true', '1', 'complete'], true);
                    $info['listStatuses'][$index] = [$statusColumn, $done ? 'kind:done' : 'kind:new'];
                }

                continue;
            }

            if (in_array($type, $epicTypes, true)) {
                $info['epics']++;
                if ($asMilestones) {
                    $row[Connector::ROW_KIND] = 'milestone';
                    $row[$typeColumn] = 'milestone';
                }

                continue;
            }

            $parentKey = $parentOf($row);
            // Whether the file gives it a parent, found or not: one that isn't found is said on Ready.
            $hadParent = $parentKey !== '';
            // A task named after its own parent isn't its own subtask.
            if ($parentKey !== '' && $parentKey === $keyOf($row)) {
                $parentKey = '';
            }
            if ($subtaskWhenParent && isset($inFile[$parentKey])) {
                $parentKey = $topOf($parentKey);
                // The top task in the file is itself under a to-do an earlier import made: that is the top.
                if ($parentKey !== '' && isset($parentOutside[$parentKey], $imported[$parentOutside[$parentKey]])) {
                    $parentKey = $parentOutside[$parentKey];
                }
            }
            $isSubtask = in_array($type, $subtaskTypes, true)
                || ($subtaskWhenParent && ($hadParent || ($parentNameColumn !== null && trim((string) ($row[$parentNameColumn] ?? '')) !== '')));
            $parentIsEpic = $parentKey !== '' && (isset($inFile[$parentKey]) ? $inFile[$parentKey] : ($imported[$parentKey]['milestone'] ?? false));
            if ($parentIsEpic && $asMilestones && isset($inFile[$parentKey])) {
                $row[Connector::MILESTONE_KEY] = $parentKey;
                $info['inMilestones']++;
            } elseif ($parentIsEpic && ! isset($inFile[$parentKey])) {
                // A milestone an earlier import made from the epic.
                $row[Connector::MILESTONE_ID] = (string) $imported[$parentKey]['id'];
                $info['inMilestones']++;
            } elseif ($isSubtask && $parentKey !== '' && ! $parentIsEpic && (isset($inFile[$parentKey]) || isset($imported[$parentKey]))) {
                $row[Connector::ROW_KIND] = 'subtask';
                if ($typeColumn !== null) {
                    $row[$typeColumn] = 'subtask';
                }
                if (isset($inFile[$parentKey])) {
                    $row[Connector::PARENT_KEY] = $parentKey;
                } else {
                    $row[Connector::PARENT_ID] = (string) $imported[$parentKey]['id'];
                }
                $info['subtasks']++;

                continue;
            }

            if ($isSubtask) {
                $info['withoutParent']++;
            }
            // Without types, the file says what's a to-do: one that was a subtask on an earlier
            // import leaves its old parent, as Ready says.
            if ($subtaskWhenParent && $typeColumn === null) {
                $row[Connector::ROW_KIND] = 'todo';
            }
        }
        unset($row);
        foreach ($notImported as $index) {
            unset($values[$index]);
        }

        return $info;
    }

    /**
     * Leaves out a board's list rows, for a review without the structure.
     *
     * @param  array<string, mixed>|null  $preset  The recognised preset.
     * @param  array<int|string, array<string, mixed>>  $values  Rows; list rows are removed.
     */
    private function withoutListRows(?array $preset, array &$values): void
    {
        $values = array_filter($values, fn (array $row): bool => ! $this->isListRow($preset, $row));
    }

    /**
     * Whether a row is one of a board's lists (the preset's structure "lists"), by the column
     * the preset itself matches to Type: the board reader writes List there, whichever column
     * the person matched to Type.
     *
     * @param  array<string, mixed>|null  $preset  The recognised preset.
     * @param  array<string, mixed>  $row
     */
    private function isListRow(?array $preset, array $row): bool
    {
        $listTypes = array_map(fn ($type): string => mb_strtolower(trim((string) $type)), (array) ($preset['structure']['lists'] ?? []));
        $typeHeading = array_key_first(array_filter((array) ($preset['columns'] ?? []), fn ($field): bool => $field === 'type'));
        if ($listTypes === [] || $typeHeading === null) {
            return false;
        }
        // The row's own heading for it, compared as Presets matches headings (any case, "(2)" numbering).
        foreach ($row as $heading => $cell) {
            if (mb_strtolower(Presets::baseHeading((string) $heading)) === mb_strtolower((string) $typeHeading)) {
                return in_array(mb_strtolower(trim((string) $cell)), $listTypes, true);
            }
        }

        return false;
    }

    /**
     * Reviews rows for import the way the import page's check step does, and saves nothing: for
     * the MCP import tools and JSON-RPC, which send everything in one call.
     *
     * The columns start with the matches the page suggests after "Match the columns for me", and
     * the values with the recognised tool's translations (Jira's "Highest" is Critical) and, for a
     * cell naming several people, the first one Leantime knows. $matches and $choices change them.
     * The import page itself calls review() with its form's matching.
     *
     * @api
     *
     * @param  array<int, mixed>  $rows  The rows, each keyed by column heading. A row's spreadsheet
     *                                   row number is under Connector::ROW_KEY; rows without one are
     *                                   numbered from 2, below a heading row.
     * @param  string  $entity  What each row becomes: tickets, milestones, projects, users, ideas or goals.
     * @param  array<string, mixed>  $matches  Column heading => Leantime field key, over the suggestions.
     *                                         Connector::KEEP_IN_DESCRIPTION keeps the column at the end
     *                                         of the description; "" leaves it out.
     * @param  array<int, mixed>  $choices  Values to change for every row that has them: {column, from,
     *                                      to}. from "" means empty cells; to ReviewFixes::EMPTY leaves
     *                                      them empty; to "" undoes a translation.
     * @param  int|null  $projectId  The project for rows that name none.
     * @param  string  $importedBefore  For rows a former import of the same file made: "update" or "new".
     * @param  string  $epics  What Jira epics become: "milestones" or "todos".
     * @param  string  $newSprints  For sprint names the projects don't have: "create" or "leave".
     * @param  string  $completed  For rows the tool marks completed (Asana's Completed At): "done" (the default) or "keep" their status from the file.
     * @param  string  $lists  What a Trello board's lists are: "statuses" or "milestones".
     * @return array<string, mixed> The review (see review()), plus the matches, headings and the
     *                              entity's fields.
     *
     * @throws ValidationException When there are no rows or too many, or the entity, a column or a
     *                             field is unknown.
     */
    #[RequiresPermission(ConnectorPermissions::MANAGE, global: true)]
    public function reviewRows(array $rows, string $entity = 'tickets', array $matches = [], array $choices = [], ?int $projectId = null, string $importedBefore = '', string $epics = '', string $newSprints = '', string $completed = '', string $lists = ''): array
    {
        // Checked here too: the MCP tools call this in-process, past the JSON-RPC check.
        $this->authorize(ConnectorPermissions::MANAGE, forceGlobal: true);

        if (! isset($this->integrations->getAvailableEntities()[$entity])) {
            throw $this->invalid('entity', 'Unknown entity "'.$entity.'". Use tickets, milestones, projects, users, ideas or goals.');
        }

        $values = $this->numberedRows($rows);
        $headings = $this->headings($values);
        $entityFields = $this->integrations->getEntityFields($entity);
        $preset = $this->recognise($values, $entity);

        $suggested = $this->presets->suggest($headings, $entityFields, $preset, $entity);
        foreach ($matches as $heading => $field) {
            $field = trim((string) $field);
            if (! in_array((string) $heading, $headings, true)) {
                throw $this->invalid('matches', 'The file has no column "'.$heading.'". Its columns: '.implode(', ', $headings).'.');
            }
            if ($field !== '' && ! isset($entityFields[$field]) && $field !== Connector::KEEP_IN_DESCRIPTION) {
                throw $this->invalid('matches', 'Unknown field "'.$field.'" for column "'.$heading.'". Use a key of the entity\'s fields.');
            }
            unset($suggested[(string) $heading]);
            if ($field !== '') {
                $suggested[(string) $heading] = $field;
            }
        }
        $fields = [];
        foreach ($headings as $heading) {
            if (isset($suggested[$heading])) {
                $fields[] = ['sourceField' => $heading, 'leantimeField' => $suggested[$heading]];
            }
        }

        $fixes = $this->startingChoices($preset, $fields, $values, $entity);
        foreach ($choices as $choice) {
            if (! is_array($choice) || ! isset($choice['column']) || ! is_string($choice['column'])) {
                continue;
            }
            $from = trim((string) ($choice['from'] ?? ''));
            $key = ReviewFixes::fixKey($choice['column'], $from);
            unset($fixes[$key]);
            $to = trim((string) ($choice['to'] ?? ''));
            if ($to !== '' && ReviewFixes::isAllowed($from, $to)) {
                $fixes[$key] = ['column' => $choice['column'], 'from' => $from, 'to' => $to];
            }
        }

        return $this->review($values, $fields, $entity, $projectId, $fixes, $importedBefore, ['epics' => $epics, 'newSprints' => $newSprints, 'completed' => $completed, 'lists' => $lists])
            + ['matches' => $suggested, 'headings' => $headings, 'entityFields' => $entityFields];
    }

    /**
     * Reviews rows as reviewRows() does and imports them when nothing needs a fix or a choice.
     * The project team gets one summary per project, not a notification per row.
     *
     * @api
     *
     * @param  array<int, mixed>  $rows  See reviewRows().
     * @param  array<string, mixed>  $matches  See reviewRows().
     * @param  array<int, mixed>  $choices  See reviewRows().
     * @return array{result: ImportResult|null, review: array<string, mixed>} The outcome per row,
     *                                                                        or null when nothing
     *                                                                        was imported, and the review.
     *
     * @throws ValidationException See reviewRows().
     */
    #[RequiresPermission(ConnectorPermissions::MANAGE, global: true)]
    public function importRows(array $rows, string $entity = 'tickets', array $matches = [], array $choices = [], ?int $projectId = null, string $importedBefore = '', string $epics = '', string $newSprints = '', string $completed = '', string $lists = ''): array
    {
        $review = $this->reviewRows($rows, $entity, $matches, $choices, $projectId, $importedBefore, $epics, $newSprints, completed: $completed, lists: $lists);
        $result = $this->import($review);

        return ['result' => $result === false ? null : $result, 'review' => $review];
    }

    /**
     * The rows with their cells as text and each with its spreadsheet row number.
     *
     * @param  array<int, mixed>  $rows
     * @return array<int, array<string, mixed>>
     *
     * @throws ValidationException When there are no rows or too many, or a row isn't keyed by heading.
     */
    private function numberedRows(array $rows): array
    {
        if ($rows === []) {
            throw $this->invalid('rows', 'Pass the file as rows.');
        }
        if (count($rows) > self::MAX_ROWS) {
            throw $this->invalid('rows', 'The file has '.number_format(count($rows)).' rows; one call takes at most '.number_format(self::MAX_ROWS).'. Import it in parts.');
        }

        $values = [];
        foreach (array_values($rows) as $index => $row) {
            if (! is_array($row)) {
                throw $this->invalid('rows', 'Row '.($index + 1).' is not an object of column heading => value.');
            }
            $values[] = array_map(fn ($value): string => is_scalar($value) ? (string) $value : '', $row) + [Connector::ROW_KEY => (string) ($index + 2)];
        }

        return $values;
    }

    /**
     * A refusal of the caller's input, with the message for the caller.
     */
    private function invalid(string $field, string $message): ValidationException
    {
        return new ValidationException([$field => [$message]], $message);
    }

    /**
     * Imports the rows of a review that found nothing to fix.
     *
     * @param  array<string, mixed>  $review  What review() returned.
     * @return ImportResult|false False when the review still needs a fix.
     */
    public function import(array $review): ImportResult|false
    {
        if ($review['flags'] !== [] || self::needsAnswers($review)) {
            return false;
        }

        return $this->connector->importValues($review['parseFields'], $review['reviewedValues'], $review['entity']);
    }

    /**
     * Whether a review still has a question open: a value Leantime can't import without an
     * answer, such as a status it doesn't know. The check step asks each one (or lets the
     * person skip it), so an import through the API waits for an answer too. Filling empty
     * cells (the person or due date of rows without one) is optional and doesn't count.
     *
     * @param  array<string, mixed>  $review  What review() returned.
     */
    public static function needsAnswers(array $review): bool
    {
        foreach ((array) ($review['fixChoices']['open'] ?? []) as $choice) {
            if (empty($choice['optional'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The file's column headings, from all of its rows: rows an assistant passes (MCP, JSON-RPC)
     * needn't all have the same fields, and a field only later rows have still counts.
     *
     * @param  array<int|string, array<string, mixed>>  $values
     * @return array<int, string>
     */
    private function headings(array $values): array
    {
        $headings = [];
        foreach ($values as $row) {
            foreach (array_keys((array) $row) as $heading) {
                $headings[(string) $heading] = true;
            }
        }

        return array_values(array_diff(array_map(strval(...), array_keys($headings)), [Connector::ROW_KEY, ...Connector::REVIEW_KEYS]));
    }

    /**
     * A file cell without the reserved add-to-team marker (Connector::ADD_TO_TEAM) at its start,
     * however often it repeats there. Cells that don't start with it come back unchanged.
     */
    private function withoutTeamMarker(string $cell): string
    {
        if (! str_starts_with(ltrim($cell), Connector::ADD_TO_TEAM)) {
            return $cell;
        }
        do {
            $cell = trim(substr(ltrim($cell), strlen(Connector::ADD_TO_TEAM)));
        } while (str_starts_with($cell, Connector::ADD_TO_TEAM));

        return $cell;
    }
}

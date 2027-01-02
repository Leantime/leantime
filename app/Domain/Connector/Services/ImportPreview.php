<?php

namespace Leantime\Domain\Connector\Services;

use Carbon\CarbonImmutable;
use Leantime\Core\Language;
use Leantime\Domain\Tickets\Services\Tickets;

/**
 * What the check step's "Ready to import" lines show when opened ("In Leantime it will look like
 * this"): the projects and sprints the import creates, the milestones with their to-dos, and the first to-dos
 * as Leantime will list them. Built from a review (ImportReview::review()), so it shows the
 * file's own rows with the person's choices applied.
 */
class ImportPreview
{
    /** To-dos shown in a preview list; the rest is counted ("and 994 more"). */
    public const SHOWN = 5;

    /** @var array<int, array<int|string, mixed>> Status labels by project id. */
    private array $statusLabels = [];

    /**
     * The status and project of each to-do the import updates, as stored now (see Connector::storedStatuses()).
     *
     * @var array<int, array{status: int, projectId: int}>
     */
    private array $storedStatuses = [];

    public function __construct(
        private readonly Tickets $ticketService,
        private readonly ReviewTable $reviewTable,
        private readonly Connector $connector,
        private Language $language,
    ) {}

    /**
     * The previews of one review.
     *
     * @param  array<string, mixed>  $review  From ImportReview::review().
     * @return array{todos: array<int, array<string, mixed>>, todoCount: int, subtaskCount: int, milestones: array<int, array<string, mixed>>, sprints: array<int, array<string, mixed>>, projects: array<int, array{name: string, todoCount: int, team: array<int, string>}>, linksLeftOut: int}
     */
    public function build(array $review): array
    {
        $values = (array) ($review['values'] ?? []);
        $reviewed = (array) ($review['reviewedValues'] ?? []);
        $table = (array) ($review['table'] ?? []);
        $columnOf = [];
        foreach ((array) ($table['columns'] ?? []) as $position => $column) {
            $columnOf[(string) $column['field']] ??= ['source' => (string) $column['source'], 'position' => $position];
        }
        $headlineColumn = $columnOf['headline']['source'] ?? null;
        // The file's own key column (Jira's Issue key): milestones and parents are named by it.
        $keyColumn = null;
        foreach ((array) ($review['parseFields'] ?? []) as $match) {
            if (str_starts_with((string) $match['leantimeField'], Connector::SOURCE_KEY.':')) {
                $keyColumn = (string) $match['sourceField'];
            }
        }

        // What the check table shows for each row (people's names, effort labels), by sheet row.
        $shownCells = [];
        foreach ((array) ($table['rows'] ?? []) as $row) {
            $shownCells[(int) $row['row']] = $row['cells'];
        }
        $cell = function (int $rowNumber, string $field) use ($shownCells, $columnOf): string {
            $position = $columnOf[$field]['position'] ?? null;

            return $position === null ? '' : trim((string) ($shownCells[$rowNumber][$position]['value'] ?? ''));
        };

        $titleByKey = [];
        // The project of each keyed row: the import links a to-do to a milestone, and a subtask to
        // its parent, only within one project (see Connector::importTickets()), so the preview does too.
        $projectByKey = [];
        $rowsByIndex = [];
        $idColumn = $columnOf['id']['source'] ?? Connector::IMPORTED_ID;
        foreach ($values as $index => $raw) {
            $rowNumber = (int) ($raw[Connector::ROW_KEY] ?? ((int) $index + 2));
            $title = $headlineColumn !== null ? trim((string) ($raw[$headlineColumn] ?? '')) : '';
            // An update with an empty title keeps its own (see Connector::withoutEmptyUpdateTitle()),
            // as a to-do, a milestone or a subtask's parent.
            $updates = $reviewed[$index] ?? $raw;
            if ($title === '' && trim((string) ($updates[$idColumn] ?? $updates[Connector::IMPORTED_ID] ?? '')) !== '') {
                $title = $this->language->__('text.import_value_keeps');
            }
            $rowsByIndex[$index] = ['number' => $rowNumber, 'title' => $title, 'raw' => $raw, 'reviewed' => $reviewed[$index] ?? $raw];
            if ($keyColumn !== null && trim((string) ($raw[$keyColumn] ?? '')) !== '') {
                $titleByKey[trim((string) $raw[$keyColumn])] = $title;
                $projectByKey[trim((string) $raw[$keyColumn])] = $this->connector->projectOf($rowsByIndex[$index]['reviewed']);
            }
            // A row without a key (monday.com without Item ID) is linked by its sheet row.
            if (isset($raw[Connector::ROW_KEY])) {
                $titleByKey[Connector::ROW_LINK.$raw[Connector::ROW_KEY]] = $title;
                $projectByKey[Connector::ROW_LINK.$raw[Connector::ROW_KEY]] = $this->connector->projectOf($rowsByIndex[$index]['reviewed']);
            }
        }
        // Parents an earlier import made (the file names them by id, not by a row of its own), and
        // the projects of milestones an earlier import made, read for all of them at once.
        $parentById = $this->parentsById($rowsByIndex);
        // The status each updated to-do has now, read for all of them at once: an update that sets
        // none keeps it, and its milestone's progress counts it.
        $this->storedStatuses = $this->connector->storedStatuses(array_map(
            fn (array $row): int => is_numeric($id = trim((string) ($row['reviewed'][$idColumn] ?? $row['reviewed'][Connector::IMPORTED_ID] ?? ''))) ? (int) $id : 0,
            $rowsByIndex,
        ));
        $milestoneProjectById = $this->connector->projectsOfItems(array_map(fn (array $row): int => (int) ($row['raw'][Connector::MILESTONE_ID] ?? 0), $rowsByIndex));
        $keyOf = fn (array $raw): string => (string) ($raw[Connector::MILESTONE_KEY] ?? '');

        $todos = [];
        $todoCount = 0;
        $subtaskCount = 0;
        $milestones = [];
        $milestoneTodos = [];
        $sprintTodos = [];
        // Projects the import creates (a stand-in id below 0): their to-dos and team.
        $newProjects = [];
        foreach ($rowsByIndex as $row) {
            $raw = $row['raw'];
            $kind = (string) ($raw[Connector::ROW_KIND] ?? '');
            $standIn = (int) ($row['reviewed']['projectId'] ?? 0);
            if ($standIn < 0) {
                $newProjects[$standIn] ??= ['name' => (string) ($row['reviewed'][Connector::NEW_PROJECT_NAME] ?? ''), 'todoCount' => 0, 'team' => []];
                $newProjects[$standIn]['todoCount'] += $kind === 'milestone' ? 0 : 1;
                $editorId = $row['reviewed']['editorId'] ?? '';
                if (is_numeric($editorId) && (int) $editorId > 0) {
                    $newProjects[$standIn]['team'][(int) $editorId] = $this->reviewTable->personName((int) $editorId);
                }
            }
            if ($kind === 'milestone') {
                $milestones[] = [
                    'key' => $keyColumn !== null ? trim((string) ($raw[$keyColumn] ?? '')) : '',
                    'project' => $this->connector->projectOf($row['reviewed']),
                    'title' => $row['title'],
                    // The due date the import will save: its own, else its to-dos' latest (see Connector).
                    'due' => $this->connector->milestoneDueDate((array) ($review['parseFields'] ?? []), $reviewed, $row['reviewed']),
                ];

                continue;
            }

            $todo = $this->todo($row, $cell, $titleByKey, $columnOf['storypoints']['source'] ?? null, $columnOf, $projectByKey, $parentById);
            $todoCount++;
            if ($todo['subtask']) {
                $subtaskCount++;
            }
            if (count($todos) < self::SHOWN) {
                $todos[] = $todo;
            }
            if ($keyOf($raw) !== '') {
                $milestoneTodos[$keyOf($raw)][] = ['todo' => $todo, 'project' => $this->connector->projectOf($row['reviewed'])];
            }
            // Sprint names belong to a project: "Sprint 1" in two projects is two sprints.
            $sprint = (string) ($row['reviewed'][Connector::NEW_SPRINT] ?? '');
            if ($sprint !== '') {
                $sprintTodos[(int) ($row['reviewed']['projectId'] ?? $row['reviewed'][Connector::STORED_PROJECT] ?? 0).':'.mb_strtolower($sprint)][] = $row['title'];
            }
        }

        // Links the import leaves out because the epic or parent is in another project.
        $linksLeftOut = 0;
        $milestoneProjects = array_column($milestones, 'project', 'key');
        foreach ($milestoneTodos as $key => $children) {
            foreach ($children as $child) {
                if (isset($milestoneProjects[$key]) && ($child['project'] === 0 || $child['project'] !== $milestoneProjects[$key])) {
                    $linksLeftOut++;
                }
            }
        }
        foreach ($rowsByIndex as $row) {
            $rowProject = $this->connector->projectOf($row['reviewed']);
            // A milestone an earlier import made, in another project.
            $milestoneId = (int) ($row['raw'][Connector::MILESTONE_ID] ?? 0);
            if ($milestoneId > 0 && isset($milestoneProjectById[$milestoneId]) && $milestoneProjectById[$milestoneId] !== $rowProject) {
                $linksLeftOut++;
            }
            if (($row['raw'][Connector::ROW_KIND] ?? '') !== 'subtask') {
                continue;
            }
            $parentKey = (string) ($row['raw'][Connector::PARENT_KEY] ?? '');
            $parentId = (int) ($row['raw'][Connector::PARENT_ID] ?? 0);
            if (($parentKey !== '' && isset($projectByKey[$parentKey]) && $projectByKey[$parentKey] !== $rowProject)
                || ($parentId > 0 && isset($parentById[$parentId]) && $parentById[$parentId]['projectId'] !== $rowProject)) {
                $linksLeftOut++;
            }
        }

        foreach ($milestones as &$milestone) {
            // Only the to-dos in the milestone's own project go into it.
            $children = array_column(array_filter($milestoneTodos[$milestone['key']] ?? [], fn (array $child): bool => $child['project'] !== 0 && $child['project'] === $milestone['project']), 'todo');
            $milestone['todos'] = array_slice($children, 0, self::SHOWN);
            $milestone['todoCount'] = count($children);
            // How far along it starts, as its progress bar will show it: Leantime's own milestone
            // progress (effort and priority weighted, see Tickets::getMilestoneProgress()) of its to-dos.
            $milestone['percentDone'] = (int) round(Tickets::progressOf(
                array_map(fn (array $todo): array => ['storypoints' => $todo['storypoints'], 'priority' => $todo['priority'], 'status' => $todo['done'] ? 'done' : 'open'], $children),
                ['done' => ['statusType' => 'DONE']],
            ));
            unset($milestone['project']);
        }
        unset($milestone);

        $sprints = [];
        foreach ((array) ($review['structure']['newSprints'] ?? []) as $sprint) {
            $titles = $sprintTodos[(int) ($sprint['projectId'] ?? 0).':'.mb_strtolower((string) $sprint['name'])] ?? [];
            $sprints[] = [
                'name' => (string) $sprint['name'],
                'project' => (string) ($sprint['project'] ?? ''),
                'start' => (string) ($sprint['start'] ?? ''),
                'end' => (string) ($sprint['end'] ?? ''),
                // Calendar days in the person's timezone (see Connector::newSprintDates()), shown as such.
                'startLabel' => $this->calendarDay((string) ($sprint['start'] ?? '')),
                'endLabel' => $this->calendarDay((string) ($sprint['end'] ?? '')),
                'todos' => array_slice($titles, 0, self::SHOWN),
                'todoCount' => count($titles),
            ];
        }

        // The person importing is on each new project's team, first.
        $projects = [];
        foreach ($newProjects as $project) {
            $team = array_values(array_diff_key($project['team'], [(int) session('userdata.id') => true]));
            $projects[] = ['name' => $project['name'], 'todoCount' => $project['todoCount'], 'team' => [$this->language->__('label.import_ready_you'), ...$team]];
        }

        return [
            'todos' => $todos,
            'todoCount' => $todoCount,
            'subtaskCount' => $subtaskCount,
            'milestones' => $milestones,
            'sprints' => $sprints,
            'projects' => $projects,
            'linksLeftOut' => $linksLeftOut,
        ];
    }

    /**
     * One to-do as the preview lists it: its title, status (name and colour), person and effort,
     * and for a subtask the to-do it goes under.
     *
     * @param  array{number: int, title: string, raw: array<string, mixed>, reviewed: array<string, mixed>}  $row
     * @param  callable(int, string): string  $cell  What the check table shows for a row's field.
     * @param  array<string, string>  $titleByKey  Titles of the file's rows by their key.
     * @param  string|null  $effortColumn  The column matched to Effort.
     * @param  array<string, array{source: string, position: int}>  $columnOf  The check table's column of each Leantime field.
     * @param  array<string, int>  $projectByKey  The project of each keyed row.
     * @param  array<int, array{title: string, projectId: int}>  $parentById  Parents an earlier import made.
     * @return array{title: string, status: string, statusClass: ?string, done: bool, storypoints: float, priority: int, person: string, effort: string, subtask: bool, parent: string}
     */
    private function todo(array $row, callable $cell, array $titleByKey, ?string $effortColumn, array $columnOf = [], array $projectByKey = [], array $parentById = []): array
    {
        // A value skipped on a row that updates a to-do: the to-do keeps its own.
        $skipped = Connector::skippedColumns($row['reviewed']);
        $idColumn = $columnOf['id']['source'] ?? Connector::IMPORTED_ID;
        $isUpdate = trim((string) ($row['reviewed'][$idColumn] ?? $row['reviewed'][Connector::IMPORTED_ID] ?? '')) !== '';
        $keeps = fn (string $field): bool => $isUpdate && isset($columnOf[$field]) && in_array($columnOf[$field]['source'], $skipped, true);

        // Effort by its label ("M"), as the to-do shows it.
        $points = $effortColumn !== null ? trim((string) ($row['reviewed'][$effortColumn] ?? '')) : '';
        $effort = $points !== '' ? (string) ($this->ticketService->getEffortLabels()[$points] ?? $points) : '';
        $priority = isset($columnOf['priority']) ? trim((string) ($row['reviewed'][$columnOf['priority']['source']] ?? '')) : '';
        $reviewed = $row['reviewed'];
        $projectId = (int) ($reviewed['projectId'] ?? $reviewed[Connector::STORED_PROJECT] ?? 0);
        $statusId = $reviewed['status'] ?? null;
        if (($statusId === null || $statusId === '') && $projectId !== 0 && ! $isUpdate) {
            // No status: a new to-do gets its project's starting status (see Tickets::addTicket()).
            $statusId = $this->newStatusId($projectId);
        }
        // A status the import adds to the project (chosen on the check step) shows by its name.
        $newStatus = Connector::newStatus((string) ($reviewed[Connector::NEW_STATUS_CHOSEN] ?? ''));
        if ($newStatus !== null && ($reviewed['status'] ?? null) === null) {
            $statusId = null;
        }
        $label = $projectId !== 0 && $statusId !== null && $statusId !== '' ? ($this->statusLabels($projectId)[$statusId] ?? null) : null;
        $status = is_array($label) ? (string) ($label['name'] ?? '') : ($newStatus['name'] ?? $cell($row['number'], 'status'));
        if (! is_array($label) && $newStatus === null && $isUpdate && ($reviewed['status'] ?? null) === null) {
            // An update without a status keeps its own, also for rows past the check table's first ones.
            $status = $this->language->__('text.import_value_keeps');
        }
        if ($keeps('status')) {
            [$label, $status] = [null, $this->language->__('text.import_value_keeps')];
        }
        // A kept status still counts in its milestone's progress: the one the to-do has now.
        $keptDone = false;
        if (! is_array($label) && $isUpdate && ($keeps('status') || ($newStatus === null && ($reviewed['status'] ?? null) === null))) {
            $updateId = trim((string) ($reviewed[$idColumn] ?? $reviewed[Connector::IMPORTED_ID] ?? ''));
            $stored = is_numeric($updateId) ? ($this->storedStatuses[(int) $updateId] ?? null) : null;
            if ($stored !== null && $stored['projectId'] === $projectId) {
                $storedLabel = $this->statusLabels($projectId)[$stored['status']] ?? null;
                $keptDone = is_array($storedLabel) && strtoupper((string) ($storedLabel['statusType'] ?? '')) === 'DONE';
            }
        }
        if ($keeps('storypoints')) {
            $effort = '';
        }
        $isSubtask = ($row['raw'][Connector::ROW_KIND] ?? '') === 'subtask';
        $parent = '';
        if ($isSubtask) {
            $parentKey = (string) ($row['raw'][Connector::PARENT_KEY] ?? '');
            $parentId = (int) ($row['raw'][Connector::PARENT_ID] ?? 0);
            if ($parentKey !== '' && ($projectByKey[$parentKey] ?? null) === $projectId) {
                $parent = (string) ($titleByKey[$parentKey] ?? '');
            } elseif ($parentId > 0 && ($parentById[$parentId]['projectId'] ?? null) === $projectId) {
                $parent = $parentById[$parentId]['title'];
            }
        }

        return [
            'title' => $row['title'],
            'status' => $status,
            'statusClass' => is_array($label) ? (string) ($label['class'] ?? '') : null,
            // Whether it comes in with a done status (a milestone's progress counts it). A status the
            // import adds has no label yet: its kind tells.
            'done' => $keptDone || (is_array($label)
                ? strtoupper((string) ($label['statusType'] ?? '')) === 'DONE'
                : $newStatus !== null && ! $keeps('status') && $newStatus['kind'] === 'done'),
            // Its effort points and priority (1-5) as the import saves them, 0 when it has none: they
            // weigh it in its milestone's progress.
            'storypoints' => ! $keeps('storypoints') && is_numeric($points) ? (float) $points : 0.0,
            'priority' => ! $keeps('priority') && is_numeric($priority) ? (int) $priority : 0,
            'person' => $keeps('editorId') ? $this->language->__('text.import_value_keeps') : $this->person($row['reviewed'], $cell($row['number'], 'editorId')),
            'effort' => $effort,
            'subtask' => $isSubtask,
            'parent' => $parent,
        ];
    }

    /**
     * Who a to-do goes to, from the reviewed row (the check table only holds the first rows).
     *
     * @param  array<string, mixed>  $reviewed  The row as the review read it.
     * @param  string  $shown  What the check table shows for it, when the row is in it.
     */
    private function person(array $reviewed, string $shown): string
    {
        $editorId = $reviewed['editorId'] ?? '';
        if (is_numeric($editorId) && (int) $editorId > 0) {
            return $this->reviewTable->personName((int) $editorId);
        }

        return $shown !== '' ? $shown : $this->language->__('text.import_value_unassigned');
    }

    /**
     * A calendar day (Y-m-d, in the person's timezone) in the person's date format; '' when it
     * isn't one. Read in their timezone, so it isn't moved a day as a UTC date would be.
     */
    private function calendarDay(string $day): string
    {
        if ($day === '') {
            return '';
        }
        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $day, dtHelper()->userNow()->getTimezone());
        } catch (\Exception) {
            return '';
        }

        return $date instanceof CarbonImmutable ? $date->formatDateForUser() : '';
    }

    /**
     * The status a new to-do gets in a project: the first of its NEW type, as addTicket() picks.
     */
    private function newStatusId(int $projectId): int|string|null
    {
        foreach ($this->statusLabels($projectId) as $id => $label) {
            if (strtoupper((string) ($label['statusType'] ?? '')) === 'NEW') {
                return $id;
            }
        }

        return null;
    }

    /**
     * The parents an earlier import made that the rows name by id (PARENT_ID), each read once:
     * their title and project, which the preview shows. One the person can't open, or that is
     * gone, is left out.
     *
     * @param  array<int|string, array{raw: array<string, mixed>}>  $rows
     * @return array<int, array{title: string, projectId: int}>
     */
    private function parentsById(array $rows): array
    {
        $parents = [];
        foreach ($rows as $row) {
            $id = (int) ($row['raw'][Connector::PARENT_ID] ?? 0);
            if ($id <= 0 || array_key_exists($id, $parents)) {
                continue;
            }
            $parents[$id] = null;
            try {
                $ticket = $this->ticketService->getTicket($id);
            } catch (\Throwable) {
                continue;
            }
            if (is_object($ticket)) {
                $parents[$id] = ['title' => (string) ($ticket->headline ?? ''), 'projectId' => (int) ($ticket->projectId ?? 0)];
            }
        }

        return array_filter($parents);
    }

    /**
     * A project's status labels, read once.
     *
     * @return array<int|string, mixed>
     */
    private function statusLabels(int $projectId): array
    {
        // A project the import creates (a stand-in id below 0) starts with the default statuses.
        return $this->statusLabels[$projectId] ??= (array) ($projectId < 0 ? $this->ticketService->getDefaultStatusLabels() : $this->ticketService->getStatusLabels($projectId));
    }
}

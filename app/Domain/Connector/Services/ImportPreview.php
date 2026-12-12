<?php

namespace Leantime\Domain\Connector\Services;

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

    public function __construct(
        private Tickets $ticketService,
        private ReviewTable $reviewTable,
        private Connector $connector,
        private Language $language,
    ) {}

    /**
     * The previews of one review.
     *
     * @param  array<string, mixed>  $review  From ImportReview::review().
     * @return array{todos: array<int, array<string, mixed>>, todoCount: int, subtaskCount: int, milestones: array<int, array<string, mixed>>, sprints: array<int, array<string, mixed>>, projects: array<int, array{name: string, todoCount: int, team: array<int, string>}>}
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
        $rowsByIndex = [];
        foreach ($values as $index => $raw) {
            $rowNumber = (int) ($raw[Connector::ROW_KEY] ?? ((int) $index + 2));
            $title = $headlineColumn !== null ? trim((string) ($raw[$headlineColumn] ?? '')) : '';
            $rowsByIndex[$index] = ['number' => $rowNumber, 'title' => $title, 'raw' => $raw, 'reviewed' => $reviewed[$index] ?? $raw];
            if ($keyColumn !== null && trim((string) ($raw[$keyColumn] ?? '')) !== '') {
                $titleByKey[trim((string) $raw[$keyColumn])] = $title;
            }
        }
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
                    'title' => $row['title'],
                    // The due date the import will save: its own, else its to-dos' latest (see Connector).
                    'due' => $this->connector->milestoneDueDate((array) ($review['parseFields'] ?? []), $reviewed, $row['reviewed']),
                ];

                continue;
            }

            $todo = $this->todo($row, $cell, $titleByKey, $columnOf['storypoints']['source'] ?? null, $columnOf);
            $todoCount++;
            if ($todo['subtask']) {
                $subtaskCount++;
            }
            if (count($todos) < self::SHOWN) {
                $todos[] = $todo;
            }
            if ($keyOf($raw) !== '') {
                $milestoneTodos[$keyOf($raw)][] = $todo;
            }
            // Sprint names belong to a project: "Sprint 1" in two projects is two sprints.
            $sprint = (string) ($row['reviewed'][Connector::NEW_SPRINT] ?? '');
            if ($sprint !== '') {
                $sprintTodos[(int) ($row['reviewed']['projectId'] ?? $row['reviewed'][Connector::STORED_PROJECT] ?? 0).':'.mb_strtolower($sprint)][] = $row['title'];
            }
        }

        foreach ($milestones as &$milestone) {
            $children = $milestoneTodos[$milestone['key']] ?? [];
            $milestone['todos'] = array_slice($children, 0, self::SHOWN);
            $milestone['todoCount'] = count($children);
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
     * @return array{title: string, status: string, statusClass: ?string, person: string, effort: string, subtask: bool, parent: string}
     */
    private function todo(array $row, callable $cell, array $titleByKey, ?string $effortColumn, array $columnOf = []): array
    {
        // A value skipped on a row that updates a to-do: the to-do keeps its own.
        $skipped = array_filter(explode(Connector::SKIPPED_SEPARATOR, (string) ($row['reviewed'][Connector::SKIPPED] ?? '')));
        $idColumn = $columnOf['id']['source'] ?? Connector::IMPORTED_ID;
        $isUpdate = trim((string) ($row['reviewed'][$idColumn] ?? $row['reviewed'][Connector::IMPORTED_ID] ?? '')) !== '';
        $keeps = fn (string $field): bool => $isUpdate && isset($columnOf[$field]) && in_array($columnOf[$field]['source'], $skipped, true);

        // Effort by its label ("M"), as the to-do shows it.
        $points = $effortColumn !== null ? trim((string) ($row['reviewed'][$effortColumn] ?? '')) : '';
        $effort = $points !== '' ? (string) ($this->ticketService->getEffortLabels()[$points] ?? $points) : '';
        $reviewed = $row['reviewed'];
        $projectId = (int) ($reviewed['projectId'] ?? $reviewed[Connector::STORED_PROJECT] ?? 0);
        $statusId = $reviewed['status'] ?? null;
        $label = $projectId !== 0 && $statusId !== null && $statusId !== '' ? ($this->statusLabels($projectId)[$statusId] ?? null) : null;
        $status = is_array($label) ? (string) ($label['name'] ?? '') : $cell($row['number'], 'status');
        if ($keeps('status')) {
            [$label, $status] = [null, $this->language->__('text.import_value_keeps')];
        }
        if ($keeps('storypoints')) {
            $effort = '';
        }
        $isSubtask = ($row['raw'][Connector::ROW_KIND] ?? '') === 'subtask';

        return [
            'title' => $row['title'],
            'status' => $status,
            'statusClass' => is_array($label) ? (string) ($label['class'] ?? '') : null,
            'person' => $keeps('editorId') ? $this->language->__('text.import_value_keeps') : $this->person($row['reviewed'], $cell($row['number'], 'editorId')),
            'effort' => $effort,
            'subtask' => $isSubtask,
            'parent' => $isSubtask ? (string) ($titleByKey[(string) ($row['raw'][Connector::PARENT_KEY] ?? '')] ?? '') : '',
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

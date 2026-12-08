<?php

namespace Leantime\Domain\Connector\Services;

use Leantime\Domain\Tickets\Services\Tickets;

/**
 * What the check step's "Ready to import" lines show when opened ("In Leantime it will look like
 * this"): the milestones with their to-dos, the sprints the import creates, and the first to-dos
 * as Leantime will list them. Built from a review (ImportReview::review()), so it shows the
 * file's own rows with the person's choices applied.
 */
class ImportPreview
{
    /** To-dos shown in a preview list; the rest is counted ("and 994 more"). */
    public const SHOWN = 5;

    /** @var array<int, array<int|string, mixed>> Status labels by project id. */
    private array $statusLabels = [];

    public function __construct(private Tickets $ticketService) {}

    /**
     * The previews of one review.
     *
     * @param  array<string, mixed>  $review  From ImportReview::review().
     * @return array{todos: array<int, array<string, mixed>>, todoCount: int, subtaskCount: int, milestones: array<int, array<string, mixed>>, sprints: array<int, array<string, mixed>>}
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
        $dueColumn = $columnOf['dateToFinish']['source'] ?? null;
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
        foreach ($rowsByIndex as $row) {
            $raw = $row['raw'];
            $kind = (string) ($raw[Connector::ROW_KIND] ?? '');
            if ($kind === 'milestone') {
                $milestones[] = [
                    'key' => $keyColumn !== null ? trim((string) ($raw[$keyColumn] ?? '')) : '',
                    'title' => $row['title'],
                    // As the review read it: a tool's own date format (Jira's 18/Dec/26) is already read there.
                    'due' => $dueColumn !== null ? $this->date(trim((string) ($row['reviewed'][$dueColumn] ?? ''))) : null,
                ];

                continue;
            }

            $todo = $this->todo($row, $cell, $titleByKey, $columnOf['storypoints']['source'] ?? null);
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
            $sprint = (string) ($row['reviewed'][Connector::NEW_SPRINT] ?? '');
            if ($sprint !== '') {
                $sprintTodos[mb_strtolower($sprint)][] = $row['title'];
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
            $titles = $sprintTodos[mb_strtolower((string) $sprint['name'])] ?? [];
            $sprints[] = [
                'name' => (string) $sprint['name'],
                'project' => (string) ($sprint['project'] ?? ''),
                'start' => (string) ($sprint['start'] ?? ''),
                'end' => (string) ($sprint['end'] ?? ''),
                'todos' => array_slice($titles, 0, self::SHOWN),
                'todoCount' => count($titles),
            ];
        }

        return [
            'todos' => $todos,
            'todoCount' => $todoCount,
            'subtaskCount' => $subtaskCount,
            'milestones' => $milestones,
            'sprints' => $sprints,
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
     * @return array{title: string, status: string, statusClass: ?string, person: string, effort: string, subtask: bool, parent: string}
     */
    private function todo(array $row, callable $cell, array $titleByKey, ?string $effortColumn): array
    {
        // Effort by its label ("M"), as the to-do shows it.
        $points = $effortColumn !== null ? trim((string) ($row['reviewed'][$effortColumn] ?? '')) : '';
        $effort = $points !== '' ? (string) ($this->ticketService->getEffortLabels()[$points] ?? $points) : '';
        $reviewed = $row['reviewed'];
        $projectId = (int) ($reviewed['projectId'] ?? 0);
        $statusId = $reviewed['status'] ?? null;
        $label = $projectId > 0 && $statusId !== null && $statusId !== '' ? ($this->statusLabels($projectId)[$statusId] ?? null) : null;
        $status = is_array($label) ? (string) ($label['name'] ?? '') : $cell($row['number'], 'status');
        $isSubtask = ($row['raw'][Connector::ROW_KIND] ?? '') === 'subtask';

        return [
            'title' => $row['title'],
            'status' => $status,
            'statusClass' => is_array($label) ? (string) ($label['class'] ?? '') : null,
            'person' => $cell($row['number'], 'editorId'),
            'effort' => $effort,
            'subtask' => $isSubtask,
            'parent' => $isSubtask ? (string) ($titleByKey[(string) ($row['raw'][Connector::PARENT_KEY] ?? '')] ?? '') : '',
        ];
    }

    /**
     * A date from the file in the database's format, or null when it can't be read.
     */
    private function date(string $value): ?string
    {
        if ($value === '') {
            return null;
        }
        try {
            return (new ImportDates)->parse($value)->formatDateTimeForDb();
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * A project's status labels, read once.
     *
     * @return array<int|string, mixed>
     */
    private function statusLabels(int $projectId): array
    {
        return $this->statusLabels[$projectId] ??= (array) $this->ticketService->getStatusLabels($projectId);
    }
}

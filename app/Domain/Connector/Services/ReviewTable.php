<?php

namespace Leantime\Domain\Connector\Services;

use Leantime\Core\Language;
use Leantime\Domain\Projects\Services\Projects;
use Leantime\Domain\Tickets\Services\Tickets;
use Leantime\Domain\Users\Services\Users;

/**
 * The table of the review ("Check") step: each mapped value as Leantime will save it, where it
 * came from, and the problems of each cell.
 *
 * To-dos and milestones show resolved values (a person's name, a priority's label, a date in the
 * user's format, a status of the project) with the file's own value as a note when it differs.
 * Other imports show the file's values as they are.
 */
class ReviewTable
{
    /** Rows shown when nothing needs a fix; the rest is counted. */
    public const ROWS_SHOWN = 50;

    /** Rows that need a fix shown at most; the rest are counted ("N more rows need a fix"). */
    public const PROBLEM_ROWS_SHOWN = 200;

    /** Entities whose values are shown resolved. */
    private const RESOLVED_ENTITIES = ['tickets', 'milestones'];

    /** @var array<int, string>|null Full names of people by id. */
    private ?array $names = null;

    /** @var array<int, array<int|string, mixed>> Status labels by project id. */
    private array $statusLabels = [];

    /** @var array<int, string> Project names by id. */
    private array $projectNames = [];

    public function __construct(
        private readonly Users $userService,
        private readonly Tickets $ticketService,
        private readonly Projects $projectService,
        private Language $language,
    ) {}

    /**
     * Builds the review table.
     *
     * @param  string  $entity  Entity key.
     * @param  array<int, array{sourceField: string, leantimeField: string}>  $fields  Column matches.
     * @param  array<int|string, array<string, mixed>>  $rawValues  The rows as in the file.
     * @param  array<int|string, array<string, mixed>>  $reviewedValues  The same rows as the review read them.
     * @param  array{cells: array<int, array<string, array<int, string>>>, general: array<int, string>}  $problems  What the review found.
     * @param  array<string, array<string, mixed>>  $leantimeFields  The entity's fields (names).
     * @return array{columns: array<int, array{source: string, field: string, name: string, notInFile: ?string}>, rows: array<int, array{row: int, cells: array<int, array{value: string, note: ?string, problems: array<int, string>, muted: bool, userId: ?int}>}>, total: int, problemRows: int, hiddenRows: int, hiddenProblemRows: int, counts: array<string, int>, projects: array<int, string>, resolved: bool}
     */
    public function build(string $entity, array $fields, array $rawValues, array $reviewedValues, array $problems, array $leantimeFields): array
    {
        $columns = array_map(fn (array $match): array => [
            'source' => (string) $match['sourceField'],
            'field' => (string) $match['leantimeField'],
            'name' => $match['leantimeField'] === Connector::KEEP_IN_DESCRIPTION
                ? $this->language->__('label.import_keep_in_description')
                : (string) ($leantimeFields[$match['leantimeField']]['name'] ?? $match['leantimeField']),
            'notInFile' => null,
        ], array_values($fields));

        $resolve = in_array($entity, self::RESOLVED_ENTITIES, true);
        if ($resolve) {
            // Values the file has no column for get a column of their own, saying where they come from.
            array_push($columns, ...$this->notInFileColumns($entity, $columns, $leantimeFields));
        }
        $idColumn = $this->sourceOf($columns, $entity === 'tickets' || $entity === 'milestones' ? 'id' : 'itemId');
        $assigneeColumn = $this->sourceOf($columns, 'editorId');
        $problemRows = 0;
        // Jira epics imported as milestones are counted as milestones, not as to-dos.
        $counts = ['new' => 0, 'updates' => 0, 'newMilestones' => 0, 'milestoneUpdates' => 0, 'assigned' => 0, 'unassigned' => 0];
        $projects = [];
        $problemIndexes = [];

        // Counts cover every row; cells are formatted only for the rows that are shown.
        foreach ($rawValues as $index => $raw) {
            $rowNumber = (int) ($raw[Connector::ROW_KEY] ?? ((int) $index + 2));
            $reviewed = $reviewedValues[$index] ?? $raw;
            if (($problems['cells'][$rowNumber] ?? []) !== []) {
                $problemRows++;
                $problemIndexes[] = $index;
            }

            // Any Id updates (or fails at import); only a blank one adds (see Connector::hasId()).
            $isUpdate = $idColumn !== null && trim((string) ($raw[$idColumn] ?? '')) !== '';
            $isMilestone = $entity === 'tickets' && ($raw[Connector::ROW_KIND] ?? '') === 'milestone';
            $counts[$isMilestone ? ($isUpdate ? 'milestoneUpdates' : 'newMilestones') : ($isUpdate ? 'updates' : 'new')]++;
            if ($resolve) {
                if ((int) ($reviewed['editorId'] ?? 0) > 0) {
                    $counts['assigned']++;
                } elseif (! $isUpdate || ($assigneeColumn !== null && ($reviewed[$assigneeColumn] ?? '') === ReviewFixes::EMPTY)) {
                    $counts['unassigned']++;
                }
                if ((int) ($reviewed['projectId'] ?? 0) > 0) {
                    $projects[(int) $reviewed['projectId']] ??= $this->projectName((int) $reviewed['projectId']);
                }
            }
        }

        $total = count($rawValues);
        // With problems, the rows that need a fix (at most PROBLEM_ROWS_SHOWN); otherwise the first rows.
        $shownIndexes = $problemIndexes !== []
            ? array_slice($problemIndexes, 0, self::PROBLEM_ROWS_SHOWN)
            : array_slice(array_keys($rawValues), 0, self::ROWS_SHOWN);

        $shown = [];
        foreach ($shownIndexes as $index) {
            $raw = $rawValues[$index];
            $rowNumber = (int) ($raw[Connector::ROW_KEY] ?? ((int) $index + 2));
            $reviewed = $reviewedValues[$index] ?? $raw;
            $rowProblems = $problems['cells'][$rowNumber] ?? [];
            $isUpdate = $idColumn !== null && trim((string) ($raw[$idColumn] ?? '')) !== '';

            $cells = [];
            foreach ($columns as $column) {
                $cellProblems = $rowProblems[$column['source']] ?? [];
                $cell = $column['notInFile'] !== null
                    ? $this->notInFileCell($column, $reviewed, $isUpdate)
                    : ($resolve
                    ? ($cellProblems === [] ? $this->resolvedCell($column, $raw, $reviewed, $isUpdate) : $this->problemCell($column, $raw, $reviewed))
                    : $this->plainCell((string) ($raw[$column['source']] ?? '')));
                $cell['problems'] = $cellProblems;
                $cells[] = $cell;
            }

            $shown[] = ['row' => $rowNumber, 'cells' => $cells, 'hasProblems' => $rowProblems !== []];
        }

        return [
            'columns' => $columns,
            'rows' => $shown,
            'total' => $total,
            'problemRows' => $problemRows,
            'hiddenRows' => $total - count($shown),
            'hiddenProblemRows' => $problemRows - count(array_filter($shown, fn (array $row) => $row['hasProblems'])),
            'counts' => $counts,
            'projects' => array_values($projects),
            'resolved' => $resolve,
        ];
    }

    /**
     * A value shown as it is in the file.
     *
     * @return array{value: string, note: ?string, problems: array<int, string>, muted: bool, userId: ?int}
     */
    private function plainCell(string $value): array
    {
        return ['value' => trim($value), 'note' => null, 'problems' => [], 'muted' => false, 'userId' => null];
    }

    /**
     * A to-do or milestone value with a problem, as the review read it: the file's value, or what
     * a choice on the check step put there, with the file's value as a note. The problem is about
     * the value that was read.
     *
     * @param  array{source: string, field: string, name: string}  $column
     * @param  array<string, mixed>  $raw  The row as in the file.
     * @param  array<string, mixed>  $reviewed  The row as the review read it.
     * @return array{value: string, note: ?string, problems: array<int, string>, muted: bool, userId: ?int}
     */
    private function problemCell(array $column, array $raw, array $reviewed): array
    {
        $inFile = trim((string) ($raw[$column['source']] ?? ''));
        $read = $reviewed[$column['source']] ?? $inFile;
        $read = is_scalar($read) ? trim((string) $read) : $inFile;
        if ($read === $inFile || $read === ReviewFixes::EMPTY) {
            return $this->plainCell($inFile);
        }

        return ['note' => $this->inFileNote($inFile, $read)] + $this->plainCell($read);
    }

    /**
     * A to-do or milestone value as Leantime will save it, with the file's value as a note when
     * they differ.
     *
     * @param  array{source: string, field: string, name: string}  $column
     * @param  array<string, mixed>  $raw  The row as in the file.
     * @param  array<string, mixed>  $reviewed  The row as the review read it.
     * @return array{value: string, note: ?string, problems: array<int, string>, muted: bool, userId: ?int}
     */
    private function resolvedCell(array $column, array $raw, array $reviewed, bool $isUpdate): array
    {
        $inFile = trim((string) ($raw[$column['source']] ?? ''));
        $read = trim((string) ($reviewed[$column['source']] ?? ''));
        $cell = $this->plainCell($inFile);

        // Skipped on a row that updates a to-do: the to-do keeps its own value.
        if ($isUpdate && in_array($column['source'], Connector::skippedColumns($reviewed), true)) {
            return ['value' => $this->language->__('text.import_value_keeps'), 'muted' => true] + ($inFile !== '' ? ['note' => sprintf($this->language->__('text.import_note_in_file'), $inFile)] : []) + $cell;
        }

        switch ($column['field']) {
            case 'id':
                return $inFile !== ''
                    ? ['value' => sprintf($this->language->__('text.import_value_update'), $inFile)] + $cell
                    : ['value' => $this->language->__('text.import_value_new'), 'muted' => true] + $cell;

            case 'editorId':
                $userId = (int) ($reviewed['editorId'] ?? 0);
                if ($userId > 0) {
                    $name = $this->personName($userId);

                    return ['value' => $name, 'userId' => $userId, 'note' => $this->inFileNote($inFile, $name)] + $cell;
                }
                if ($read === ReviewFixes::EMPTY) {
                    $unassigned = $this->language->__('text.import_value_unassigned');

                    return ['value' => $unassigned, 'muted' => true, 'note' => $this->inFileNote($inFile, $unassigned)] + $cell;
                }
                if ($inFile === '') {
                    return ['value' => $this->language->__($isUpdate ? 'text.import_value_keeps' : 'text.import_value_unassigned'), 'muted' => true] + $cell;
                }

                return $cell;

            case 'projectName':
                $projectId = (int) ($reviewed['projectId'] ?? 0);
                if ($projectId < 0) {
                    return ['value' => (string) ($reviewed[Connector::NEW_PROJECT_NAME] ?? $inFile), 'note' => $this->language->__('text.import_note_project_new')] + $cell;
                }
                if ($projectId <= 0) {
                    return $inFile === '' && $isUpdate
                        ? ['value' => $this->language->__('text.import_value_keeps'), 'muted' => true] + $cell
                        : $cell;
                }
                $name = $this->projectName($projectId);

                return ['value' => $name, 'note' => $inFile === '' ? $this->language->__('text.import_note_project_chosen') : $this->inFileNote($inFile, $name)] + $cell;

            case 'priority':
                if ($read === '') {
                    return $cell;
                }
                $label = (string) ($this->ticketService->getPriorityLabels()[$read] ?? $read);

                return ['value' => $label, 'note' => $this->inFileNote($inFile, $label)] + $cell;

            case 'status':
                if ($inFile === '') {
                    return $cell;
                }
                // An update that names no project reads its status in the project its to-do is in.
                $projectId = (int) ($reviewed['projectId'] ?? $reviewed[Connector::STORED_PROJECT] ?? 0);
                $statusId = $reviewed['status'] ?? null;
                if ($statusId !== null && $projectId !== 0) {
                    $label = (string) ($this->statusLabels($projectId)[$statusId]['name'] ?? $inFile);

                    return ['value' => $this->language->__($label), 'note' => $this->inFileNote($inFile, $this->language->__($label))] + $cell;
                }
                // A status the import adds to the project (chosen on the check step).
                $newStatus = Connector::newStatus((string) ($reviewed[Connector::NEW_STATUS_CHOSEN] ?? ''));
                if ($newStatus !== null) {
                    return ['value' => $newStatus['name'], 'note' => $this->language->__('text.import_note_status_new')] + $cell;
                }

                return ['note' => $this->language->__($isUpdate ? 'text.import_note_status_kept' : 'text.import_note_status_start'), 'muted' => true] + $cell;

            case 'type':
                $type = strtolower($read);

                // Empty: a new to-do is a task, an update keeps its type (see Connector::importTickets()).
                if ($type === '' && $isUpdate) {
                    return ['value' => $this->language->__('text.import_value_keeps'), 'muted' => true] + $cell;
                }

                return $type === ''
                    ? ['value' => ucfirst('task'), 'note' => $this->language->__('text.import_note_type_default'), 'muted' => true] + $cell
                    : ['value' => ucfirst($type), 'note' => $this->inFileNote($inFile, ucfirst($type))] + $cell;

            case 'planHours':
            case 'hourRemaining':
                if ($read === '') {
                    return $cell;
                }
                $hours = sprintf($this->language->__('text.import_value_hours'), $read);

                return ['value' => $hours, 'note' => $this->inFileNote($inFile, $read)] + $cell;

            case 'date':
                if ($read === '') {
                    return $cell;
                }
                try {
                    $created = (new ImportDates)->parse($read);
                } catch (\Exception) {
                    return $cell;
                }
                // Shown as it is saved (see Tickets::createdOn()): an update keeps its own creation
                // date, and a new one can't be created in the future or before 1970 (UTC), so it
                // gets today's.
                if ($isUpdate) {
                    return ['value' => $this->language->__('text.import_value_keeps'), 'note' => sprintf($this->language->__('text.import_note_in_file'), $inFile), 'muted' => true] + $cell;
                }
                if ($created->greaterThan(dtHelper()->userNow())) {
                    return ['value' => dtHelper()->userNow()->formatDateForUser(), 'note' => sprintf($this->language->__('text.import_note_created_future'), $inFile)] + $cell;
                }
                if ($created->formatDateTimeForDb() < '1970-01-01 00:00:00') {
                    return ['value' => dtHelper()->userNow()->formatDateForUser(), 'note' => sprintf($this->language->__('text.import_note_created_before_1970'), $inFile)] + $cell;
                }

                $shown = $created->formatDateForUser();

                return ['value' => $shown, 'note' => $this->inFileNote($inFile, $shown)] + $cell;

            case 'dateToFinish':
            case 'editFrom':
            case 'editTo':
                if ($read === '') {
                    // An update's empty date cell keeps the to-do's date.
                    return $isUpdate ? ['value' => $this->language->__('text.import_value_keeps'), 'muted' => true] + $cell : $cell;
                }
                try {
                    $date = (new ImportDates)->parse($read);
                } catch (\Exception) {
                    return $cell;
                }
                // Due and created dates are days; work start and end keep a time when the file has one.
                $hasTime = in_array($column['field'], ['editFrom', 'editTo'], true) && preg_match('/\d{1,2}:\d{2}|\d{8}T\d{4}/i', $read) === 1;
                $shown = $date->formatDateForUser().($hasTime ? ' '.$date->formatTimeForUser() : '');

                return ['value' => $shown, 'note' => $this->inFileNote($inFile, $shown)] + $cell;

            case 'description':
                return ['value' => \Illuminate\Support\Str::limit(trim(strip_tags($inFile)), 80)] + $cell;
        }

        return $cell;
    }

    /**
     * Columns for the values a to-do or milestone gets although the file has no column for them:
     * the project (when one was chosen), the assignee, and a to-do's status and type.
     *
     * @param  array<int, array{source: string, field: string, name: string, notInFile: ?string}>  $columns  The file's columns.
     * @param  array<string, array<string, mixed>>  $leantimeFields  The entity's fields (names).
     * @return array<int, array{source: string, field: string, name: string, notInFile: string}>
     */
    private function notInFileColumns(string $entity, array $columns, array $leantimeFields): array
    {
        $fields = ['projectName' => 'text.import_column_default_project', 'editorId' => 'text.import_column_default_assignee'];
        if ($entity === 'tickets') {
            $fields += ['status' => 'text.import_column_default_status', 'type' => 'text.import_column_default_type'];
        }

        $added = [];
        foreach ($fields as $field => $note) {
            if ($this->sourceOf($columns, $field) === null) {
                $added[] = [
                    'source' => '',
                    'field' => $field,
                    'name' => (string) ($leantimeFields[$field]['name'] ?? $field),
                    'notInFile' => $this->language->__($note),
                ];
            }
        }

        return $added;
    }

    /**
     * The value of a column the file doesn't have: what a new row gets, or that an update keeps its own.
     *
     * @param  array{source: string, field: string, name: string, notInFile: ?string}  $column
     * @param  array<string, mixed>  $reviewed  The row as the review read it.
     * @return array{value: string, note: ?string, problems: array<int, string>, muted: bool, userId: ?int}
     */
    private function notInFileCell(array $column, array $reviewed, bool $isUpdate): array
    {
        $cell = ['muted' => true] + $this->plainCell('');
        $projectId = (int) ($reviewed['projectId'] ?? 0);

        switch ($column['field']) {
            case 'projectName':
                return $projectId > 0
                    ? ['value' => $this->projectName($projectId)] + $cell
                    : ['value' => $this->language->__('text.import_value_keeps')] + $cell;

            case 'editorId':
                $userId = (int) ($reviewed['editorId'] ?? 0);

                return $userId > 0
                    ? ['value' => $this->personName($userId), 'userId' => $userId, 'muted' => false] + $cell
                    : ['value' => $this->language->__('text.import_value_keeps')] + $cell;
        }

        if ($isUpdate) {
            return ['value' => $this->language->__('text.import_value_keeps')] + $cell;
        }

        return match ($column['field']) {
            'status' => ['value' => $projectId !== 0 ? $this->startingStatus($projectId) : ''] + $cell,
            'type' => ['value' => ucfirst('task')] + $cell,
            default => $cell,
        };
    }

    /**
     * The name of the status new work starts in: the project's first NEW status, else status 3
     * (as the ticket service picks it).
     */
    private function startingStatus(int $projectId): string
    {
        $labels = $this->statusLabels($projectId);
        foreach ($labels as $config) {
            if (($config['statusType'] ?? '') === 'NEW') {
                return $this->language->__((string) ($config['name'] ?? ''));
            }
        }

        return $this->language->__((string) ($labels[3]['name'] ?? ''));
    }

    /**
     * "… in your file" when the file's value differs from the one shown, "Empty in your file" when
     * the value was filled in on the check step, else null.
     */
    private function inFileNote(string $inFile, string $shown): ?string
    {
        // Filled in on the check step although the file has nothing there.
        if ($inFile === '') {
            return $shown !== '' ? $this->language->__('text.import_note_was_empty') : null;
        }
        if (strcasecmp($inFile, $shown) === 0) {
            return null;
        }

        return sprintf($this->language->__('text.import_note_in_file'), $inFile);
    }

    /**
     * The column matched to a field, or null.
     *
     * @param  array<int, array{source: string, field: string, name: string}>  $columns
     */
    private function sourceOf(array $columns, string $field): ?string
    {
        foreach ($columns as $column) {
            if ($column['field'] === $field) {
                return $column['source'];
            }
        }

        return null;
    }

    /**
     * A person's full name (the import preview names people with it too).
     */
    public function personName(int $userId): string
    {
        if ($this->names === null) {
            $this->names = [];
            foreach ((array) $this->userService->getAll() as $user) {
                $this->names[(int) $user['id']] = trim(($user['firstname'] ?? '').' '.($user['lastname'] ?? ''));
            }
        }

        return $this->names[$userId] ?? (string) $userId;
    }

    /**
     * A project's name.
     */
    private function projectName(int $projectId): string
    {
        if (! isset($this->projectNames[$projectId])) {
            $project = $this->projectService->getProject($projectId);
            $this->projectNames[$projectId] = is_array($project) ? (string) $project['name'] : (string) $projectId;
        }

        return $this->projectNames[$projectId];
    }

    /**
     * The status labels of a project.
     *
     * @return array<int|string, mixed>
     */
    private function statusLabels(int $projectId): array
    {
        // A project the import creates (a stand-in id below 0) starts with the default statuses.
        return $this->statusLabels[$projectId] ??= $projectId < 0 ? $this->ticketService->getDefaultStatusLabels() : $this->ticketService->getStatusLabels($projectId);
    }
}

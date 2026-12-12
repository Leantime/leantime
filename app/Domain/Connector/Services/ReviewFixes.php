<?php

namespace Leantime\Domain\Connector\Services;

use Leantime\Core\Language;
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
        'notification.import_row_project_empty' => 'project',
        'notification.import_row_invalid_priority' => 'priority',
        'notification.import_row_invalid_type' => 'type',
        'notification.import_row_invalid_effort' => 'effort',
        Connector::UNKNOWN_STATUS => 'status',
    ];

    /** Entities whose empty Assigned To and Due Date cells can be filled in for all rows. */
    private const FILLABLE_ENTITIES = ['tickets', 'milestones'];

    /** @var array<string, array<string, string>> Options per kind: value to save => label. */
    private array $options = [];

    public function __construct(
        private Users $userService,
        private Projects $projectService,
        private Tickets $ticketService,
        private Language $language,
    ) {}

    /**
     * The choices sent from the check step, without the one being undone. Choices already made
     * come as fixes[…]; choices made now come as choose[…] and replace a made choice for the same
     * file value. A choice left at "Choose…" changes nothing, so the made choice stays.
     *
     * @param  array<string, mixed>  $params  The posted form: fixes[hash][column|from|to], choose[hash][column|from|to], undoFix.
     * @return array<string, array{column: string, from: string, to: string}> Keyed by fixKey().
     */
    public function fromRequest(array $params): array
    {
        $fixes = [];
        foreach (['fixes', 'choose'] as $group) {
            foreach ((array) ($params[$group] ?? []) as $fix) {
                if (! is_array($fix) || ! isset($fix['column'], $fix['to']) || ! is_string($fix['column']) || ! is_string($fix['to'])) {
                    continue;
                }
                $to = trim($fix['to']);
                if ($to === '') {
                    continue;
                }
                $from = trim((string) ($fix['from'] ?? ''));
                $fixes[self::fixKey($fix['column'], $from)] = ['column' => $fix['column'], 'from' => $from, 'to' => $to];
            }
        }

        unset($fixes[(string) ($params['undoFix'] ?? '')]);

        return $fixes;
    }

    /**
     * The rows with the choices applied: each cell whose value in the file is a choice's "from"
     * gets its "to". Choices are matched against the file's values, not against values another
     * choice wrote, so they can't overwrite each other and their order doesn't matter.
     *
     * "Leave unassigned" stays in the cell as EMPTY, so the review can clear the assignee of a
     * row that updates a to-do (an empty cell there keeps the current assignee).
     *
     * @param  array<int|string, array<string, mixed>>  $values  The rows as in the file.
     * @param  array<string, array{column: string, from: string, to: string}>  $fixes
     * @return array<int|string, array<string, mixed>>
     */
    public function apply(array $values, array $fixes): array
    {
        // Column => file value => new value: one lookup per cell instead of a pass per choice.
        $byColumn = [];
        foreach ($fixes as $fix) {
            // Leaving empty cells empty changes nothing.
            if ($fix['from'] === '' && $fix['to'] === self::EMPTY) {
                continue;
            }
            $byColumn[$fix['column']][$fix['from']] = $fix['to'];
        }
        if ($byColumn === []) {
            return $values;
        }

        foreach ($values as &$row) {
            foreach ($byColumn as $column => $toOf) {
                if (! array_key_exists($column, $row)) {
                    continue;
                }
                // The file's value: each cell is read once, so one choice can't overwrite another's.
                $inFile = trim((string) $row[$column]);
                if (array_key_exists($inFile, $toOf)) {
                    $row[$column] = $toOf[$inFile];
                }
            }
        }
        unset($row);

        return $values;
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
     * @param  array<string, array{column: string, from: string, to: string}>  $applied  Choices already made.
     * @param  array<string, array<string, mixed>>  $leantimeFields  The entity's fields (names).
     * @return array{open: array<int, array{key: string, column: string, from: string, label: string, rows: int, kind: string, options: array<string, string>, chosen: ?string}>, applied: array<int, array{key: string, column: string, from: string, to: string, label: string, toLabel: string, replaced: bool}>}
     */
    public function choices(string $entity, array $fields, array $rawValues, array $fixable, array $applied, array $leantimeFields): array
    {
        $open = [];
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
                $kind = self::KIND_OF_PROBLEM[$problem] ?? null;
                // A person choice only for the assignee column (an idea's author is fixed in the file).
                if ($kind === null || ($kind === 'person' && ($fieldOf[$column] ?? '') !== 'editorId')) {
                    continue;
                }
                foreach ($byValue as $value => $rows) {
                    // A choice is about the value in the file. When an earlier choice put this value
                    // there (Ben, who isn't on the team, for "Zed Nobody"), the new choice replaces it.
                    foreach (array_unique($rows) as $rowNumber) {
                        $from = isset($rawByRow[$rowNumber]) ? trim((string) ($rawByRow[$rowNumber][$column] ?? '')) : (string) $value;
                        $key = self::fixKey($column, $from);
                        $open[$key] ??= $this->choice($key, $column, $from, $kind, 0, $leantimeFields[$fieldOf[$column] ?? '']['name'] ?? $column);
                        $open[$key]['rows']++;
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
                $empty = count(array_filter($rawValues, fn (array $row) => trim((string) ($row[$column] ?? '')) === ''));
                if ($empty > 0 && ! isset($open[$key]) && ! isset($applied[$key])) {
                    $open[$key] = $this->choice($key, $column, '', $kind, $empty, $leantimeFields[$field]['name'] ?? $column);
                }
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
            $toLabel = $fix['to'] === self::EMPTY
                ? $this->language->__('label.import_fix_unassigned')
                : ($this->options($kind)[$fix['to']] ?? $fix['to']);
            $appliedList[] = $fix + [
                'key' => $key,
                // Being chosen again above, because what was chosen has a problem.
                'replaced' => isset($open[$key]),
                'label' => $this->label($fix['from'], $leantimeFields[$field]['name'] ?? $fix['column']),
                'toLabel' => $toLabel,
            ];
            if (isset($open[$key])) {
                $open[$key]['chosen'] = $toLabel;
            }
        }

        return ['open' => array_values($open), 'applied' => $appliedList];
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
     * @return array{key: string, column: string, from: string, label: string, rows: int, kind: string, options: array<string, string>, chosen: ?string}
     */
    private function choice(string $key, string $column, string $from, string $kind, int $rows, string $fieldName): array
    {
        $options = $kind === 'date' ? [] : $this->options($kind);
        if ($kind === 'person' && $from !== '') {
            // Leaving the rows unassigned is a choice too (empty cells already are).
            $options = [self::EMPTY => $this->language->__('label.import_fix_unassigned')] + $options;
        }

        return [
            'key' => $key,
            'column' => $column,
            'from' => $from,
            'label' => $this->label($from, $fieldName),
            'rows' => $rows,
            'kind' => $kind,
            'options' => $options,
            // What was chosen before, when this choice replaces it.
            'chosen' => null,
        ];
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
                // The email address finds the person again when the rows are reviewed.
                foreach ((array) $this->userService->getAll(true) as $user) {
                    if (! empty($user['username'])) {
                        $name = trim(($user['firstname'] ?? '').' '.($user['lastname'] ?? ''));
                        // Without a name, the email address, so no option is blank.
                        $options[(string) $user['username']] = $name !== '' ? $name : (string) $user['username'];
                    }
                }
                asort($options, SORT_NATURAL | SORT_FLAG_CASE);
                break;
            case 'project':
                foreach ((array) $this->projectService->getAllProjects() as $project) {
                    $options[(string) $project['name']] = (string) $project['name'];
                }
                uksort($options, 'strnatcasecmp');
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
                // A kind of status: each row gets its own project's status of that kind.
                foreach (['new', 'inprogress', 'done'] as $kind) {
                    $options['kind:'.$kind] = $this->language->__('label.import_status_kind_'.$kind);
                }
                break;
        }

        return $this->options[$kind] = $options;
    }
}

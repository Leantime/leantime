<?php

namespace Leantime\Domain\Connector\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Language;
use Leantime\Domain\Connector\Permissions\ConnectorPermissions;
use Leantime\Domain\Connector\Services\Connector;
use Leantime\Domain\Connector\Services\ImportReview;
use Leantime\Domain\Connector\Services\Integrations;
use Leantime\Domain\Connector\Services\ReviewFixes;
use Leantime\Domain\CsvImport\Exceptions\ImportFileException;
use Leantime\Domain\CsvImport\Services\FileReader;
use Leantime\Domain\CsvImport\Services\Presets;

/**
 * What the MCP import tools share: reading the file the assistant passes (CSV text or rows),
 * the matching and choices it sends, and the review the import page shows, as data.
 *
 * The tools run the same review as the import page (ImportReview): the same recognition of
 * other tools' exports, value translations, problems, choices and memory of earlier imports.
 */
trait ImportToolSupport
{
    /** Most characters of CSV text one call may pass. */
    private const MAX_CSV_LENGTH = 5_000_000;

    /** Most rows one call may pass. */
    private const MAX_ROWS = 5000;

    public function __construct(
        private ImportReview $importReview,
        private Integrations $integrations,
        private Presets $presets,
        private ReviewFixes $reviewFixes,
        private FileReader $fileReader,
        private PermissionService $permissionService,
        private Language $language,
    ) {}

    /**
     * The input both tools take.
     *
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    private function importSchema(JsonSchema $schema): array
    {
        return [
            'csv' => $schema->string()
                ->description('The file as CSV text: the export from the other tool, with its heading row (commas, semicolons or tabs). Pass this or rows.'),
            'rows' => $schema->array()->items($schema->object())
                ->description('Instead of csv: the rows as objects, one per row, keyed by column heading.'),
            'entity' => $schema->string()
                ->enum(['tickets', 'milestones', 'projects', 'users', 'ideas', 'goals'])
                ->description('What each row becomes: tickets (to-dos, the default), milestones, projects, users, ideas or goals.'),
            'projectId' => $schema->integer()
                ->description('The project for to-dos or milestones whose row names no project.'),
            'match' => $schema->object()
                ->description('Changes to the suggested matches previewImport shows: column heading => Leantime field key from availableFields. "keepInDescription" keeps a column at the end of the description; "" leaves a column out. Columns not named keep their suggested match.'),
            'choices' => $schema->array()->items($schema->object())
                ->description('Values to change for every row that has them: [{column, from, to}], e.g. {"column": "Priority", "from": "Urgent", "to": "1"}. Take "to" from the options of choicesNeeded. from "" means empty cells; to "__empty__" leaves them empty (unassigned). The translations in choicesApplied stay unless a choice changes them; to "" undoes one.'),
            'importedBefore' => $schema->string()
                ->enum(['update', 'new'])
                ->description('For rows a former import of the same tool\'s file made to-dos or milestones from: "update" those, or add them again as "new" (the earlier ones stay). Required when previewImport lists importedBefore.'),
            'epics' => $schema->string()
                ->enum(['milestones', 'todos'])
                ->description('What Jira epics become: "milestones" (the issues whose parent is the epic go into it) or "todos". Required when previewImport lists structure.epics.'),
            'newSprints' => $schema->string()
                ->enum(['create', 'leave'])
                ->description('For sprint names the projects don\'t have yet: "create" them (dates from their to-dos) or "leave" their to-dos out of sprints. Required when previewImport lists structure.newSprints.'),
        ];
    }

    /**
     * Reads the input and reviews it.
     *
     * @param  array<string, mixed>  $arguments  The tool's arguments.
     * @return array<string, mixed>|string The review (see ImportReview::review()) plus "matches", or an error for the assistant.
     */
    private function reviewInput(array $arguments): array|string
    {
        if (! $this->permissionService->currentUserCan(ConnectorPermissions::MANAGE, forceGlobal: true)) {
            return 'Only administrators and owners can import. Ask one of them to run the import.';
        }

        $entity = (string) ($arguments['entity'] ?? 'tickets');
        if (! isset($this->integrations->getAvailableEntities()[$entity])) {
            return 'Unknown entity "'.$entity.'". Use tickets, milestones, projects, users, ideas or goals.';
        }

        $values = $this->readRows($arguments);
        if (is_string($values)) {
            return $values;
        }

        $headings = array_values(array_diff(array_map('strval', array_keys((array) (reset($values) ?: []))), [Connector::ROW_KEY]));
        $entityFields = $this->integrations->getEntityFields($entity);
        $preset = $this->importReview->recognise($values, $entity);

        // The suggestions the import page shows after "Match the columns for me", with the
        // person's own matches over them ("" leaves a column out).
        $matches = $this->presets->suggest($headings, $entityFields, $preset, $entity);
        foreach (is_array($arguments['match'] ?? null) ? $arguments['match'] : [] as $heading => $field) {
            $field = trim((string) $field);
            if (! in_array((string) $heading, $headings, true)) {
                return 'The file has no column "'.$heading.'". Its columns: '.implode(', ', $headings).'.';
            }
            if ($field !== '' && ! isset($entityFields[$field]) && $field !== Connector::KEEP_IN_DESCRIPTION) {
                return 'Unknown field "'.$field.'" for column "'.$heading.'". Use a key of availableFields.';
            }
            unset($matches[(string) $heading]);
            if ($field !== '') {
                $matches[(string) $heading] = $field;
            }
        }
        $fields = [];
        foreach ($headings as $heading) {
            if (isset($matches[$heading])) {
                $fields[] = ['sourceField' => $heading, 'leantimeField' => $matches[$heading]];
            }
        }

        // The recognised tool's value translations, with the person's choices over them (a choice
        // with an empty "to" undoes a translation).
        $fixes = $this->importReview->presetChoices($preset, $fields, $values);
        foreach (is_array($arguments['choices'] ?? null) ? $arguments['choices'] : [] as $choice) {
            if (! is_array($choice) || ! isset($choice['column']) || ! is_string($choice['column'])) {
                continue;
            }
            $from = trim((string) ($choice['from'] ?? ''));
            $key = ReviewFixes::fixKey($choice['column'], $from);
            unset($fixes[$key]);
            $to = trim((string) ($choice['to'] ?? ''));
            if ($to !== '') {
                $fixes[$key] = ['column' => $choice['column'], 'from' => $from, 'to' => $to];
            }
        }

        $projectId = is_numeric($arguments['projectId'] ?? null) ? (int) $arguments['projectId'] : null;
        $review = $this->importReview->review($values, $fields, $entity, $projectId, $fixes, (string) ($arguments['importedBefore'] ?? ''), [
            'epics' => (string) ($arguments['epics'] ?? ''),
            'newSprints' => (string) ($arguments['newSprints'] ?? ''),
        ]);

        return $review + ['matches' => $matches, 'headings' => $headings, 'entityFields' => $entityFields];
    }

    /**
     * The rows from csv text or from rows, with each row's spreadsheet row number.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<int, array<string, mixed>>|string The rows, or an error for the assistant.
     */
    private function readRows(array $arguments): array|string
    {
        $csv = $arguments['csv'] ?? null;
        if (is_string($csv) && trim($csv) !== '') {
            if (strlen($csv) > self::MAX_CSV_LENGTH) {
                return 'The CSV text is too long for one call. Split it into parts of at most '.number_format(self::MAX_ROWS).' rows.';
            }

            // Read like an uploaded file: separators, encodings, the heading row, repeated headings.
            $path = tempnam(sys_get_temp_dir(), 'lt-import-');
            if ($path === false) {
                return 'The CSV text could not be read.';
            }
            try {
                file_put_contents($path, $csv);
                $table = $this->fileReader->read($path);
            } catch (ImportFileException $e) {
                return $e->getMessage();
            } finally {
                @unlink($path);
            }
            $rows = $table->rows;
        } elseif (is_array($arguments['rows'] ?? null) && $arguments['rows'] !== []) {
            $rows = [];
            foreach (array_values($arguments['rows']) as $index => $row) {
                if (! is_array($row)) {
                    return 'Row '.($index + 1).' is not an object of column heading => value.';
                }
                $rows[] = array_map(fn ($value) => is_scalar($value) ? (string) $value : '', $row) + [Connector::ROW_KEY => (string) ($index + 2)];
            }
        } else {
            return 'Pass the file as csv (CSV text) or as rows.';
        }

        if (count($rows) > self::MAX_ROWS) {
            return 'The file has '.number_format(count($rows)).' rows; one call takes at most '.number_format(self::MAX_ROWS).'. Import it in parts.';
        }

        return array_values($rows);
    }

    /**
     * Epics, sub-tasks and new sprints, for the assistant: what was found and what was chosen.
     *
     * @param  array<string, mixed>  $structure  ImportReview's structure.
     * @return array<string, mixed>|null Null when the file has none of them.
     */
    private function structureData(array $structure): ?array
    {
        $epics = (int) ($structure['epics'] ?? 0);
        $newSprints = (array) ($structure['newSprints'] ?? []);
        if ($epics === 0 && $newSprints === [] && (int) ($structure['subtasks'] ?? 0) === 0 && (int) ($structure['withoutParent'] ?? 0) === 0) {
            return null;
        }

        return [
            'epics' => $epics === 0 ? null : [
                'count' => $epics,
                'choice' => ($structure['epicChoice'] ?? '') !== '' ? $structure['epicChoice'] : 'not chosen yet: pass epics "milestones" or "todos"',
                'toDosInMilestones' => (int) ($structure['inMilestones'] ?? 0),
            ],
            'subtasks' => (int) ($structure['subtasks'] ?? 0),
            'subTasksWithoutParent' => (int) ($structure['withoutParent'] ?? 0),
            'newSprints' => $newSprints === [] ? null : [
                'sprints' => array_map(fn (array $sprint) => [
                    'name' => $sprint['name'], 'project' => $sprint['project'], 'toDos' => $sprint['rows'], 'start' => $sprint['start'], 'end' => $sprint['end'],
                ], $newSprints),
                'choice' => ($structure['sprintChoice'] ?? '') !== '' ? $structure['sprintChoice'] : 'not chosen yet: pass newSprints "create" or "leave"',
            ],
        ];
    }

    /**
     * The review as data for the assistant: what was recognised and matched, what was changed,
     * what needs a choice, and whether it can be imported.
     *
     * @param  array<string, mixed>  $review  What reviewInput() returned.
     * @return array<string, mixed>
     */
    private function previewData(array $review): array
    {
        $table = $review['table'];
        $examples = [];
        foreach ($review['values'] as $row) {
            foreach ($review['headings'] as $heading) {
                if (($examples[$heading] ?? '') === '' && trim((string) ($row[$heading] ?? '')) !== '') {
                    $examples[$heading] = trim((string) $row[$heading]);
                }
            }
        }

        $columns = [];
        $empty = [];
        foreach ($review['headings'] as $heading) {
            $field = $review['matches'][$heading] ?? null;
            if (($examples[$heading] ?? '') === '' && $field === null) {
                $empty[] = $heading;

                continue;
            }
            $columns[] = [
                'heading' => $heading,
                'matchedTo' => $field,
                'fieldName' => $field === Connector::KEEP_IN_DESCRIPTION ? $this->language->__('label.import_keep_in_description') : ($field !== null ? (string) ($review['entityFields'][$field]['name'] ?? $field) : null),
                'firstValue' => mb_substr($examples[$heading] ?? '', 0, 80),
            ];
        }

        $available = [];
        foreach ($review['entityFields'] as $key => $field) {
            $available[$key] = (string) ($field['name'] ?? $key);
        }
        if (in_array($review['entity'], ['tickets', 'milestones'], true)) {
            $available[Connector::KEEP_IN_DESCRIPTION] = $this->language->__('label.import_keep_in_description');
        }

        $cells = [];
        foreach ($review['problems']['cells'] as $row => $byColumn) {
            foreach ($byColumn as $column => $messages) {
                $cells[] = ['row' => (int) $row, 'column' => (string) $column, 'problems' => array_values($messages)];
            }
        }

        $counts = $table['counts'] ?? [];

        return [
            'recognised' => $review['preset']['name'] ?? null,
            'entity' => $review['entity'],
            'rows' => (int) ($table['total'] ?? 0),
            'new' => (int) ($counts['new'] ?? 0),
            'updates' => (int) ($counts['updates'] ?? 0),
            'projects' => array_values($table['projects'] ?? []),
            'columns' => $columns,
            'emptyColumns' => $empty,
            'availableFields' => $available,
            'choicesApplied' => array_map(fn (array $fix) => [
                'column' => $fix['column'], 'from' => $fix['from'], 'to' => $fix['to'], 'means' => $fix['label'].': '.$fix['toLabel'],
            ], $review['fixChoices']['applied']),
            'choicesNeeded' => array_map(fn (array $choice) => [
                'column' => $choice['column'], 'from' => $choice['from'], 'about' => $choice['label'], 'rows' => $choice['rows'],
                'options' => $choice['kind'] === 'date' ? 'a date (YYYY-MM-DD)' : $choice['options'],
            ], $review['fixChoices']['open']),
            'importedBefore' => $review['importedBefore'] === [] ? null : [
                'keys' => array_keys($review['importedBefore']),
                'milestones' => $review['importedBeforeMilestones'] ?? 0,
                'choice' => $review['beforeChoice'] !== '' ? $review['beforeChoice'] : 'not chosen yet: pass importedBefore "update" or "new"',
            ],
            'structure' => $this->structureData($review['structure'] ?? []),
            'problems' => ['file' => array_values($review['problems']['general']), 'cells' => $cells],
            'readyToImport' => $review['flags'] === [],
        ];
    }
}

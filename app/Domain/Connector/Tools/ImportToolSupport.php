<?php

namespace Leantime\Domain\Connector\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Response;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Core\Exceptions\Contracts\LeantimeExceptionInterface;
use Leantime\Core\Language;
use Leantime\Core\Support\LLMStringSanitizer;
use Leantime\Domain\Connector\Services\Connector;
use Leantime\Domain\Connector\Services\ImportReview;
use Leantime\Domain\CsvImport\Exceptions\ImportFileException;
use Leantime\Domain\CsvImport\Services\FileReader;

/**
 * What the MCP import tools share: reading the file the assistant passes (CSV text or rows) into
 * the arguments of ImportReview::reviewRows() and importRows(), and wording the review for it.
 *
 * The review itself, the permission check, the suggested matches and the recognised tool's
 * translations are the service's (ImportReview), the same for the tools and for JSON-RPC.
 */
trait ImportToolSupport
{
    /** Most characters of CSV text one call may pass. */
    private const MAX_CSV_LENGTH = 5_000_000;

    public function __construct(
        private ImportReview $importReview,
        private FileReader $fileReader,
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
                ->description('The project for to-dos or milestones whose row names no project. Rows with a project (a Project column, or a Trello board\'s name) go into the project of that name, or the person chooses one.'),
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
            'lists' => $schema->string()
                ->enum(['statuses', 'milestones'])
                ->description('What a Trello board\'s lists are: "statuses" (steps the work moves through; each card gets its list as status) or "milestones" (groups of work; each list becomes a milestone with its cards inside, done when the card\'s due date is marked complete). Required when previewImport lists structure.lists without a choice.'),
            'newSprints' => $schema->string()
                ->enum(['create', 'leave'])
                ->description('For sprint names the projects don\'t have yet: "create" them (dates from their to-dos) or "leave" their to-dos out of sprints. Required when previewImport lists structure.newSprints.'),
            'completed' => $schema->string()
                ->enum(['done', 'keep'])
                ->description('For rows the other tool marks completed (Asana\'s Completed At, listed in structure.completed): "done" (the default) gives them the project\'s done status, "keep" keeps their status from the file.'),
        ];
    }

    /**
     * The tool's arguments as the arguments of ImportReview::reviewRows() and importRows().
     *
     * @param  array<string, mixed>  $arguments  The tool's arguments.
     * @return array<string, mixed>|string The named arguments, or an error for the assistant.
     */
    private function importArguments(array $arguments): array|string
    {
        $csv = $arguments['csv'] ?? null;
        if (is_string($csv) && trim($csv) !== '') {
            if (strlen($csv) > self::MAX_CSV_LENGTH) {
                return 'The CSV text is too long for one call. Split it into parts of at most '.number_format(ImportReview::MAX_ROWS).' rows.';
            }

            // Read like an uploaded file: separators, encodings, the heading row, repeated headings.
            try {
                $rows = array_values($this->fileReader->readText($csv)->rows);
            } catch (ImportFileException $e) {
                return $e->getMessage();
            }
        } elseif (is_array($arguments['rows'] ?? null) && $arguments['rows'] !== []) {
            $rows = $arguments['rows'];
        } else {
            return 'Pass the file as csv (CSV text) or as rows.';
        }

        return [
            'rows' => $rows,
            'entity' => (string) ($arguments['entity'] ?? 'tickets'),
            'matches' => is_array($arguments['match'] ?? null) ? $arguments['match'] : [],
            'choices' => is_array($arguments['choices'] ?? null) ? $arguments['choices'] : [],
            'projectId' => is_numeric($arguments['projectId'] ?? null) ? (int) $arguments['projectId'] : null,
            'importedBefore' => (string) ($arguments['importedBefore'] ?? ''),
            'epics' => (string) ($arguments['epics'] ?? ''),
            'newSprints' => (string) ($arguments['newSprints'] ?? ''),
            'completed' => (string) ($arguments['completed'] ?? ''),
            'lists' => (string) ($arguments['lists'] ?? ''),
        ];
    }

    /**
     * Runs a tool's call to the import service, with a refusal worded for the assistant.
     *
     * @param  callable(): Response  $call
     */
    private function answer(callable $call): Response
    {
        try {
            return $call();
        } catch (AuthorizationException) {
            return Response::error('Only administrators and owners can import. Ask one of them to run the import.');
        } catch (LeantimeExceptionInterface $e) {
            return Response::error($e->getClientMessage());
        }
    }

    /**
     * Epics, lists, sub-tasks, new sprints, milestone names not linked and completed rows, for the assistant: what was found and what was chosen.
     *
     * @param  array<string, mixed>  $structure  ImportReview's structure.
     * @return array<string, mixed>|null Null when the file has none of them.
     */
    private function structureData(array $structure): ?array
    {
        $epics = (int) ($structure['epics'] ?? 0);
        $newSprints = (array) ($structure['newSprints'] ?? []);
        $lists = (array) ($structure['lists'] ?? []);
        $completed = (int) ($structure['completed'] ?? 0);
        $unlinked = (array) ($structure['unlinkedMilestones'] ?? []);
        if ($epics === 0 && $lists === [] && $newSprints === [] && $unlinked === [] && $completed === 0 && (int) ($structure['subtasks'] ?? 0) === 0 && (int) ($structure['withoutParent'] ?? 0) === 0) {
            return null;
        }

        return [
            'epics' => $epics === 0 ? null : [
                'count' => $epics,
                'choice' => ($structure['epicChoice'] ?? '') !== '' ? $structure['epicChoice'] : 'not chosen yet: pass epics "milestones" or "todos"',
                'toDosInMilestones' => (int) ($structure['inMilestones'] ?? 0),
            ],
            'lists' => $lists === [] ? null : [
                // Names from the file, for the assistant to read as data.
                'names' => array_map(fn ($name): string => LLMStringSanitizer::sanitizeForLLM($name, true), $lists),
                'choice' => ($structure['listChoice'] ?? '') !== '' ? $structure['listChoice'] : 'not chosen yet: ask the person whether the lists are steps of the work or groups of work, then pass lists "statuses" or "milestones"',
                'toDosInMilestones' => (int) ($structure['inLists'] ?? 0),
            ],
            'subtasks' => (int) ($structure['subtasks'] ?? 0),
            'subTasksWithoutParent' => (int) ($structure['withoutParent'] ?? 0),
            'newSprints' => $newSprints === [] ? null : [
                'sprints' => array_map(fn (array $sprint): array => [
                    'name' => $sprint['name'], 'project' => $sprint['project'], 'toDos' => $sprint['rows'], 'start' => $sprint['start'], 'end' => $sprint['end'],
                ], $newSprints),
                'choice' => ($structure['sprintChoice'] ?? '') !== '' ? $structure['sprintChoice'] : 'not chosen yet: pass newSprints "create" or "leave"',
            ],
            // Milestone names the project has no milestone for, or more than one: those to-dos aren't linked.
            'milestonesNotLinked' => $unlinked === [] ? null : array_map(fn (array $milestone): array => [
                'name' => LLMStringSanitizer::sanitizeForLLM($milestone['name'], true),
                'project' => LLMStringSanitizer::sanitizeForLLM($milestone['project'], true),
                'toDos' => $milestone['rows'],
            ], $unlinked),
            // Done unless the assistant passes completed "keep".
            'completed' => $completed === 0 ? null : ['count' => $completed, 'choice' => (string) ($structure['completedChoice'] ?? 'done')],
        ];
    }

    /**
     * The review as data for the assistant: what was recognised and matched, what was changed,
     * what needs a choice, and whether it can be imported.
     *
     * @param  array<string, mixed>  $review  What ImportReview::reviewRows() returned.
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
            'choicesApplied' => array_map(fn (array $fix): array => [
                'column' => $fix['column'], 'from' => $fix['from'], 'to' => $fix['to'], 'means' => $fix['label'].': '.$fix['toLabel'],
            ], $review['fixChoices']['applied']),
            'choicesNeeded' => array_map(fn (array $choice): array => [
                'column' => $choice['column'], 'from' => $choice['from'], 'about' => $choice['label'], 'rows' => $choice['rows'],
                'options' => $choice['kind'] === 'date' ? 'a date (YYYY-MM-DD)' : $choice['options'],
                // Optional: filling empty cells. Every other choice needs an answer before importing.
                'optional' => ! empty($choice['optional']),
            ], $review['fixChoices']['open']),
            'importedBefore' => $review['importedBefore'] === [] ? null : [
                'keys' => array_keys($review['importedBefore']),
                'milestones' => $review['importedBeforeMilestones'] ?? 0,
                'choice' => $review['beforeChoice'] !== '' ? $review['beforeChoice'] : 'not chosen yet: pass importedBefore "update" or "new"',
            ],
            'structure' => $this->structureData($review['structure'] ?? []),
            'problems' => ['file' => array_values($review['problems']['general']), 'cells' => $cells],
            'readyToImport' => $review['flags'] === [] && ! ImportReview::needsAnswers($review),
        ];
    }
}

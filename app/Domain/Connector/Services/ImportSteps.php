<?php

namespace Leantime\Domain\Connector\Services;

use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Domain\Connector\Exceptions\ImportStepException;
use Leantime\Domain\Connector\Models\ImportResult;
use Leantime\Domain\Connector\Models\Integration as IntegrationModel;
use Leantime\Domain\Connector\Permissions\ConnectorPermissions;
use Leantime\Domain\CsvImport\Services\Presets;
use Leantime\Domain\Projects\Services\Projects;

/**
 * The steps of an import after the file is read: matching the columns, checking the rows and
 * importing them. Each step returns what its page shows, or throws an ImportStepException with
 * the message to show and the step to start again from.
 *
 * The upload and the entity live in the session, so another tab can change them while a page is
 * open. Every page sends back what it was built for (see importContext()), and a page built for
 * something else is refused instead of checking or importing the wrong rows.
 */
class ImportSteps
{
    /** A fingerprint no table has: a matching page whose headings and table differ is never checked. */
    private const STALE_TABLE = 'stale';

    /** Entities whose rows go into a project, so the matching step offers a project for all rows. */
    private const PROJECT_ENTITIES = ['tickets', 'milestones'];

    public function __construct(
        private readonly Integrations $integrationService,
        private readonly Connector $connectorService,
        private readonly Projects $projectService,
        private readonly ReviewFixes $reviewFixes,
        private readonly Presets $presets,
        private readonly ImportReview $importReview,
        private readonly ImportPreview $importPreview,
    ) {}

    /** The order the check step asks its questions in, by kind of value. */
    private const QUESTION_ORDER = ['project', 'person', 'status', 'type', 'priority', 'effort'];

    /** The views of the check step besides its questions. */
    private const CHECK_VIEWS = ['ready', 'customize'];

    /** The check step's question about a board's lists, asked before the questions about values. */
    private const LISTS_QUESTION = 'lists';

    /**
     * What the matching step shows: the file's columns with an example value each, the
     * Leantime fields they can go into, the tool the file comes from when Leantime knows it,
     * and the projects for rows that name none. Back from the check step, it shows the matching,
     * project and tool the person had there.
     *
     * @param  array<string, mixed>  $params  The posted form: the entity picked on the step before, or the check step's matching.
     * @param  object  $provider  The provider the file came from.
     * @param  IntegrationModel  $integration  The integration being set up.
     * @param  bool  $suggest  Whether the person asked to fill in the matching of a known tool.
     * @return array<string, mixed> Template variable => value.
     *
     * @throws ImportStepException When the file was replaced or no entity is picked.
     */
    #[RequiresPermission(ConnectorPermissions::MANAGE, global: true)]
    public function matchingStep(array $params, object $provider, IntegrationModel $integration, bool $suggest = false): array
    {
        // A file's record from before a newer upload would pair its headings with the newer
        // file's rows (and could change its entity): start from the newer file instead.
        $this->ensureCurrentUpload($provider, $integration);

        $entity = $this->integrationService->resolveImportEntity($params, $integration);
        if ($entity === null) {
            throw new ImportStepException('notification.import_entity_not_set', 'connect', $integration->id ? (int) $integration->id : null);
        }

        $providerFields = $this->integrationService->resolveProviderFields($integration, $provider);
        $headings = array_map(strval(...), $providerFields);
        $leantimeFields = $this->integrationService->getEntityFields($entity);

        // A file from a tool Leantime knows is said so; its matching is only filled in after one click.
        $preset = $this->presets->recognise($headings, $entity);
        // The columns that say how rows hang together (Jira's Parent key): used on the check step.
        $structureNames = array_merge(
            (array) ($preset['structure']['parent'] ?? []),
            (array) ($preset['structure']['parentId'] ?? []),
        );

        // Back from the check step, the page shows the matching, project and tool the person had
        // there instead of starting over. Only when that page was for this upload, entity and
        // table: after another tab changed them, its matching is for other rows or columns. And
        // only columns this file has and fields this entity has.
        $context = $this->importContext($provider, $entity, $providerFields);
        $samePage = true;
        foreach ($context as $name => $value) {
            $samePage = $samePage && isset($params[$name]) && (string) $params[$name] === $value;
        }
        // Null is a fresh matching; an empty one keeps "Don't import" on every column. "Don't import"
        // posts nothing, so the Back form says it comes from the check step.
        $restored = null;
        if (! $suggest && $samePage && ! empty($params['backToMatching'])) {
            $restored = [];
            foreach ($this->connectorService->getFieldMappings($params) as $match) {
                if (in_array($match['sourceField'], $headings, true) && (isset($leantimeFields[$match['leantimeField']]) || $match['leantimeField'] === Connector::KEEP_IN_DESCRIPTION)) {
                    $restored[$match['sourceField']] = $match['leantimeField'];
                }
            }
        }
        $presetUsed = $preset !== null && ($suggest || ($samePage && (string) ($params['presetId'] ?? '') === (string) $preset['id']));

        return [
            'providerFields' => $providerFields,
            'examples' => $this->firstValues($provider, $providerFields),
            'entity' => $entity,
            // Sent back with the matching and every check-step choice: see pageIsCurrent().
            'importContext' => $context,
            'entityName' => $this->entityName($entity),
            'guide' => $this->connectorService->getEntityGuide($entity),
            'preset' => $preset,
            'suggested' => $suggest ? $this->presets->suggest($headings, $leantimeFields, $preset, $entity) : null,
            // The matching the person had on the check step, when they came back from it.
            'restored' => $restored,
            // The tool's value translations start the check step when the person matched with it.
            'presetId' => $presetUsed ? (string) $preset['id'] : null,
            'chosenProjectId' => $samePage && is_numeric($params['importProjectId'] ?? null) ? (int) $params['importProjectId'] : null,
            'leftovers' => array_map(mb_strtolower(...), (array) ($preset['leftovers'] ?? [])),
            'structureColumns' => array_map(fn ($name): string => mb_strtolower((string) $name), $structureNames),
            // Jira's Issue key: remembered with each to-do, so the same file can update them later.
            'keyColumn' => $entity === 'tickets' ? $this->presets->keyColumn($preset, $headings) : null,
            // Trello's Archived: archived cards get the Archived status whatever Status says.
            'archivedColumn' => $entity === 'tickets' ? $this->presets->archivedColumn($preset, $headings) : null,
            'refColumn' => $entity === 'tickets' ? $this->presets->refColumn($preset, $headings) : null,
            'leantimeFields' => $leantimeFields,
            // To-dos and milestones have a description to keep columns in that match no field.
            'canKeepInDescription' => in_array($entity, ['tickets', 'milestones'], true),
            // Rows without a project of their own go into the project chosen here (nothing is pre-selected).
            'importProjects' => in_array($entity, self::PROJECT_ENTITIES, true) ? $this->projectsByName() : [],
        ];
    }

    /**
     * What the check step shows: every row with its problems, the choices that fix several rows
     * at once, what to do with rows imported before and with epics, sub-tasks and new sprints,
     * and the token that imports the rows without problems.
     *
     * @param  array<string, mixed>  $params  The posted form: the matching and the check-step choices.
     * @param  object  $provider  The provider the file came from.
     * @param  IntegrationModel  $integration  The integration being set up.
     * @return array<string, mixed> Template variable => value.
     *
     * @throws ImportStepException When the page or the file changed since the page opened.
     */
    #[RequiresPermission(ConnectorPermissions::MANAGE, global: true)]
    public function checkStep(array $params, object $provider, IntegrationModel $integration): array
    {
        // A matching page of an earlier upload would check the newer file's rows.
        $this->ensureCurrentUpload($provider, $integration);

        $fields = $this->connectorService->getFieldMappings($params);
        $projectId = is_numeric($params['importProjectId'] ?? null) ? (int) $params['importProjectId'] : null;
        $entity = (string) session('currentImportEntity');

        // A page built for another upload or entity (changed in another tab since) checks nothing.
        if (! $this->pageIsCurrent($params, $provider, $entity)) {
            throw new ImportStepException('notification.import_changed_in_other_tab');
        }

        // The table is read once: its fingerprint and the rows checked come from the same read.
        $readsTable = method_exists($provider, 'currentTable');
        $table = $readsTable ? $provider->currentTable() : null;
        if ($readsTable && $table === null) {
            throw new ImportStepException('notification.import_file_gone');
        }

        // The sheet or heading row was changed since the matching page opened: its columns are gone.
        if (! $this->tableIsCurrent($params, $provider, $table)) {
            throw new ImportStepException('notification.import_table_changed', 'fields', (int) ($integration->id ?? 0));
        }

        $values = $table !== null ? $table->rows : $provider->geValues();

        // Coming from the matching page, the check starts with the choices Leantime makes, each one
        // the person can undo: a preset's value translations when they matched with it, and the
        // first person Leantime knows in a cell that names several. Only the matching page sends
        // this, so a choice undone on the check step isn't made again.
        if (! empty($params['fromMatching'])) {
            $preset = ! empty($params['presetId']) ? ($this->presets->all()[(string) $params['presetId']] ?? null) : null;
            $params['fixes'] = $this->importReview->startingChoices($preset, $fields, $values, $entity);
        }

        // Leantime decides the clear cases and says so on "Ready", where the person can change
        // them: epics become milestones, new sprints are created, rows imported before are updated,
        // tasks completed in the tool are done.
        foreach (['importEpics' => 'milestones', 'newSprints' => 'create', 'importedBefore' => 'update', 'completedTasks' => 'done'] as $name => $default) {
            if (! in_array((string) ($params[$name] ?? ''), ['milestones', 'todos', 'create', 'leave', 'update', 'new', 'done', 'keep'], true)) {
                $params[$name] = $default;
            }
        }

        // What a board's lists are (statuses or milestones) has no default: Leantime only
        // decides it when it knows every list's name (see ImportReview::structure()).
        if (! in_array((string) ($params['importLists'] ?? ''), ['statuses', 'milestones'], true)) {
            unset($params['importLists']);
        }

        // Back on a question: the answers given on the one before it are asked again.
        $asked = $this->askedQuestions($params, 'asked');
        // Answers given on the question still open, when some of its values were refused.
        $answering = $this->askedQuestions($params, 'answering');
        $back = (string) ($params['backTo'] ?? '');
        // Back to the lists question: it's asked again, the answers after it with it.
        if ($back === self::LISTS_QUESTION) {
            unset($params['choose']);
            foreach (array_merge([], ...array_values($asked), ...array_values($answering)) as $key) {
                unset($params['fixes'][$key]);
            }
            unset($params['importLists']);
            $asked = $answering = [];
        }
        if ($back !== '' && isset($asked[$back])) {
            // What was picked on the screen Back was pressed on isn't kept either, on an earlier
            // try of that screen included.
            unset($params['choose']);
            foreach (array_merge($asked[$back], ...array_values($answering)) as $key) {
                unset($params['fixes'][$key]);
            }
            $answering = [];
            $asked = array_slice($asked, 0, (int) array_search($back, array_keys($asked), true), true);
        }

        // Choices from the check step change every row with the same value; the file stays as it is.
        $review = $this->importReview->review($values, $fields, $entity, $projectId, $this->reviewFixes->fromRequest($params), (string) ($params['importedBefore'] ?? ''), [
            'epics' => (string) ($params['importEpics'] ?? ''),
            'newSprints' => (string) ($params['newSprints'] ?? ''),
            'completed' => (string) ($params['completedTasks'] ?? ''),
            'lists' => (string) ($params['importLists'] ?? ''),
        ], keepForImport: true);
        $review['structure'] += ['lists' => [], 'listsKnown' => false, 'listChoice' => '', 'unusedStatuses' => []];
        $lists = $review['structure']['lists'];
        // The lists question was asked (Leantime didn't know every list): it counts as the first.
        $listsAsked = $lists !== [] && ! $review['structure']['listsKnown'] && isset($params['importLists']);

        // The questions: values Leantime can't import without an answer, one kind per screen.
        // Filling empty cells is optional and offered under Customize.
        $questions = [];
        foreach ($review['fixChoices']['open'] as $choice) {
            if (empty($choice['optional'])) {
                $questions[$choice['kind']][] = $choice;
            }
        }
        uksort($questions, fn ($a, $b): int => $this->questionRank((string) $a) <=> $this->questionRank((string) $b));
        // A kind answered now joins the asked ones, so "Question 2 of 3" keeps counting. While
        // some of its values are still open (an answer was refused), the ones answered wait in
        // "answering", so Back from the next question asks all of them again, not only the last.
        // Only answers sent from a question count: Customize sends every choice made, and
        // a preset's translations were never asked.
        $questionKind = (string) ($params['questionKind'] ?? '');
        foreach ($review['fixChoices']['applied'] as $fix) {
            $kind = (string) ($fix['kind'] ?? '');
            if (isset($params['choose'][$fix['key']]) && $kind !== '' && $kind === $questionKind && empty($fix['optional'])) {
                $answering[$kind] = array_values(array_unique(array_merge($answering[$kind] ?? [], [$fix['key']])));
            }
        }
        foreach ($answering as $kind => $keys) {
            if (! isset($questions[$kind])) {
                $asked[$kind] = array_values(array_unique(array_merge($asked[$kind] ?? [], $keys)));
                unset($answering[$kind]);
            }
        }
        // A question answered before can open again, say when a project changed under Customize
        // and the person chosen can't open it: it's asked again, keeping its answers that still
        // hold, and no longer counts as answered.
        foreach (array_keys($questions) as $kind) {
            if (isset($asked[$kind])) {
                $answering[$kind] = array_values(array_unique(array_merge($asked[$kind], $answering[$kind] ?? [])));
                unset($asked[$kind]);
            }
        }
        // In question order, so the numbering and Back follow the order the questions come in.
        uksort($asked, fn ($a, $b): int => $this->questionRank((string) $a) <=> $this->questionRank((string) $b));
        $current = array_key_first($questions);
        $before = $current === null ? [] : array_keys(array_filter($asked, fn ($keys, $kind): bool => $this->questionRank((string) $kind) < $this->questionRank((string) $current), ARRAY_FILTER_USE_BOTH));
        if ($listsAsked) {
            array_unshift($before, self::LISTS_QUESTION);
        }
        // Jira's Epic and Sub-task types are what the structure turns into milestones and
        // subtasks; their type translation ("Epic → Task") would only confuse "Ready" and Customize.
        $structural = array_merge($params['importEpics'] === 'milestones' ? $review['structure']['epicTypes'] : [], $review['structure']['subtaskTypes']);
        // A status no row gets its status from: its cards are in lists that became milestones
        // (their status comes from the card) or archived (they get the Archived status).
        $unusedStatuses = $review['structure']['unusedStatuses'];
        foreach ($review['fixChoices']['applied'] as &$fix) {
            $from = trim((string) $fix['from']);
            $fix['structural'] = (($fix['kind'] ?? '') === 'type' && in_array(mb_strtolower($from), $structural, true))
                || (($fix['kind'] ?? '') === 'status' && in_array($from, $unusedStatuses, true));
        }
        unset($fix);
        $view = in_array($params['checkView'] ?? '', self::CHECK_VIEWS, true) ? (string) $params['checkView'] : 'ready';
        if ($questions !== [] && $view !== 'customize') {
            $view = 'question';
        }
        // What the board's lists are comes before every other question, but not before problems
        // no question answers (a missing column, a date that isn't one): those are fixed first.
        $listsAsk = $review['listsAsk'] ?? null;
        $flags = array_values(array_filter($review['flags'], fn ($flag): bool => $flag !== $listsAsk));
        $generalProblems = array_values(array_filter($review['problems']['general'], fn ($problem): bool => $problem !== $listsAsk));
        $cellsNeedFix = $this->reviewFixes->hasUnanswerableCells($fields, $review['problems']['cells'], $review['problems']['fixable']);
        $needsFix = $flags !== [] && ($questions === [] || $generalProblems !== [] || $cellsNeedFix);
        if ($lists !== [] && $review['structure']['listChoice'] === '' && ! $needsFix) {
            $view = self::LISTS_QUESTION;
        }

        // A question still open (a status Leantime doesn't know) or the choice about rows imported
        // before not made: the rows the review stored aren't kept, so their token can't import
        // them past the questions (importStep() only claims what is stored).
        $blocked = $review['undecided'] || ImportReview::needsAnswers($review);
        if ($blocked) {
            $this->integrationService->forgetCachedImportPayload();
        }

        return [
            'entity' => $entity,
            'entityName' => $this->entityName($entity),
            'checkView' => $view,
            'questions' => $questions,
            'asked' => $asked,
            'answering' => $answering,
            // The question shown: its number, and the answered one Back asks again (null: none).
            'questionNumber' => count($before) + 1,
            'previousQuestion' => $before === [] ? null : end($before),
            // The lists question, asked or still to ask, counts in "Question 1 of 3".
            'listsQuestion' => $view === self::LISTS_QUESTION || in_array(self::LISTS_QUESTION, $before, true),
            // Back from Ready asks the lists question again when it was the only one asked.
            'listsAsked' => $listsAsked,
            'preview' => $review['undecided'] || $questions !== [] ? null : $this->importPreview->build($review),
            'epicsAndSprints' => ['epics' => (string) $params['importEpics'], 'newSprints' => (string) $params['newSprints'], 'lists' => $review['structure']['listChoice']],
            // Customize changes the choices already made: each kind's values.
            'fixOptions' => $view === 'customize' ? $this->fixOptions($review['fixChoices']['applied']) : [],
            'flags' => $flags,
            'generalProblems' => $generalProblems,
            // No project for the rows yet: the person goes back to matching to choose one first.
            'projectMissing' => $review['projectMissing'],
            // A cell no question answers (a due date that isn't a date): the file is fixed first.
            'cellsNeedFix' => $cellsNeedFix,
            'review' => $review['table'],
            'fixChoices' => $review['fixChoices'],
            // The matching is sent again with the choices, so the check runs on the same columns.
            'matchParams' => array_filter(
                $params,
                fn ($value, $name): bool => is_string($value) && (str_starts_with((string) $name, 'field_') || in_array($name, ['importProjectId', 'importedBefore', 'importEpics', 'importLists', 'newSprints', 'importUpload', 'importEntity', 'importTable', 'presetId', 'completedTasks'], true)),
                ARRAY_FILTER_USE_BOTH
            ),
            'importedBefore' => array_keys($review['importedBefore']),
            'importedBeforeMilestones' => $review['importedBeforeMilestones'],
            'beforeChoice' => $review['beforeChoice'],
            // Epics, sub-tasks and new sprints, and what the person chose for them.
            'structure' => $review['structure'],
            // Until the person has answered every question and chosen what rows imported before do,
            // the reviewed rows can't be imported (see below: they aren't kept either).
            'importToken' => $blocked ? '' : $this->integrationService->getCachedImportToken(),
        ];
    }

    /**
     * Imports the rows the check step stored under the token and returns what the result page
     * shows. The rows are claimed once: a reload, a second Confirm or a parallel request gets
     * nothing, so they can't be imported twice.
     *
     * @param  string  $importToken  The token from the check step's Confirm form.
     * @return array{importResult: ImportResult, importedEntity: string, importedProjects: array<int, string>} importedProjects is project id => project name.
     *
     * @throws ImportStepException When there is nothing to import.
     */
    #[RequiresPermission(ConnectorPermissions::MANAGE, global: true)]
    public function importStep(string $importToken): array
    {
        $payload = $this->integrationService->claimCachedImportPayload($importToken);

        // Nothing to import: the rows were already imported, the review flagged them, another
        // tab reviewed something else since, or the session expired. Start over instead.
        if (empty($payload['values']) || empty($payload['fields'])) {
            throw new ImportStepException('notification.import_nothing_to_import');
        }

        // A large file can take longer than a small server's default limit; raise it where allowed.
        if (function_exists('set_time_limit')) {
            set_time_limit(300);
        }

        // The entity that was reviewed, not the one currently picked (another tab may have changed it).
        $result = $this->connectorService->importValues($payload['fields'], $payload['values'], $payload['entity']);

        if (! $result instanceof ImportResult) {
            throw new ImportStepException('notification.import_entity_not_set');
        }

        return [
            'importResult' => $result,
            'importedEntity' => (string) $payload['entity'],
            // The projects the rows went into, the ones the import created included.
            'importedProjects' => $this->projectsOf($payload['values']) + $result->projects,
        ];
    }

    /**
     * The questions answered so far, in the order they were asked: kind => the keys of the
     * choices made on it (asked[kind] in the form, the keys separated by commas). With
     * 'answering', the answers given on the question still open.
     *
     * @param  array<string, mixed>  $params  The posted form.
     * @param  string  $name  The form field: 'asked' or 'answering'.
     * @return array<string, array<int, string>>
     */
    private function askedQuestions(array $params, string $name): array
    {
        $asked = [];
        foreach ((array) ($params[$name] ?? []) as $kind => $keys) {
            if (is_string($kind) && in_array($kind, self::QUESTION_ORDER, true) && is_string($keys)) {
                $asked[$kind] = array_values(array_filter(explode(',', $keys), fn (string $key): bool => preg_match('/^[0-9a-f]{32}$/', $key) === 1));
            }
        }

        return $asked;
    }

    /**
     * The values each kind of choice offers, for the kinds of the choices made.
     *
     * @param  array<int, array<string, mixed>>  $applied  The choices made.
     * @return array<string, array<string, string>>
     */
    private function fixOptions(array $applied): array
    {
        $options = [];
        foreach ($applied as $fix) {
            $kind = (string) ($fix['kind'] ?? '');
            if ($kind !== '' && $kind !== 'date' && ! isset($options[$kind])) {
                $options[$kind] = $this->reviewFixes->optionsFor($kind);
            }
        }

        return $options;
    }

    /**
     * Where a kind of question comes in the order the check step asks them.
     */
    private function questionRank(string $kind): int
    {
        $rank = array_search($kind, self::QUESTION_ORDER, true);

        return $rank === false ? count(self::QUESTION_ORDER) : (int) $rank;
    }

    /**
     * Refuses a step whose integration record belongs to an earlier upload than the provider's
     * current one.
     *
     * @throws ImportStepException When a newer file was uploaded since.
     */
    private function ensureCurrentUpload(object $provider, IntegrationModel $integration): void
    {
        if (method_exists($provider, 'isCurrentUpload') && ! $provider->isCurrentUpload((int) ($integration->id ?? 0))) {
            throw new ImportStepException('notification.import_file_replaced');
        }
    }

    /**
     * The name of an entity as people see it ("To-Dos"), or its key when it has none.
     */
    private function entityName(string $entity): string
    {
        return (string) ($this->integrationService->getAvailableEntities()[$entity]['name'] ?? $entity);
    }

    /**
     * What an import page was built for: the upload (when the provider has one), the entity
     * and, for a matching page, the fingerprint of the table whose headings it shows (see
     * tableFingerprint()).
     *
     * @param  array<int, string>|null  $headings  The headings a matching page shows; null when checking a post.
     * @return array{importUpload: string, importEntity: string, importTable: string}
     */
    private function importContext(object $provider, string $entity, ?array $headings = null): array
    {
        $upload = method_exists($provider, 'currentUploadId') ? (string) ($provider->currentUploadId() ?? '') : '';

        return [
            'importUpload' => $upload,
            'importEntity' => $entity,
            'importTable' => $headings !== null ? $this->tableFingerprint($provider, $headings) : '',
        ];
    }

    /**
     * Whether a posted page was built for the session's current upload and entity. The upload
     * and entity live in the session, so another tab that uploads a file or picks another
     * entity changes them for every tab; a page of the earlier one must not check the newer
     * file with its own matching. A post without them (an older page) counts as current.
     *
     * @param  array<string, mixed>  $params  The posted form.
     */
    private function pageIsCurrent(array $params, object $provider, string $entity): bool
    {
        $context = $this->importContext($provider, $entity);
        foreach (['importUpload', 'importEntity'] as $name) {
            if (isset($params[$name]) && (string) $params[$name] !== $context[$name]) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a posted page was built for the table the upload has now. Another tab can pick
     * another sheet or heading row of the same upload; the page's matching is then for columns
     * that are gone. A post without the fingerprint (an older page) counts as current.
     *
     * @param  array<string, mixed>  $params  The posted form.
     * @param  mixed  $table  The table the step read (an ImportTable), or null to read it now.
     */
    private function tableIsCurrent(array $params, object $provider, mixed $table = null): bool
    {
        if (! isset($params['importTable']) || ! method_exists($provider, 'tableVersion')) {
            return true;
        }

        return (string) $params['importTable'] === (string) ($provider->tableVersion($table) ?? '');
    }

    /**
     * The fingerprint a matching page sends along: that of the table whose headings it shows.
     * The headings come from the integration record and the fingerprint from the file, so when
     * another tab saved another heading row in between, the page gets a fingerprint no table
     * has and its matching is never checked.
     *
     * @param  array<int, string>  $headings  The headings the page shows.
     */
    private function tableFingerprint(object $provider, array $headings): string
    {
        if (! method_exists($provider, 'tableVersion') || ! method_exists($provider, 'currentTable')) {
            return '';
        }

        $table = $provider->currentTable();
        if ($table === null) {
            return '';
        }
        if (array_values(array_map(strval(...), $headings)) !== array_values($table->headers)) {
            return self::STALE_TABLE;
        }

        return (string) ($provider->tableVersion($table) ?? '');
    }

    /**
     * The projects the imported rows went into, by id.
     *
     * @param  array<int, array<string, mixed>>  $rows  The imported rows (to-dos and milestones carry projectId).
     * @return array<int, string> Project id => name.
     */
    private function projectsOf(array $rows): array
    {
        $projects = [];
        foreach ($rows as $row) {
            // An update that names no project counts in the project its to-do is in.
            $projectId = (int) ($row['projectId'] ?? $row[Connector::STORED_PROJECT] ?? 0);
            if ($projectId > 0 && ! isset($projects[$projectId])) {
                $project = $this->projectService->getProject($projectId);
                $projects[$projectId] = is_array($project) ? (string) $project['name'] : (string) $projectId;
            }
        }

        return $projects;
    }

    /**
     * The first filled value of each column, so the matching step shows what a column holds.
     *
     * @param  object  $provider  Provider instance.
     * @param  array<int, string>  $headings  The columns of the file.
     * @return array<string, string> Heading => first value ('' when the column is empty).
     */
    private function firstValues(object $provider, array $headings): array
    {
        $rows = method_exists($provider, 'geValues') ? (array) $provider->geValues() : [];
        $examples = array_fill_keys(array_map(strval(...), $headings), '');

        foreach ($rows as $row) {
            foreach ($examples as $heading => $example) {
                if ($example === '' && trim((string) ($row[$heading] ?? '')) !== '') {
                    $examples[$heading] = trim((string) $row[$heading]);
                }
            }
            if (! in_array('', $examples, true)) {
                break;
            }
        }

        return $examples;
    }

    /**
     * The projects the importer can choose for rows that name none, by name. Strategies and
     * programs are left out: they don't hold to-dos or milestones (#4015).
     *
     * @return array<int, array<string, mixed>>
     */
    private function projectsByName(): array
    {
        $projects = $this->projectService->todoProjects($this->projectService->getAllProjects());
        usort($projects, fn (array $a, array $b): int => strnatcasecmp((string) $a['name'], (string) $b['name']));

        return $projects;
    }
}

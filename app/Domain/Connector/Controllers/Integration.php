<?php

namespace Leantime\Domain\Connector\Controllers;

use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\Controller;
use Leantime\Core\Controller\Frontcontroller;
use Leantime\Domain\Connector\Models\ImportResult;
use Leantime\Domain\Connector\Models\Integration as IntegrationModel;
use Leantime\Domain\Connector\Permissions\ConnectorPermissions;
use Leantime\Domain\Connector\Services\Connector;
use Leantime\Domain\Connector\Services\ImportReview;
use Leantime\Domain\Connector\Services\Integrations as IntegrationService;
use Leantime\Domain\Connector\Services\Providers;
use Leantime\Domain\Connector\Services\ReviewFixes;
use Leantime\Domain\CsvImport\Services\Presets;
use Leantime\Domain\Projects\Services\Projects;
use Symfony\Component\HttpFoundation\Response;

class Integration extends Controller
{
    /** A fingerprint no table has: a matching page whose headings and table differ is never checked. */
    private const STALE_TABLE = 'stale';

    private Providers $providerService;

    private IntegrationService $integrationService;

    private Connector $connectorService;

    private Projects $projectService;

    private ReviewFixes $reviewFixes;

    private Presets $presets;

    private ImportReview $importReview;

    /** Entities whose rows go into a project, so the matching step offers a project for all rows. */
    private const PROJECT_ENTITIES = ['tickets', 'milestones'];

    /**
     * Initializes dependencies.
     */
    public function init(
        Providers $providerService,
        IntegrationService $integrationService,
        Connector $connectorService,
        Projects $projectService,
        ReviewFixes $reviewFixes,
        Presets $presets,
        ImportReview $importReview
    ): void {
        $this->providerService = $providerService;
        $this->integrationService = $integrationService;
        $this->connectorService = $connectorService;
        $this->projectService = $projectService;
        $this->reviewFixes = $reviewFixes;
        $this->presets = $presets;
        $this->importReview = $importReview;
    }

    /**
     * Displays the integration wizard step.
     *
     * @param  array  $params  Request parameters
     */
    #[RequiresPermission(ConnectorPermissions::MANAGE, global: true)]
    public function get(array $params): Response
    {
        return $this->handleIntegration($params);
    }

    /**
     * Handles integration wizard form submissions.
     *
     * @param  array  $params  Request parameters
     */
    #[RequiresPermission(ConnectorPermissions::MANAGE, global: true)]
    public function post(array $params): Response
    {
        return $this->handleIntegration($params);
    }

    /**
     * Routes the request to the correct integration wizard step.
     *
     * @param  array  $params  Request parameters
     */
    private function handleIntegration(array $params): Response
    {
        if (! session()->exists('currentImportEntity')) {
            session(['currentImportEntity' => '']);
        }

        if (! isset($params['provider'])) {
            return new Response;
        }

        $provider = $this->providerService->getProvider($params['provider']);
        $this->tpl->assign('provider', $provider);

        $currentIntegration = app()->make(IntegrationModel::class);

        if (isset($params['integrationId'])) {
            $currentIntegration = $this->integrationService->get($params['integrationId']);
            if (is_object($currentIntegration)) {
                $this->tpl->assign('integrationId', $currentIntegration->id);
            }
        }

        if (! isset($params['step'])) {
            return $this->tpl->display('connector.newIntegration');
        }

        if ($params['step'] == 'connect') {
            $connection = $provider->connect();

            if ($connection instanceof Response) {
                return $connection;
            }
        }

        if ($params['step'] == 'entity') {
            $this->tpl->assign('providerEntities', $provider->getEntities());
            $this->tpl->assign('leantimeEntities', $this->integrationService->getAvailableEntities());

            return $this->tpl->display('connector.integrationEntity');
        }

        if ($params['step'] == 'fields') {
            return $this->handleFieldsStep($this->incomingRequest->request->all(), $provider, $currentIntegration);
        }

        if ($params['step'] == 'sync') {
            return $this->tpl->display('connector.integrationSync');
        }

        if ($params['step'] == 'parse') {
            return $this->handleParseStep($this->incomingRequest->request->all(), $provider, $currentIntegration);
        }

        if ($params['step'] == 'import') {
            // Importing writes data, so it only runs from the review step's Confirm form (POST).
            if (! $this->incomingRequest->isMethod('POST')) {
                return Frontcontroller::redirect($provider->stepUrl('connect'));
            }

            return $this->handleImportStep($provider);
        }

        return new Response;
    }

    /**
     * Handles the fields mapping step.
     *
     * @param  array  $params  POST request parameters
     * @param  object  $provider  Provider instance
     * @param  IntegrationModel  $currentIntegration  Integration being configured
     */
    private function handleFieldsStep(array $params, object $provider, IntegrationModel $currentIntegration): Response
    {
        // A file's record from before a newer upload would pair its headings with the newer
        // file's rows (and could change its entity): start from the newer file instead.
        if (method_exists($provider, 'isCurrentUpload') && ! $provider->isCurrentUpload((int) ($currentIntegration->id ?? 0))) {
            $this->tpl->setNotification($this->language->__('notification.import_file_replaced'), 'error');

            return Frontcontroller::redirect($provider->stepUrl('connect'));
        }

        $entity = $this->integrationService->resolveImportEntity($params, $currentIntegration);

        if ($entity === null) {
            $this->tpl->setNotification($this->language->__('notification.import_entity_not_set'), 'error');

            return Frontcontroller::redirect($provider->stepUrl('connect', $currentIntegration->id ? (int) $currentIntegration->id : null));
        }

        $providerFields = $this->integrationService->resolveProviderFields($currentIntegration, $provider);
        $this->tpl->assign('providerFields', $providerFields);
        $this->tpl->assign('examples', $this->firstValues($provider, $providerFields));
        $this->tpl->assign('entity', $entity);
        // Sent back with the matching and every check-step choice: see pageIsCurrent().
        $this->tpl->assign('importContext', $this->importContext($provider, $entity, $providerFields));
        $this->tpl->assign('entityName', $this->integrationService->getAvailableEntities()[$entity]['name'] ?? $entity);
        $this->tpl->assign('guide', $this->connectorService->getEntityGuide($entity));

        // A file from a tool Leantime knows is said so; its matching is only filled in after one click.
        $preset = $this->presets->recognise(array_map('strval', $providerFields), $entity);
        $suggest = (bool) $this->incomingRequest->query->get('suggest', false);
        $this->tpl->assign('preset', $preset);
        $this->tpl->assign('suggested', $suggest ? $this->presets->suggest(array_map('strval', $providerFields), $this->integrationService->getEntityFields($entity), $preset, $entity) : null);
        $this->tpl->assign('leftovers', array_map('mb_strtolower', (array) ($preset['leftovers'] ?? [])));
        // The columns that say how rows hang together (Jira's Parent key): used on the check step.
        $this->tpl->assign('structureColumns', array_map('mb_strtolower', array_merge(...array_map(fn ($names) => array_map('strval', (array) $names), [(array) ($preset['structure']['parent'] ?? []), (array) ($preset['structure']['parentId'] ?? [])]))));
        // Jira's Issue key: remembered with each to-do, so the same file can update them later.
        $this->tpl->assign('keyColumn', $entity === 'tickets' ? $this->presets->keyColumn($preset, array_map('strval', $providerFields)) : null);
        $this->tpl->assign('refColumn', $entity === 'tickets' ? $this->presets->refColumn($preset, array_map('strval', $providerFields)) : null);
        $this->tpl->assign('leantimeFields', $this->integrationService->getEntityFields($entity));
        // To-dos and milestones have a description to keep columns in that match no field.
        $this->tpl->assign('canKeepInDescription', in_array($entity, ['tickets', 'milestones'], true));
        // Rows without a project of their own go into the project chosen here (nothing is pre-selected).
        $this->tpl->assign('importProjects', in_array($entity, self::PROJECT_ENTITIES, true) ? $this->projectsByName() : []);

        return $this->tpl->display('connector.integrationFields');
    }

    /**
     * Handles the import review/parse step.
     *
     * @param  array  $params  POST request parameters
     * @param  object  $provider  Provider instance
     * @param  IntegrationModel  $currentIntegration  Integration being configured
     */
    private function handleParseStep(array $params, object $provider, IntegrationModel $currentIntegration): Response
    {
        // A matching page of an earlier upload would check the newer file's rows.
        if (method_exists($provider, 'isCurrentUpload') && ! $provider->isCurrentUpload((int) ($currentIntegration->id ?? 0))) {
            $this->tpl->setNotification($this->language->__('notification.import_file_replaced'), 'error');

            return Frontcontroller::redirect($provider->stepUrl('connect'));
        }

        $fields = $this->connectorService->getFieldMappings($params);
        $projectId = is_numeric($params['importProjectId'] ?? null) ? (int) $params['importProjectId'] : null;
        $entity = (string) session('currentImportEntity');

        // A page built for another upload or entity (changed in another tab since) checks nothing.
        if (! $this->pageIsCurrent($params, $provider, $entity)) {
            $this->tpl->setNotification($this->language->__('notification.import_changed_in_other_tab'), 'error');

            return Frontcontroller::redirect($provider->stepUrl('connect'));
        }

        // The table is read once: its fingerprint and the rows checked come from the same read.
        $readsTable = method_exists($provider, 'currentTable');
        $table = $readsTable ? $provider->currentTable() : null;
        if ($readsTable && $table === null) {
            $this->tpl->setNotification($this->language->__('notification.import_file_gone'), 'error');

            return Frontcontroller::redirect($provider->stepUrl('connect'));
        }

        // The sheet or heading row was changed since the matching page opened: its columns are gone.
        if (! $this->tableIsCurrent($params, $provider, $table)) {
            $this->tpl->setNotification($this->language->__('notification.import_table_changed'), 'error');

            return Frontcontroller::redirect($provider->stepUrl('fields', (int) ($currentIntegration->id ?? 0)));
        }

        $values = $table !== null ? $table->rows : $provider->geValues();

        // Matched for the person from a preset: its value translations start as choices they can undo.
        if (! empty($params['presetId']) && ! isset($params['fixes'])) {
            $params['fixes'] = $this->importReview->presetChoices($this->presets->all()[(string) $params['presetId']] ?? null, $fields, $values);
        }

        // Choices from the check step change every row with the same value; the file stays as it is.
        $review = $this->importReview->review($values, $fields, $entity, $projectId, $this->reviewFixes->fromRequest($params), (string) ($params['importedBefore'] ?? ''), [
            'epics' => (string) ($params['importEpics'] ?? ''),
            'newSprints' => (string) ($params['newSprints'] ?? ''),
        ], keepForImport: true);

        $this->tpl->assign('entity', $entity);
        $this->tpl->assign('entityName', $this->integrationService->getAvailableEntities()[$entity]['name'] ?? $entity);
        $this->tpl->assign('flags', $review['flags']);
        $this->tpl->assign('generalProblems', $review['problems']['general']);
        $this->tpl->assign('review', $review['table']);
        $this->tpl->assign('fixChoices', $review['fixChoices']);
        // The matching is sent again with the choices, so the check runs on the same columns.
        $this->tpl->assign('matchParams', array_filter(
            $params,
            fn ($value, $name) => is_string($value) && (str_starts_with((string) $name, 'field_') || in_array($name, ['importProjectId', 'importedBefore', 'importEpics', 'newSprints', 'importUpload', 'importEntity', 'importTable'], true)),
            ARRAY_FILTER_USE_BOTH
        ));
        $this->tpl->assign('importedBefore', array_keys($review['importedBefore']));
        $this->tpl->assign('importedBeforeMilestones', $review['importedBeforeMilestones']);
        $this->tpl->assign('beforeChoice', $review['beforeChoice']);
        // Epics, sub-tasks and new sprints, and what the person chose for them.
        $this->tpl->assign('structure', $review['structure']);
        // Until the person has chosen what rows imported before do, the reviewed rows can't be imported.
        $this->tpl->assign('importToken', $review['undecided'] ? '' : $this->integrationService->getCachedImportToken());

        return $this->tpl->display('connector.integrationImport');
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
        if (array_values(array_map('strval', $headings)) !== array_values($table->headers)) {
            return self::STALE_TABLE;
        }

        return (string) ($provider->tableVersion($table) ?? '');
    }

    /**
     * Handles the final import execution step and shows what was and wasn't imported.
     *
     * @param  object  $provider  Provider instance
     */
    private function handleImportStep(object $provider): Response
    {
        // Claimed once: a reload, a second Confirm or a parallel request gets nothing, so the
        // rows can't be imported twice. The review step only stores rows it didn't flag.
        $payload = $this->integrationService->claimCachedImportPayload((string) $this->incomingRequest->request->get('importToken', ''));

        // Nothing to import: the rows were already imported, the review flagged them, another
        // tab reviewed something else since, or the session expired. Start over instead.
        if (empty($payload['values']) || empty($payload['fields'])) {
            $this->tpl->setNotification($this->language->__('notification.import_nothing_to_import'), 'error');

            return Frontcontroller::redirect($provider->stepUrl('connect'));
        }

        // A large file can take longer than a small server's default limit; raise it where allowed.
        if (function_exists('set_time_limit')) {
            set_time_limit(300);
        }

        // The entity that was reviewed, not the one currently picked (another tab may have changed it).
        $result = $this->connectorService->importValues($payload['fields'], $payload['values'], $payload['entity']);

        if (! $result instanceof ImportResult) {
            $this->tpl->setNotification($this->language->__('notification.import_entity_not_set'), 'error');

            return Frontcontroller::redirect($provider->stepUrl('connect'));
        }

        $this->tpl->assign('importResult', $result);
        $this->tpl->assign('importedEntity', (string) $payload['entity']);
        $this->tpl->assign('importedProjects', $this->projectsOf($payload['values']));

        return $this->tpl->display('connector.integrationConfirm');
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
            $projectId = (int) ($row['projectId'] ?? 0);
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
        $examples = array_fill_keys(array_map('strval', $headings), '');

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
     * The projects the importer can choose for rows that name none, by name.
     *
     * @return array<int, array<string, mixed>>
     */
    private function projectsByName(): array
    {
        $projects = $this->projectService->getAllProjects();
        usort($projects, fn (array $a, array $b) => strnatcasecmp((string) $a['name'], (string) $b['name']));

        return $projects;
    }
}

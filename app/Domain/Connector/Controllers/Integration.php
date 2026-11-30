<?php

namespace Leantime\Domain\Connector\Controllers;

use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\Controller;
use Leantime\Core\Controller\Frontcontroller;
use Leantime\Domain\Connector\Models\ImportResult;
use Leantime\Domain\Connector\Models\Integration as IntegrationModel;
use Leantime\Domain\Connector\Permissions\ConnectorPermissions;
use Leantime\Domain\Connector\Services\Connector;
use Leantime\Domain\Connector\Services\Integrations as IntegrationService;
use Leantime\Domain\Connector\Services\Providers;
use Leantime\Domain\Connector\Services\ReviewFixes;
use Leantime\Domain\Connector\Services\ReviewTable;
use Leantime\Domain\CsvImport\Services\Presets;
use Leantime\Domain\Projects\Services\Projects;
use Symfony\Component\HttpFoundation\Response;

class Integration extends Controller
{
    private Providers $providerService;

    private IntegrationService $integrationService;

    private Connector $connectorService;

    private Projects $projectService;

    private ReviewTable $reviewTable;

    private ReviewFixes $reviewFixes;

    private Presets $presets;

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
        ReviewTable $reviewTable,
        ReviewFixes $reviewFixes,
        Presets $presets
    ): void {
        $this->providerService = $providerService;
        $this->integrationService = $integrationService;
        $this->connectorService = $connectorService;
        $this->projectService = $projectService;
        $this->reviewTable = $reviewTable;
        $this->reviewFixes = $reviewFixes;
        $this->presets = $presets;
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
            return $this->handleParseStep($this->incomingRequest->request->all(), $provider);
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
        $entity = $this->integrationService->resolveImportEntity($params, $currentIntegration);

        if ($entity === null) {
            $this->tpl->setNotification($this->language->__('notification.import_entity_not_set'), 'error');

            return Frontcontroller::redirect($provider->stepUrl('connect', $currentIntegration->id ? (int) $currentIntegration->id : null));
        }

        $providerFields = $this->integrationService->resolveProviderFields($currentIntegration, $provider);
        $this->tpl->assign('providerFields', $providerFields);
        $this->tpl->assign('examples', $this->firstValues($provider, $providerFields));
        $this->tpl->assign('entity', $entity);
        $this->tpl->assign('entityName', $this->integrationService->getAvailableEntities()[$entity]['name'] ?? $entity);
        $this->tpl->assign('guide', $this->connectorService->getEntityGuide($entity));

        // A file from a tool Leantime knows is said so; its matching is only filled in after one click.
        $preset = $this->presets->recognise(array_map('strval', $providerFields), $entity);
        $suggest = (bool) $this->incomingRequest->query->get('suggest', false);
        $this->tpl->assign('preset', $preset);
        $this->tpl->assign('suggested', $suggest ? $this->presets->suggest(array_map('strval', $providerFields), $this->integrationService->getEntityFields($entity), $preset, $entity) : null);
        $this->tpl->assign('leftovers', array_map('mb_strtolower', (array) ($preset['leftovers'] ?? [])));
        // Jira's Issue key: remembered with each to-do, so the same file can update them later.
        $this->tpl->assign('keyColumn', $entity === 'tickets' ? $this->presets->keyColumn($preset, array_map('strval', $providerFields)) : null);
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
     */
    private function handleParseStep(array $params, object $provider): Response
    {
        $values = $provider->geValues();
        $fields = $this->connectorService->getFieldMappings($params);
        $projectId = is_numeric($params['importProjectId'] ?? null) ? (int) $params['importProjectId'] : null;
        $entity = (string) session('currentImportEntity');
        // Matched for the person from a preset: its value translations start as choices they can undo.
        if (! empty($params['presetId']) && ! isset($params['fixes'])) {
            $preset = $this->presets->all()[(string) $params['presetId']] ?? null;
            foreach ($preset !== null ? $this->presets->valueChoices($preset, $fields, $values) : [] as $choice) {
                $params['fixes'][ReviewFixes::fixKey($choice['column'], $choice['from'])] = $choice;
            }
        }

        // Choices from the check step change every row with the same value; the file stays as it is.
        $fixes = $this->reviewFixes->fromRequest($params);
        $headings = array_values(array_diff(array_map('strval', array_keys((array) (reset($values) ?: []))), [Connector::ROW_KEY]));
        $recognised = $this->presets->recognise($headings, $entity);

        // Rows a former import of this tool's file made to-dos from: the person chooses whether
        // they update those to-dos or come in as new ones. Nothing is imported until they do.
        // Not when the file's own Id column is matched: that already says which to-dos to update.
        $keyColumn = $entity === 'tickets' ? $this->presets->keyColumn($recognised, $headings) : null;
        $idMatched = in_array('id', array_column($fields, 'leantimeField'), true);
        $importedBefore = [];
        if ($keyColumn !== null && ! $idMatched) {
            $importedBefore = $this->connectorService->importedBefore((string) $recognised['id'], array_map(fn ($row) => (string) ($row[$keyColumn] ?? ''), $values));
        }
        $beforeChoice = in_array($params['importedBefore'] ?? '', ['update', 'new'], true) ? (string) $params['importedBefore'] : '';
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
        // The key goes along as a field of its own, so the import remembers it with each to-do.
        $parseFields = $keyColumn !== null && ! $idMatched
            ? [...$fields, ['sourceField' => $keyColumn, 'leantimeField' => Connector::SOURCE_KEY.':'.$recognised['id']]]
            : $fields;

        // Time columns of a known export (Jira's estimates, in seconds) are read as hours. The
        // check table still shows the file's value under each one.
        $inHours = $this->presets->inHours($recognised, $this->reviewFixes->apply($values, $fixes));
        $flags = $this->connectorService->parseValues($parseFields, $inHours, $entity, $projectId);
        $flags = is_array($flags) ? $flags : [];
        $problems = $this->connectorService->reviewProblems($flags);
        $undecided = $importedBefore !== [] && $beforeChoice === '';
        if ($undecided) {
            $ask = sprintf($this->language->__(count($importedBefore) === 1 ? 'text.import_before_choose_one' : 'text.import_before_choose'), count($importedBefore));
            $flags[] = $ask;
            $problems['general'][] = $ask;
        }
        $leantimeFields = $this->integrationService->getEntityFields($entity);

        $this->tpl->assign('entity', $entity);
        $this->tpl->assign('entityName', $this->integrationService->getAvailableEntities()[$entity]['name'] ?? $entity);
        $this->tpl->assign('flags', $flags);
        $this->tpl->assign('generalProblems', $problems['general']);
        $this->tpl->assign('review', $this->reviewTable->build($entity, $fields, $values, $this->connectorService->reviewedValues(), $problems, $leantimeFields));
        $this->tpl->assign('fixChoices', $this->reviewFixes->choices($entity, $fields, $values, $problems['fixable'], $fixes, $leantimeFields));
        // The matching is sent again with the choices, so the check runs on the same columns.
        $this->tpl->assign('matchParams', array_filter(
            $params,
            fn ($value, $name) => is_string($value) && (str_starts_with((string) $name, 'field_') || in_array($name, ['importProjectId', 'importedBefore'], true)),
            ARRAY_FILTER_USE_BOTH
        ));
        $this->tpl->assign('importedBefore', array_keys($importedBefore));
        $this->tpl->assign('beforeChoice', $beforeChoice);
        // Until the person has chosen, the reviewed rows can't be imported.
        $this->tpl->assign('importToken', $undecided ? '' : $this->integrationService->getCachedImportToken());

        return $this->tpl->display('connector.integrationImport');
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

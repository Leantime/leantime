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
use Symfony\Component\HttpFoundation\Response;

class Integration extends Controller
{
    /** A fingerprint no table has: a matching page whose headings and table differ is never checked. */
    private const STALE_TABLE = 'stale';

    private Providers $providerService;

    private IntegrationService $integrationService;

    private Connector $connectorService;

    /**
     * Initializes dependencies.
     */
    public function init(
        Providers $providerService,
        IntegrationService $integrationService,
        Connector $connectorService
    ): void {
        $this->providerService = $providerService;
        $this->integrationService = $integrationService;
        $this->connectorService = $connectorService;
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
                return Frontcontroller::redirect(BASE_URL.'/connector/integration?provider='.$provider->id);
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

            return Frontcontroller::redirect(BASE_URL.'/connector/integration?provider='.$provider->id);
        }

        $entity = $this->integrationService->resolveImportEntity($params, $currentIntegration);

        if ($entity === null) {
            $this->tpl->setNotification($this->language->__('notification.import_entity_not_set'), 'error');

            return Frontcontroller::redirect(BASE_URL.'/connector/integration?provider='.$provider->id.'');
        }

        $providerFields = $this->integrationService->resolveProviderFields($currentIntegration, $provider);
        $this->tpl->assign('providerFields', $providerFields);
        $this->tpl->assign('flags', $this->connectorService->getEntityFlags($entity));
        $this->tpl->assign('leantimeFields', $this->integrationService->getEntityFields($entity));
        // Sent back with the matching: see tableIsCurrent() and handleParseStep().
        $this->tpl->assign('importTable', $this->tableFingerprint($provider, $providerFields));
        $this->tpl->assign('importEntity', $entity);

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

            return Frontcontroller::redirect(BASE_URL.'/connector/integration?provider='.$provider->id);
        }

        // The table is read once: its fingerprint and the rows checked come from the same read.
        $readsTable = method_exists($provider, 'currentTable');
        $table = $readsTable ? $provider->currentTable() : null;
        if ($readsTable && $table === null) {
            $this->tpl->setNotification($this->language->__('notification.import_file_gone'), 'error');

            return Frontcontroller::redirect(BASE_URL.'/connector/integration?provider='.$provider->id);
        }

        // The sheet or heading row was changed since the matching page opened: its columns are gone.
        if (! $this->tableIsCurrent($params, $provider, $table)) {
            $this->tpl->setNotification($this->language->__('notification.import_table_changed'), 'error');

            return Frontcontroller::redirect(BASE_URL.'/connector/integration?provider='.$provider->id.'&step=fields&integrationId='.(int) ($currentIntegration->id ?? 0));
        }

        // The matching is for the kind of item the page was opened for. Another tab can pick
        // another kind (milestones instead of to-dos) for the same upload: checking this page's
        // matching as that kind would import the rows as the wrong kind.
        $entity = (string) session('currentImportEntity', '');
        if ((string) ($params['importEntity'] ?? '') !== $entity) {
            $this->tpl->setNotification($this->language->__('notification.import_entity_changed'), 'error');

            return Frontcontroller::redirect(BASE_URL.'/connector/integration?provider='.$provider->id.'&step=fields&integrationId='.(int) ($currentIntegration->id ?? 0));
        }

        $values = $table !== null ? $table->rows : $provider->geValues();
        $fields = $this->connectorService->getFieldMappings($params);
        $flags = $this->connectorService->parseValues($fields, $values, $entity);

        $this->tpl->assign('values', $values);
        $this->tpl->assign('fields', $fields);
        $this->tpl->assign('flags', $flags);
        $this->tpl->assign('importToken', $this->integrationService->getCachedImportToken());

        return $this->tpl->display('connector.integrationImport');
    }

    /**
     * Whether a posted matching page was built for the table the upload has now. Another tab can
     * pick another sheet or heading row of the same upload; the page's matching is then for
     * columns that are gone. A post without the fingerprint (an older page) counts as current.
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

            return Frontcontroller::redirect(BASE_URL.'/connector/integration?provider='.$provider->id);
        }

        // A large file can take longer than a small server's default limit; raise it where allowed.
        if (function_exists('set_time_limit')) {
            set_time_limit(300);
        }

        // The entity that was reviewed, not the one currently picked (another tab may have changed it).
        $result = $this->connectorService->importValues($payload['fields'], $payload['values'], $payload['entity']);

        if (! $result instanceof ImportResult) {
            $this->tpl->setNotification($this->language->__('notification.import_entity_not_set'), 'error');

            return Frontcontroller::redirect(BASE_URL.'/connector/integration?provider='.$provider->id);
        }

        $this->tpl->assign('importResult', $result);

        return $this->tpl->display('connector.integrationConfirm');
    }
}

<?php

namespace Leantime\Domain\Connector\Controllers;

use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\Controller;
use Leantime\Core\Controller\Frontcontroller;
use Leantime\Domain\Connector\Exceptions\ImportStepException;
use Leantime\Domain\Connector\Models\Integration as IntegrationModel;
use Leantime\Domain\Connector\Permissions\ConnectorPermissions;
use Leantime\Domain\Connector\Services\ImportSteps;
use Leantime\Domain\Connector\Services\Integrations as IntegrationService;
use Leantime\Domain\Connector\Services\Providers;
use Symfony\Component\HttpFoundation\Response;

class Integration extends Controller
{
    private Providers $providerService;

    private IntegrationService $integrationService;

    private ImportSteps $importSteps;

    /**
     * Initializes dependencies.
     */
    public function init(
        Providers $providerService,
        IntegrationService $integrationService,
        ImportSteps $importSteps
    ): void {
        $this->providerService = $providerService;
        $this->integrationService = $integrationService;
        $this->importSteps = $importSteps;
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
            return $this->showStep('connector.integrationFields', $provider, fn (): array => $this->importSteps->matchingStep(
                $this->incomingRequest->request->all(),
                $provider,
                $currentIntegration,
                (bool) $this->incomingRequest->query->get('suggest', false)
            ));
        }

        if ($params['step'] == 'sync') {
            return $this->tpl->display('connector.integrationSync');
        }

        if ($params['step'] == 'parse') {
            return $this->showStep('connector.integrationImport', $provider, fn (): array => $this->importSteps->checkStep($this->incomingRequest->request->all(), $provider, $currentIntegration));
        }

        if ($params['step'] == 'import') {
            // Importing writes data, so it only runs from the review step's Confirm form (POST).
            if (! $this->incomingRequest->isMethod('POST')) {
                return Frontcontroller::redirect($provider->stepUrl('connect'));
            }

            return $this->showStep('connector.integrationConfirm', $provider, fn (): array => $this->importSteps->importStep((string) $this->incomingRequest->request->get('importToken', '')));
        }

        return new Response;
    }

    /**
     * Shows a step's page with what the step returned. A step that can't go on (the file or
     * the page changed, nothing left to import) shows its message and starts again from the
     * step it names.
     *
     * @param  string  $template  The page to show.
     * @param  object  $provider  Provider instance.
     * @param  callable(): array<string, mixed>  $step  Returns the page's template variables.
     */
    private function showStep(string $template, object $provider, callable $step): Response
    {
        try {
            $tplVars = $step();
        } catch (ImportStepException $e) {
            $this->tpl->setNotification($this->language->__($e->notificationKey), 'error');

            return Frontcontroller::redirect($provider->stepUrl($e->restartStep, $e->integrationId));
        }

        array_map([$this->tpl, 'assign'], array_keys($tplVars), array_values($tplVars));

        return $this->tpl->display($template);
    }
}

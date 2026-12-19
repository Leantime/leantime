<?php

namespace Leantime\Domain\Api\Controllers;

use Illuminate\Contracts\Container\BindingResolutionException;
use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\Controller;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Domain\Api\Permissions\ApiPermissions;
use Leantime\Domain\Api\Services\Api as ApiService;
use Leantime\Domain\Clients\Services\Clients as ClientService;
use Symfony\Component\HttpFoundation\Response;

/**
 * API-key controller.
 */
class ApiKey extends Controller
{
    private ApiService $apiService;

    private ClientService $clientService;

    /**
     * Initializes dependencies.
     *
     * @throws BindingResolutionException
     */
    public function init(ApiService $apiService, ClientService $clientService): void
    {
        self::dispatch_event('api_key_init', $this);

        $this->apiService = $apiService;
        $this->clientService = $clientService;
    }

    /**
     * Displays the API key edit form.
     *
     * @param  array  $params  Request parameters
     *
     * @throws \Exception
     */
    #[RequiresPermission(ApiPermissions::MANAGE, global: true)]
    public function get(array $params): Response
    {
        $id = (int) ($params['id'] ?? $_GET['id'] ?? 0);
        if ($id <= 0) {
            return $this->tpl->display('errors.error403');
        }

        try {
            $values = $this->apiService->getApiKeyFormValues($id);
        } catch (AuthorizationException) {
            return $this->tpl->display('errors.error403');
        }

        $this->assignTemplateVars($id, $values);

        return $this->tpl->displayPartial('api.apiKey');
    }

    /**
     * Handles API key updates.
     *
     * @param  array  $params  Request parameters
     *
     * @throws \Exception
     */
    #[RequiresPermission(ApiPermissions::MANAGE, global: true)]
    public function post(array $params): Response
    {
        $id = (int) ($params['id'] ?? $_GET['id'] ?? 0);
        if ($id <= 0) {
            return $this->tpl->display('errors.error403');
        }

        try {
            $values = $this->apiService->getApiKeyFormValues($id);
        } catch (AuthorizationException) {
            return $this->tpl->display('errors.error403');
        }

        if (isset($_POST['save'])) {
            if (isset($_POST[session('formTokenName')]) && $_POST[session('formTokenName')] == session('formTokenValue')) {
                try {
                    $this->apiService->updateApiKey($id, $_POST, $_POST['projects'] ?? null);

                    $this->tpl->setNotification($this->language->__('notifications.key_updated'), 'success', 'apikey_updated');
                } catch (AuthorizationException $e) {
                    $this->tpl->setNotification($this->language->__('notification.apikey_update_not_allowed'), 'error');
                }
            } else {
                $this->tpl->setNotification($this->language->__('notification.form_token_incorrect'), 'error');
            }
        }

        $this->assignTemplateVars($id, $values);

        return $this->tpl->displayPartial('api.apiKey');
    }

    /**
     * Assigns common template variables.
     *
     * @throws \Exception
     */
    private function assignTemplateVars(int $id, array $values): void
    {
        $this->apiService->generateFormToken();

        $this->tpl->assign('allProjects', $this->apiService->getAllProjects());
        $this->tpl->assign('roles', $this->apiService->getAssignableRoles());
        $this->tpl->assign('clients', $this->clientService->getAll());
        $this->tpl->assign('values', $values);
        $this->tpl->assign('relations', $this->apiService->getProjectRelationIds($id));
        $this->tpl->assign('status', $this->apiService->getUserStatusOptions());
        $this->tpl->assign('id', $id);
    }
}

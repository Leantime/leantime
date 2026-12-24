<?php

namespace Leantime\Domain\Api\Controllers;

use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\Controller;
use Leantime\Core\Controller\Frontcontroller;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Core\Support\FormToken;
use Leantime\Domain\Api\Permissions\ApiPermissions;
use Leantime\Domain\Api\Services\Api as ApiService;
use Leantime\Domain\Setting\Permissions\SettingPermissions;
use Leantime\Domain\Users\Services\Users as UserService;
use Symfony\Component\HttpFoundation\Response;

/**
 * Handles API key deletion.
 */
class DelAPIKey extends Controller
{
    private UserService $userService;

    private ApiService $apiService;

    private PermissionService $permissionService;

    /**
     * Initializes dependencies.
     */
    public function init(UserService $userService, ApiService $apiService, PermissionService $permissionService): void
    {
        $this->userService = $userService;
        $this->apiService = $apiService;
        $this->permissionService = $permissionService;
    }

    /**
     * Displays the delete API key confirmation.
     *
     * @param  array  $params  Request parameters
     *
     * @throws \Exception
     */
    #[RequiresPermission(ApiPermissions::MANAGE, global: true)]
    public function get(array $params): Response
    {
        $id = (int) ($params['id'] ?? 0);
        if ($id <= 0) {
            return $this->tpl->display('errors.error403');
        }

        $this->tpl->assign('user', $this->userService->getUser($id));
        FormToken::ensure();

        return $this->tpl->display('api.delKey');
    }

    /**
     * Handles API key deletion.
     *
     * @param  array  $params  Request parameters
     *
     * @throws \Exception
     */
    #[RequiresPermission(ApiPermissions::MANAGE, global: true)]
    public function post(array $params): Response
    {
        $id = (int) ($params['id'] ?? 0);
        if ($id <= 0) {
            return $this->tpl->display('errors.error403');
        }

        if (isset($_POST['del'])) {
            if (FormToken::matches($_POST)) {
                try {
                    $this->apiService->deleteApiKey($id);
                    $this->tpl->setNotification($this->language->__('notifications.key_deleted'), 'success', 'apikey_deleted');

                    // The key list lives in company settings, which is a separate permission.
                    if ($this->permissionService->currentUserCan(SettingPermissions::COMPANY_VIEW)) {
                        return Frontcontroller::redirect(BASE_URL.'/setting/editCompanySettings/#apiKeys');
                    }

                    return Frontcontroller::redirect(BASE_URL.'/dashboard/home');
                } catch (AuthorizationException) {
                    $this->tpl->setNotification($this->language->__('notification.apikey_update_not_allowed'), 'error');
                }
            } else {
                $this->tpl->setNotification($this->language->__('notification.form_token_incorrect'), 'error');
            }
        }

        $this->tpl->assign('user', $this->userService->getUser($id));
        FormToken::ensure();

        return $this->tpl->display('api.delKey');
    }
}

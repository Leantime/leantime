<?php

namespace Leantime\Domain\Oauth\Hxcontrollers;

use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\HtmxController;
use Leantime\Domain\Oauth\Services\ConnectedApps as ConnectedAppsService;
use Leantime\Domain\Users\Permissions\UsersPermissions;
use Symfony\Component\HttpFoundation\Response;

/**
 * The "Connected apps" list on the edit user page: the apps of the person being edited.
 *
 *  - GET    /hx/oauth/userConnectedApps/get/{userId}                     the list
 *  - DELETE /hx/oauth/userConnectedApps/disconnect/{userId}?clientId=…   disconnect one app, then the list
 */
class UserConnectedApps extends HtmxController
{
    protected static string $view = 'oauth::partials.connectedApps';

    private ConnectedAppsService $connectedAppsService;

    public function init(ConnectedAppsService $connectedAppsService): void
    {
        $this->connectedAppsService = $connectedAppsService;
    }

    /**
     * List the apps connected to the person's account.
     */
    #[RequiresPermission(UsersPermissions::EDIT, global: true)]
    public function get(): void
    {
        $userId = (int) $this->incomingRequest->query->get('id');

        $this->tpl->assign('connectedApps', $this->connectedAppsService->getConnectedAppsOfUser($userId));
        $this->tpl->assign('appsOfUserId', $userId);
    }

    /**
     * Disconnect one app (DELETE only), then render the updated list.
     */
    #[RequiresPermission(UsersPermissions::EDIT, global: true)]
    public function disconnect(): ?Response
    {
        // State changes only on DELETE, as for the person's own list (ConnectedApps::disconnect).
        if (! $this->incomingRequest->isMethod('DELETE')) {
            return $this->tpl->emptyResponse(405);
        }

        $disconnected = $this->connectedAppsService->disconnectAppOfUser(
            (int) $this->incomingRequest->query->get('id'),
            (string) $this->incomingRequest->query->get('clientId')
        );

        if ($disconnected) {
            $this->tpl->setNotification(__('oauth.notification.disconnected'), 'success');
        } else {
            $this->tpl->setNotification(__('oauth.notification.disconnect_failed'), 'error');
        }

        $this->get();

        return null;
    }
}

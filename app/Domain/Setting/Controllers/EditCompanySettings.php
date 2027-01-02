<?php

namespace Leantime\Domain\Setting\Controllers;

use Leantime\Core\Auth\IdleTimeout;
use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\Controller;
use Leantime\Core\Controller\Frontcontroller;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Core\UI\Theme;
use Leantime\Domain\Api\Services\Api as ApiService;
use Leantime\Domain\Clients\Permissions\ClientsPermissions;
use Leantime\Domain\Clients\Services\Clients as ClientService;
use Leantime\Domain\Notifications\Models\EmailFrequency;
use Leantime\Domain\Notifications\Models\Notification;
use Leantime\Domain\Notifications\Services\Push as PushService;
use Leantime\Domain\Notifications\Services\PushRelay;
use Leantime\Domain\Plugins\Permissions\PluginsPermissions;
use Leantime\Domain\Plugins\Services\Plugins as PluginService;
use Leantime\Domain\Setting\Permissions\SettingPermissions;
use Leantime\Domain\Setting\Services\Setting as SettingService;

class EditCompanySettings extends Controller
{
    private ApiService $APIService;

    private SettingService $settingsSvc;

    private Theme $theme;

    private PushService $pushService;

    private PushRelay $pushRelay;

    private ClientService $clientService;

    private PluginService $pluginService;

    /**
     * init - initialize private variables
     */
    public function init(
        ApiService $APIService,
        SettingService $settingsSvc,
        Theme $theme,
        PushService $pushService,
        PushRelay $pushRelay,
        ClientService $clientService,
        PluginService $pluginService,
    ): void {
        $this->APIService = $APIService;
        $this->settingsSvc = $settingsSvc;
        $this->theme = $theme;
        $this->pushService = $pushService;
        $this->pushRelay = $pushRelay;
        $this->clientService = $clientService;
        $this->pluginService = $pluginService;
    }

    /**
     * get - handle get requests
     */
    #[RequiresPermission(SettingPermissions::COMPANY_VIEW, global: true)]
    public function get($params)
    {
        if (isset($_GET['resetLogo'])) {
            // Resetting the logo is a WRITE, so it must require edit — not the view that gates
            // this GET handler. Matters once view/edit are split to different roles in the admin
            // UI (the seeded matrix grants both to admin+owner, so this is defense-in-depth).
            if (! can('company.settings.edit')) {
                return $this->tpl->display('errors.error403', responseCode: 403);
            }

            $this->settingsSvc->resetLogo();

            return Frontcontroller::redirect(BASE_URL.'/setting/editCompanySettings#details');
        }

        $companySettingsView = $this->settingsSvc->getCompanySettings($this->theme->getLogoUrl());

        $apiKeys = $this->APIService->getAPIKeys();

        $this->tpl->assign('apiKeys', $apiKeys);
        $this->tpl->assign('languageList', $this->language->getLanguageList());
        $this->tpl->assign('companySettings', $companySettingsView['companySettings']);
        // The default client for new projects is picked from the client list; without access to
        // it the field isn't shown (and so isn't saved).
        $this->tpl->assign('clients', can(ClientsPermissions::VIEW) ? $this->clientService->getAll() : null);
        $this->tpl->assign('emailFrequencyChoices', EmailFrequency::choicesFrom(EmailFrequency::COMPANY_MINIMUM));
        $this->tpl->assign('idleTimeoutOptions', IdleTimeout::OPTIONS);
        $this->tpl->assign('notificationCategories', Notification::NOTIFICATION_CATEGORIES);
        $this->tpl->assign('defaultNotificationTypes', $companySettingsView['defaultNotificationTypes']);
        $this->tpl->assign('defaultRelevance', $companySettingsView['defaultRelevance']);
        $this->tpl->assign('pushRelayEnabled', $companySettingsView['pushRelayEnabled']);
        $this->tpl->assign('pushRelayContent', $companySettingsView['pushRelayContent']);
        // The relay only applies where Firebase isn't configured directly (self-hosted).
        $this->tpl->assign('pushDirectConfigured', $this->pushService->sendPath() === 'direct');
        // Without the licensed plugin the relay never sends, so its settings show grayed out.
        $this->tpl->assign('pushRelayAvailable', $this->pushRelay->isAvailable());
        // The Plugins tab is only for people who may manage plugins. It saves to the plugin page, which checks that too.
        $this->tpl->assign('pluginSettings', can(PluginsPermissions::MANAGE) ? [
            // Null where plugins can't be updated at all: there is nothing to switch.
            'autoUpdate' => $this->pluginService->isPluginFolderReadOnly() ? null : $this->pluginService->isAutoUpdateEnabled(),
            'showStorePictures' => $this->pluginService->showsStorePictures(),
        ] : null);
        $this->tpl->assign('relevanceLevels', [
            Notification::RELEVANCE_ALL => 'label.notifications_all_activity',
            Notification::RELEVANCE_MY_WORK => 'label.notifications_my_work',
        ]);

        return $this->tpl->display('setting.editCompanySettings');
    }

    /**
     * post - handle post requests
     */
    #[RequiresPermission(SettingPermissions::COMPANY_EDIT, global: true)]
    public function post($params)
    {
        // An unchecked checkbox posts nothing, so the form sends a marker when the telemetry
        // toggle was rendered; only then does a missing value mean "opted out".
        if (isset($_POST['telemetryToggleShown'])) {
            $params['telemetryActive'] = isset($_POST['telemetryActive']);
        }

        try {
            $saved = $this->settingsSvc->saveCompanySettings($params);
        } catch (ValidationException $e) {
            if (! isset($e->getErrorData()['name'])) {
                throw $e;
            }

            // The page checks this first and keeps the form; this is for a request that didn't.
            $this->tpl->setNotification($this->language->__('notification.enter_company'), 'error');

            return Frontcontroller::redirect(BASE_URL.'/setting/editCompanySettings');
        }

        if ($saved) {
            $this->tpl->setNotification($this->language->__('notifications.company_settings_edited_successfully'), 'success');
        }

        return Frontcontroller::redirect(BASE_URL.'/setting/editCompanySettings');
    }

    /**
     * put - handle put requests
     */
    public function put($params) {}

    /**
     * delete - handle delete requests
     */
    public function delete($params) {}
}

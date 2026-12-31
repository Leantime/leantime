<?php

namespace Leantime\Domain\Plugins\Controllers;

use Illuminate\Contracts\Container\BindingResolutionException;
use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\Controller;
use Leantime\Core\Controller\Frontcontroller;
use Leantime\Domain\Plugins\Permissions\PluginsPermissions;
use Leantime\Domain\Plugins\Services\PluginList;
use Leantime\Domain\Plugins\Services\Plugins as PluginService;
use Symfony\Component\HttpFoundation\Response;

class Myapps extends Controller
{
    private PluginService $pluginService;

    private PluginList $pluginList;

    public function init(PluginService $pluginService, PluginList $pluginList): void
    {
        $this->pluginService = $pluginService;
        $this->pluginList = $pluginList;
        $this->tpl->assign('pluginsReadOnly', $pluginService->isPluginFolderReadOnly());
    }

    /**
     * The "Manage" tab: lists the installed plugins. What can be installed loads after the page
     * ({@see \Leantime\Domain\Plugins\Hxcontrollers\Manage::available()}).
     *
     * @throws BindingResolutionException
     */
    #[RequiresPermission(PluginsPermissions::MANAGE, global: true)]
    public function get(): Response
    {
        $this->tpl->assign('installedPlugins', $this->pluginList->installed());
        $this->tpl->assign('canUseBundleKey', $this->pluginList->canUseBundleKey());
        $this->tpl->assign('showPictures', $this->pluginService->showsStorePictures());
        $this->tpl->assign('pluginProblem', session()->pull('pluginProblem'));

        return $this->tpl->display('plugins.myapps');
    }

    /**
     * Installs, enables, disables or removes a plugin. These change the installation, so they
     * are only accepted as POST.
     *
     * @param  array  $params  Request parameters; one of install/enable/disable/remove/update => plugin id,
     *                         checkUpdates, or pluginSettingsShown (+ autoUpdate and showStorePictures when switched on).
     */
    #[RequiresPermission(PluginsPermissions::MANAGE, global: true)]
    public function post($params): Response
    {
        // The Plugins tab in Company Settings. A switch that is off posts nothing.
        if ($this->incomingRequest->request->has('pluginSettingsShown')) {
            // Not on the form where plugins can't be updated: what was chosen before stays.
            if (! $this->pluginService->isPluginFolderReadOnly()) {
                $this->pluginService->setAutoUpdate($this->incomingRequest->request->has('autoUpdate'));
            }
            $this->pluginService->setShowStorePictures($this->incomingRequest->request->has('showStorePictures'));
            $this->tpl->setNotification(__('notification.plugin_settings_saved'), 'success');

            return Frontcontroller::redirect(BASE_URL.'/setting/editCompanySettings#plugins');
        }

        if ($this->incomingRequest->request->has('checkUpdates')) {
            try {
                ['updates' => $updates, 'failed' => $failed] = $this->pluginService->checkForUpdates();

                if ($failed !== []) {
                    $this->tpl->setNotification(sprintf(__('notification.plugin_updates_check_failed'), implode(', ', $failed)), 'error');
                } else {
                    $this->tpl->setNotification(
                        count($updates) > 0 ? sprintf(__('notification.plugin_updates_found'), count($updates)) : __('notification.plugin_updates_none'),
                        'success'
                    );
                }
            } catch (\Exception $e) {
                $this->tpl->setNotification($e->getMessage(), 'error');
            }

            return Frontcontroller::redirect(BASE_URL.'/plugins/myapps');
        }

        foreach (['install', 'enable', 'disable', 'remove', 'update'] as $action) {
            $id = $this->incomingRequest->request->get($action);

            if (empty($id)) {
                continue;
            }

            try {
                $result = $this->pluginService->performPluginAction($action, $id);

                // The reason stays on the page: it can be long, and says what to do.
                if ($action === 'enable' && ($problem = $this->pluginService->lastEnableProblem((int) $id)) !== null) {
                    session(['pluginProblem' => $problem]);
                    $result = ['notification.plugin_enable_error', 'error'];
                }

                $this->tpl->setNotification(...$result);
            } catch (\Exception $e) {
                $this->tpl->setNotification($e->getMessage(), 'error');
            }

            break;
        }

        return Frontcontroller::redirect(BASE_URL.'/plugins/myapps');
    }
}

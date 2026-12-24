<?php

namespace Leantime\Domain\Plugins\Hxcontrollers;

use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Http\Client\RequestException;
use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\HtmxController;
use Leantime\Domain\Plugins\Permissions\PluginsPermissions;
use Leantime\Domain\Plugins\Services\Plugins as PluginService;

class Details extends HtmxController
{
    protected static string $view = 'plugins::partials.installForm';

    private PluginService $pluginService;

    public function init(
        PluginService $pluginService,
    ): void {
        $this->pluginService = $pluginService;
    }

    /**
     * @throws BindingResolutionException
     */
    #[RequiresPermission(PluginsPermissions::MANAGE, global: true)]
    public function install(): string
    {
        $pluginProps = $this->incomingRequest->request->all()['plugin'];
        $version = $pluginProps['version'];
        unset($pluginProps['version']);

        $pluginModel = $this->pluginService->buildMarketplacePluginFromRequest($pluginProps);

        $this->tpl->assign('plugin', $pluginModel);
        $this->tpl->assign('isBundle', $this->pluginService->isBundle($pluginModel));

        $this->tpl->assign('licenseKeyStored', $this->pluginService->hasStoredLicenseKey((string) $pluginModel->identifier));
        $this->tpl->assign('licenseKeysUrl', $this->pluginService->licenseKeysUrl());

        try {
            $this->pluginService->installMarketplacePlugin($pluginModel, $version);
        } catch (RequestException $e) {
            report($e);

            $this->tpl->assign('formError', $this->withHelp($this->pluginService->parseMarketplaceError($e)));

            return 'plugin-installation';
        } catch (\Exception $e) {
            // Failures after the download (signature check, unzip, file permissions) carry a message
            // meant for the admin; without this they ended in an error response and no message.
            report($e);

            $this->tpl->assign('formError', $this->withHelp($e->getMessage()));

            return 'plugin-installation';
        }

        if ($this->pluginService->isEnabled($pluginModel->identifier)) {
            $this->tpl->assign('formNotification', __('marketplace.updated'));

            return 'plugin-installation';
        }

        $this->tpl->assign('formNotification', sprintf(__('marketplace.installed'), BASE_URL.'/plugins/myapps'));

        return 'plugin-installation';
    }

    /**
     * The install error with a link to its help page when the marketplace can't be reached. Its own
     * refusals say what to do themselves.
     */
    private function withHelp(string $message): string
    {
        return $message === __('notification.marketplace_unreachable')
            ? $message.self::dispatch_filter('problemHelp', '', ['problem' => 'marketplace-unreachable'])
            : $message;
    }
}

<?php

namespace Leantime\Domain\Plugins\Controllers;

use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\Controller;
use Leantime\Domain\Plugins\Exceptions\MarketplaceUnreachableException;
use Leantime\Domain\Plugins\Permissions\PluginsPermissions;
use Leantime\Domain\Plugins\Services\Plugins as PluginService;
use Symfony\Component\HttpFoundation\Response;

class Details extends Controller
{
    private PluginService $pluginService;

    public function init(PluginService $pluginService): void
    {
        $this->pluginService = $pluginService;
    }

    #[RequiresPermission(PluginsPermissions::MANAGE, global: true)]
    public function get(): Response
    {

        if (! $this->incomingRequest->query->has('id')) {
            throw new \Exception('Plugin Identifier is required');
        }

        try {
            $plugin = $this->pluginService->getMarketplacePlugin(
                $this->incomingRequest->query->get('id'),
            );
        } catch (MarketplaceUnreachableException) {
            return $this->tpl->display('plugins.detailsUnreachable', 'blank');
        }

        if (! $plugin) {
            return $this->tpl->display('errors.error404', 'blank');
        }

        $this->tpl->assign('isBundle', $this->pluginService->isBundle($plugin));
        $this->tpl->assign('licenseKeyStored', $this->pluginService->hasStoredLicenseKey((string) $plugin->identifier));
        $this->tpl->assign('licenseKeysUrl', $this->pluginService->licenseKeysUrl());
        $this->tpl->assign('plugin', $plugin);
        $this->tpl->assign('showPictures', $this->pluginService->showsStorePictures());

        return $this->tpl->display('plugins.plugindetails', 'blank');
    }
}

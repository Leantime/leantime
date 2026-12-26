<?php

namespace Leantime\Domain\Plugins\Controllers;

use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Configuration\AppSettings;
use Leantime\Core\Controller\Controller;
use Leantime\Domain\Plugins\Exceptions\MarketplaceUnreachableException;
use Leantime\Domain\Plugins\Models\MarketplacePlugin;
use Leantime\Domain\Plugins\Models\PluginPrices;
use Leantime\Domain\Plugins\Permissions\PluginsPermissions;
use Leantime\Domain\Plugins\Services\Plugins as PluginService;
use Leantime\Domain\Users\Services\Users as UserService;
use Symfony\Component\HttpFoundation\Response;

/**
 * The window about one plugin of the marketplace.
 */
class Details extends Controller
{
    private PluginService $pluginService;

    private UserService $userService;

    private AppSettings $appSettings;

    public function init(PluginService $pluginService, UserService $userService, AppSettings $appSettings): void
    {
        $this->pluginService = $pluginService;
        $this->userService = $userService;
        $this->appSettings = $appSettings;
    }

    #[RequiresPermission(PluginsPermissions::MANAGE, global: true)]
    public function get(): Response
    {

        if (! $this->incomingRequest->query->has('id')) {
            throw new \Exception('Plugin Identifier is required');
        }

        $identifier = (string) $this->incomingRequest->query->get('id');

        // What the marketplace said last time is better than nothing: the name and the first sentence.
        $storeReachable = true;
        try {
            $plugin = $this->pluginService->getMarketplacePlugin($identifier);
        } catch (MarketplaceUnreachableException) {
            $storeReachable = false;
            $plugin = $this->pluginService->knownListing($identifier);

            if ($plugin === null) {
                return $this->tpl->display('plugins.detailsUnreachable', 'blank');
            }
        }

        if (! $plugin) {
            return $this->tpl->display('errors.error404', 'blank');
        }

        // Nothing is loaded without https.
        if (preg_match('#^https://#i', (string) $plugin->imageUrl) !== 1) {
            $plugin->imageUrl = '';
        }

        $people = (int) $this->userService->getNumberOfUsers(activeOnly: true, includeApi: false);
        // Only a web address can be a link here, whatever the marketplace sends.
        $storeUrl = preg_match('#^https?://#i', (string) $plugin->marketplaceUrl) === 1 ? (string) $plugin->marketplaceUrl : '';

        $this->tpl->assign('plugin', $plugin);
        $this->tpl->assign('sentence', MarketplacePlugin::firstSentence((string) $plugin->excerpt));
        $this->tpl->assign('storeReachable', $storeReachable);
        $this->tpl->assign('showPictures', $this->pluginService->showsStorePictures());
        $this->tpl->assign('people', $people);
        $this->tpl->assign('storeUrl', $storeUrl);
        $this->tpl->assign('prices', PluginPrices::fromTiers($plugin->pricingTiers, $people, $storeUrl));
        $this->tpl->assign('pluginsReadOnly', $this->pluginService->isPluginFolderReadOnly());
        $this->tpl->assign('installedFolder', $this->pluginService->installedFolder($identifier));
        $this->tpl->assign('appVersion', $this->appSettings->appVersion);
        $this->tpl->assign('isBundle', $this->pluginService->isBundle($plugin));
        // Until Manage has the key boxes (#4452), "Install it" opens the key box in this window.
        $this->tpl->assign('installsInManage', view()->exists('plugins::partials.manage.installedRow'));
        $this->tpl->assign('licenseKeyStored', $this->pluginService->hasStoredLicenseKey((string) $plugin->identifier));
        $this->tpl->assign('licenseKeysUrl', $this->pluginService->licenseKeysUrl());

        return $this->tpl->display('plugins.plugindetails', 'blank');
    }
}

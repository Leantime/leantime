<?php

namespace Leantime\Domain\Plugins\Hxcontrollers;

use Illuminate\Contracts\Container\BindingResolutionException;
use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\HtmxController;
use Leantime\Domain\Plugins\Exceptions\MarketplaceUnreachableException;
use Leantime\Domain\Plugins\Models\MarketplacePlugin;
use Leantime\Domain\Plugins\Permissions\PluginsPermissions;
use Leantime\Domain\Plugins\Services\Plugins as PluginService;

class Marketplaceplugins extends HtmxController
{
    protected static string $view = 'plugins::partials.pluginlist';

    private PluginService $pluginService;

    public function init(
        PluginService $pluginService,
    ): void {
        $this->pluginService = $pluginService;
    }

    /**
     * The Store tab's list.
     *
     * @throws BindingResolutionException
     */
    #[RequiresPermission(PluginsPermissions::MANAGE, global: true)]
    public function getlist(): void
    {
        $categories = $this->pluginService->getMarketplacePlugins(
            $this->incomingRequest->query->get('page', 1),
            $this->incomingRequest->query->get('search', ''),
        );

        $this->tpl->assign('plugins', $this->pluginService->listEachPluginOnce($categories));
        $this->tpl->assign('showPictures', $this->pluginService->showsStorePictures());
    }

    public function getLatest()
    {
        /** @var MarketplacePlugin[] $plugins */
        $plugins = $this->pluginService->getLatestPluginUpdates(
            $this->incomingRequest->query->get('page', 1),
            $this->incomingRequest->query->get('search', ''),
        );

        $this->tpl->assign('plugins', $plugins);
        $this->tpl->assign('showPictures', $this->pluginService->showsStorePictures());

        return $this->tpl->displayPartial('plugins::partials.latestPlugins');
    }

    public function search(): void {}

    /**
     * When the marketplace doesn't answer, every list here says so instead of failing: a failed
     * htmx request leaves the loading boxes on the page.
     *
     * @param  string  $method
     * @param  array  $parameters
     */
    public function callAction($method, $parameters)
    {
        try {
            return parent::callAction($method, $parameters);
        } catch (MarketplaceUnreachableException) {
            $this->tpl->assign('retryUrl', BASE_URL.'/hx/plugins/marketplaceplugins/'.($method === 'getLatest' ? 'getLatest' : 'getlist'));

            return $this->tpl->displayPartial('plugins::partials.marketplaceUnreachable');
        }
    }
}

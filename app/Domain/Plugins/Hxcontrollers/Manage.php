<?php

namespace Leantime\Domain\Plugins\Hxcontrollers;

use Illuminate\Http\Client\RequestException;
use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\HtmxController;
use Leantime\Domain\Plugins\Exceptions\PluginChangeRefusedException;
use Leantime\Domain\Plugins\Models\InstalledPlugin;
use Leantime\Domain\Plugins\Models\MarketplacePlugin;
use Leantime\Domain\Plugins\Models\PluginProblem;
use Leantime\Domain\Plugins\Permissions\PluginsPermissions;
use Leantime\Domain\Plugins\Services\PluginList;
use Leantime\Domain\Plugins\Services\Plugins as PluginService;
use Symfony\Component\HttpFoundation\Response;

/**
 * The rows on Plugins > Manage. Every action answers with the row it was pressed in.
 *
 * License keys come in with the request body only, and no answer ever holds one.
 */
class Manage extends HtmxController
{
    protected static string $view = 'plugins::partials.manage.available';

    private PluginService $pluginService;

    private PluginList $pluginList;

    public function init(PluginService $pluginService, PluginList $pluginList): void
    {
        $this->pluginService = $pluginService;
        $this->pluginList = $pluginList;
        $this->tpl->assign('pluginsReadOnly', $pluginService->isPluginFolderReadOnly());
    }

    /**
     * "More plugins". Loaded after the page, because it asks the marketplace.
     */
    #[RequiresPermission(PluginsPermissions::MANAGE, global: true)]
    public function available(): Response
    {
        $this->tpl->assign('available', $this->pluginList->available());
        $this->tpl->assign('hasInstalled', $this->pluginList->installed() !== []);
        $this->tpl->assign('showPictures', $this->pluginService->showsStorePictures());

        return $this->tpl->displayPartial('plugins::partials.manage.available');
    }

    /**
     * Installs a plugin and asks whether to turn it on: from the marketplace with a license key, or
     * from a folder someone copied in.
     */
    #[RequiresPermission(PluginsPermissions::MANAGE, global: true)]
    public function install(): Response
    {
        $folder = $this->posted('folder');
        $identifier = $this->posted('identifier');

        try {
            $id = $folder !== ''
                ? (int) $this->pluginService->installPlugin($folder)
                : $this->pluginService->installWithKey($identifier, $this->posted('license'));

            if ($id === 0) {
                throw new \RuntimeException(__('notification.plugin_install_error'));
            }
        } catch (\Throwable $e) {
            // Another request is at it: the page asks how that ended ({@see installed()}).
            if ($identifier !== '' && $e->getMessage() === __('notification.plugin_update_busy')) {
                return $this->tpl->emptyResponse(Response::HTTP_NO_CONTENT);
            }

            $plugin = $folder !== '' ? $this->byHand($folder) : $this->pluginList->listing($identifier);

            return $this->availableRow($plugin, $this->problem($e));
        }

        return $this->newRow($this->pluginList->find($id), $folder !== '' ? '' : $identifier);
    }

    /**
     * Whether a plugin was installed, for when the answer of {@see install()} got lost: its row as it is
     * now, or nothing (204) while it is still being installed.
     */
    #[RequiresPermission(PluginsPermissions::MANAGE, global: true)]
    public function installed(): Response
    {
        $identifier = (string) $this->incomingRequest->query->get('identifier', '');

        if ($this->pluginService->isBeingInstalled($identifier)) {
            return $this->tpl->emptyResponse(Response::HTTP_NO_CONTENT);
        }

        $folder = $this->pluginService->installedFolder($identifier);
        $plugin = $folder === null ? null : collect($this->pluginList->installed())->firstWhere('foldername', $folder);
        if ($plugin !== null) {
            return $this->newRow($plugin, $identifier);
        }

        $listing = $this->pluginList->listing($identifier);

        return $this->availableRow($listing, PluginProblem::notInstalled((string) $listing?->name));
    }

    /**
     * Saves another license key for an installed plugin.
     */
    #[RequiresPermission(PluginsPermissions::MANAGE, global: true)]
    public function changeKey(): Response
    {
        $id = (int) $this->posted('id');

        try {
            $problem = $this->pluginService->changeLicenseKey($id, $this->posted('license'));
        } catch (\Throwable $e) {
            $problem = $this->problem($e);
        }

        $this->tpl->assign('keyProblem', $problem);
        $this->tpl->assign('keySaved', $problem === null);

        return $this->installedRow($this->pluginList->find($id));
    }

    /**
     * "Install again": puts back the files of a plugin that are gone from this server.
     */
    #[RequiresPermission(PluginsPermissions::MANAGE, global: true)]
    public function installAgain(): Response
    {
        $id = (int) $this->posted('id');

        try {
            $this->pluginService->installAgain($id);
            // As after "Turn on": its menu item is there from the next request on.
            $this->tpl->assign('loadAgain', true);
        } catch (\Throwable $e) {
            $this->tpl->assign('keyProblem', $this->problem($e));
        }

        return $this->installedRow($this->pluginList->find($id));
    }

    /**
     * "Turn on".
     */
    #[RequiresPermission(PluginsPermissions::MANAGE, global: true)]
    public function enable(): Response
    {
        $id = (int) $this->posted('id');
        $enabled = false;
        $problem = null;

        try {
            $enabled = $id > 0 && $this->pluginService->enablePlugin($id);
            $problem = $enabled ? null : $this->pluginService->lastEnableProblem($id);
        } catch (\Throwable $e) {
            report($e);
        }

        if (! $enabled) {
            $this->tpl->assign('problem', $problem ?? ['problem' => '', 'message' => __('notification.plugin_enable_error'), 'help' => 'plugin-wont-enable', 'helpUrl' => null, 'accountUrl' => '']);
        }

        // Its menu item isn't there until the next request, so the row asks for itself once more.
        $this->tpl->assign('loadAgain', $enabled);

        return $this->installedRow($this->pluginList->find($id));
    }

    /**
     * One installed plugin's row: after "Not now", and once a plugin is on.
     */
    #[RequiresPermission(PluginsPermissions::MANAGE, global: true)]
    public function row(): Response
    {
        return $this->installedRow($this->pluginList->find((int) $this->incomingRequest->query->get('id', 0)));
    }

    /** A value from the request body, never from the address. */
    private function posted(string $name): string
    {
        $value = $this->incomingRequest->request->all()[$name] ?? '';

        return is_string($value) ? $value : '';
    }

    private function availableRow(InstalledPlugin|MarketplacePlugin|null $plugin, PluginProblem $problem): Response
    {
        if ($plugin === null) {
            return $this->tpl->emptyResponse();
        }

        $this->tpl->assign('plugin', $plugin);
        $this->tpl->assign('problem', $problem);
        $this->tpl->assign('showPictures', $this->pluginService->showsStorePictures());

        return $this->tpl->displayPartial('plugins::partials.manage.availableRow');
    }

    /** The row of a plugin that was just installed. */
    private function newRow(?InstalledPlugin $plugin, string $installedAs): Response
    {
        // Installed again over a plugin that is on (from another window): nothing to ask.
        return $plugin === null || $plugin->enabled ? $this->installedRow($plugin) : $this->questionRow($plugin, $installedAs);
    }

    private function questionRow(InstalledPlugin $plugin, string $installedAs): Response
    {
        $this->tpl->assign('installedAs', $installedAs);
        $this->tpl->assign('plugin', $plugin);
        $this->tpl->assign('note', $this->pluginList->turnOnNote($plugin));
        $this->tpl->assign('showPictures', $this->pluginService->showsStorePictures());

        return $this->tpl->displayPartial('plugins::partials.manage.questionRow');
    }

    private function installedRow(?InstalledPlugin $plugin): Response
    {
        // Deleted in another window: the row goes away.
        if ($plugin === null) {
            return $this->tpl->emptyResponse();
        }

        $this->tpl->assign('plugin', $plugin);
        $this->tpl->assign('showPictures', $this->pluginService->showsStorePictures());

        return $this->tpl->displayPartial('plugins::partials.manage.installedRow');
    }

    /** A plugin folder that isn't installed yet. */
    private function byHand(string $folder): ?InstalledPlugin
    {
        return collect($this->pluginList->available()['byHand'])->first(fn (InstalledPlugin $plugin) => $plugin->foldername === $folder);
    }

    /**
     * What went wrong, in words for the row. A refusal (the marketplace's, or ours) is an answer, not an
     * error, so only the rest is reported.
     */
    private function problem(\Throwable $exception): PluginProblem
    {
        if ($exception instanceof RequestException) {
            return $this->pluginService->installRefusal($exception);
        }

        if (! $exception instanceof PluginChangeRefusedException) {
            report($exception);
        }

        return PluginProblem::because($exception instanceof \Exception ? $exception->getMessage() : __('notification.plugin_install_error'));
    }
}

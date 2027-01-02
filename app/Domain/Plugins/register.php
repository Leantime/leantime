<?php

namespace Leantime\Domain\Plugins;

use Illuminate\Console\Scheduling\Schedule;
use Leantime\Core\Events\EventDispatcher;
use Leantime\Domain\Setting\Services\Setting as SettingsService;
use Leantime\Domain\Users\Services\Users as UsersService;

EventDispatcher::add_event_listener('leantime.core.console.consolekernel.schedule.cron', function ($params): void {

    if (get_class($params['schedule']) !== Schedule::class) {
        return;
    }

    $params['schedule']->call(function (): void {
        /**
         * @var Services\Plugins $pluginsService
         **/
        $pluginsService = app()->make(Services\Plugins::class);

        collect($pluginsService->getAllPlugins(true))
            ->filter(fn ($plugin): bool => $plugin->type === 'marketplace')
            ->filter(fn ($plugin) => $plugin->enabled)
            ->each(function (Models\InstalledPlugin $plugin) use ($pluginsService): void {
                static $instanceId, $numberOfUsers;
                $instanceId ??= app()->make(SettingsService::class)->getCompanyId();
                $numberOfUsers ??= app()->make(UsersService::class)->getNumberOfUsers(activeOnly: true, includeApi: false);

                // validLicense() already disables the plugin and notifies the admins
                // when the marketplace reports the license as invalid.
                $pluginsService->validLicense($plugin);
            });
    })->name('plugins:checkLicense')->daily();

    // New marketplace versions: shown in My Apps and sent to the admins once per version. With
    // automatic updates on (off by default), minor and patch releases are installed too.
    $params['schedule']->call(function (): void {
        app()->make(Services\Plugins::class)->runScheduledUpdates();
    })->name('plugins:checkUpdates')->daily();
});

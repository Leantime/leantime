<?php

namespace Leantime\Core\UI\SideApps;

use Leantime\Core\Auth\Permissions\PermissionService;

/**
 * The apps on the right-hand rail.
 *
 * Core apps are registered in their domain's register.php, plugin apps through
 * {@see \Leantime\Domain\Plugins\Services\Registration::registerSideApp()}. A plugin's
 * register.php only runs while the plugin is enabled, so a disabled plugin has no app here.
 */
class SideAppRegistry
{
    /** @var array<string, SideApp> Keyed by lower-cased id. */
    private array $apps = [];

    /**
     * Add an app. Registering an id again (in any letter case) replaces the earlier definition.
     */
    public function register(SideApp $app): void
    {
        $this->apps[strtolower($app->id)] = $app;
    }

    /**
     * All registered apps in rail order (by `order`, then by registration).
     *
     * @return array<int, SideApp>
     */
    public function all(): array
    {
        $apps = array_values($this->apps);

        // usort is stable: apps with the same order keep their registration order.
        usort($apps, fn (SideApp $first, SideApp $second): int => $first->order <=> $second->order);

        return $apps;
    }

    /**
     * The apps the current user may see, in rail order.
     *
     * @return array<int, SideApp>
     */
    public function visibleToCurrentUser(PermissionService $permissions): array
    {
        return array_values(array_filter(
            $this->all(),
            fn (SideApp $app): bool => ($app->permission === null || $permissions->currentUserCan($app->permission))
                && ($app->visibleWhen === null || ($app->visibleWhen)()),
        ));
    }
}

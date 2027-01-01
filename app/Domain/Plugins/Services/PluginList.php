<?php

namespace Leantime\Domain\Plugins\Services;

use Illuminate\Support\Str;
use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Domain\Menu\Repositories\Menu;
use Leantime\Domain\Plugins\Exceptions\MarketplaceUnreachableException;
use Leantime\Domain\Plugins\Models\InstalledPlugin;
use Leantime\Domain\Plugins\Models\MarketplacePlugin;
use Leantime\Domain\Plugins\Permissions\PluginsPermissions;
use Leantime\Domain\Widgets\Services\Widgets;

/**
 * The two lists on Plugins > Manage: what is installed, and what can be installed.
 *
 * For that page only, so nothing here is @api. Installing, turning on and deleting are in
 * {@see Plugins}.
 */
class PluginList
{
    /**
     * What turning on a plugin changes for other people, said before it is turned on:
     * marketplace identifier (lower case) => language key.
     */
    private const TURN_ON_NOTES = [
        'leantime_advancedauth' => 'text.plugin_turn_on_changes_sign_in',
        'leantime_caldav' => 'text.plugin_turn_on_opens_calendar',
        'leantime_mcpserver' => 'text.plugin_turn_on_allows_assistants',
    ];

    /** Never part of a bundle, so "Install all" skips it and it comes last: marketplace identifiers (lower case). */
    private const NEVER_IN_BUNDLES = ['leantime_sponsorleantime'];

    public function __construct(
        private Plugins $plugins,
        private Menu $menu,
        private Widgets $widgets,
    ) {}

    /**
     * The installed plugins by name, each with the place where people find it and whether its files are there.
     *
     * @return array<int, InstalledPlugin>
     */
    #[RequiresPermission(PluginsPermissions::MANAGE, global: true)]
    public function installed(): array
    {
        $plugins = $this->withPlainText($this->plugins->withDisplayNames($this->plugins->getAllPlugins() ?: []));

        $new = $this->plugins->neverTurnedOn(array_values(array_filter(array_map(fn (InstalledPlugin $plugin): int => (int) ($plugin->id ?? 0), $plugins))));

        foreach ($plugins as $plugin) {
            $plugin->filesMissing = $this->plugins->areFilesMissing($plugin);
            $plugin->neverTurnedOn = ! $plugin->enabled && in_array((int) ($plugin->id ?? 0), $new, true);
            $plugin->turnOnNote = $plugin->enabled ? null : $this->turnOnNote($plugin);
            $plugin->place = $plugin->enabled && $plugin->compatible !== false && ! $plugin->filesMissing ? $this->placeOf((string) $plugin->foldername) : null;
        }

        return $plugins;
    }

    /**
     * One installed plugin, as {@see installed()} lists it.
     */
    #[RequiresPermission(PluginsPermissions::MANAGE, global: true)]
    public function find(int $id): ?InstalledPlugin
    {
        return collect($this->installed())->first(fn (InstalledPlugin $plugin): bool => (int) ($plugin->id ?? 0) === $id);
    }

    /**
     * What can be installed: plugins someone copied into the plugin folder, and the marketplace's
     * plugins that aren't installed. Bundles are left out, there is nothing to install for them. Nothing
     * where plugins can only be turned on and off.
     *
     * @return array{byHand: array<int, InstalledPlugin>, store: array<int, MarketplacePlugin>, unreadable: array<int, string>, storeReachable: bool}
     */
    #[RequiresPermission(PluginsPermissions::MANAGE, global: true)]
    public function available(): array
    {
        if ($this->plugins->isPluginFolderReadOnly()) {
            return ['byHand' => [], 'store' => [], 'unreadable' => [], 'storeReachable' => true];
        }

        // First: it also refreshes the names the other plugins are shown with.
        try {
            $listings = collect($this->plugins->getMarketplacePlugins(1))
                ->flatMap(fn (array $category) => $category['plugins'])
                ->reject(fn (MarketplacePlugin $plugin): bool => (string) $plugin->identifier === '' || $this->plugins->isBundle($plugin));
        } catch (MarketplaceUnreachableException) {
            $listings = null;
        }

        $byHand = $this->plugins->discoverNewPlugins();
        $installed = $this->plugins->getAllPlugins() ?: [];
        $unreadable = $this->plugins->unreadablePluginFolders([...array_values($installed), ...array_values($byHand)]);

        $identifier = fn (InstalledPlugin $plugin): string => Str::lower($this->plugins->marketplaceIdentifier($plugin));
        $installedIdentifiers = array_map($identifier, $this->plugins->withDisplayNames($installed));

        // A marketplace archive that is in the folder already (left by an earlier version, or unzipped
        // by hand) needs its key, so it is listed with a key box while the marketplace can be asked.
        $byHand = array_filter(
            $this->plugins->withDisplayNames($byHand),
            fn (InstalledPlugin $plugin): bool => $plugin->format !== 'phar' || $listings === null || ! $listings->has($identifier($plugin))
        );

        return [
            'byHand' => $this->withPlainText($byHand),
            // By name, and what no bundle includes comes last.
            'store' => collect($this->withPlainText($listings === null ? [] : $listings->except([...$installedIdentifiers, ...array_map($identifier, $byHand)])->all()))
                ->sortBy(fn (MarketplacePlugin $plugin): bool => self::isNeverInBundles((string) $plugin->identifier))
                ->values()
                ->all(),
            'unreadable' => $unreadable,
            'storeReachable' => $listings !== null,
        ];
    }

    /**
     * Whether no bundle includes this plugin of the marketplace: it needs its own key.
     */
    public static function isNeverInBundles(string $identifier): bool
    {
        return in_array(Str::lower($identifier), self::NEVER_IN_BUNDLES, true);
    }

    /**
     * Whether a bundle's key has a use: two or more plugins can be installed. It goes by what the marketplace
     * listed last, so the page doesn't wait for it. Not known yet counts as yes: {@see available()} tells.
     */
    #[RequiresPermission(PluginsPermissions::MANAGE, global: true)]
    public function canUseBundleKey(): bool
    {
        $listings = collect($this->plugins->knownListings())->reject(fn (MarketplacePlugin $plugin): bool => $this->plugins->isBundle($plugin));
        $installed = array_map(fn (InstalledPlugin $plugin): string => Str::lower($this->plugins->marketplaceIdentifier($plugin)), $this->plugins->getAllPlugins() ?: []);

        return ! $this->plugins->isPluginFolderReadOnly() && ($listings->isEmpty() || $listings->except($installed)->count() > 1);
    }

    /**
     * One plugin of the marketplace, as {@see available()} lists it, without asking the marketplace
     * again. With an emptied cache only its identifier is known, which is enough to try once more.
     */
    #[RequiresPermission(PluginsPermissions::MANAGE, global: true)]
    public function listing(string $identifier): ?MarketplacePlugin
    {
        if (preg_match('/^[A-Za-z0-9_-]+$/', $identifier) !== 1) {
            return null;
        }

        $listing = $this->plugins->knownListing($identifier);
        if ($listing === null) {
            $listing = new MarketplacePlugin;
            $listing->identifier = $identifier;
            $listing->name = Str::headline(Str::after($identifier, '_'));
        }

        return $this->withPlainText([$listing])[0];
    }

    /**
     * What turning on this plugin changes for other people; null when there is nothing to say.
     */
    private function turnOnNote(InstalledPlugin $plugin): ?string
    {
        $key = self::TURN_ON_NOTES[Str::lower($this->plugins->marketplaceIdentifier($plugin))] ?? null;

        return $key === null ? null : (string) __($key);
    }

    /**
     * The same plugins by name, with their marketplace HTML as plain text. Everything is escaped
     * again where it is shown.
     *
     * @template T of InstalledPlugin|MarketplacePlugin
     *
     * @param  array<T>  $plugins
     * @return array<int, T>
     */
    private function withPlainText(array $plugins): array
    {
        return collect($plugins)
            ->map(function (InstalledPlugin|MarketplacePlugin $plugin): InstalledPlugin|MarketplacePlugin {
                $plugin->name = trim(html_entity_decode(strip_tags((string) $plugin->name), ENT_QUOTES | ENT_HTML5));

                if ($plugin instanceof MarketplacePlugin) {
                    $plugin->excerpt = MarketplacePlugin::firstSentence((string) $plugin->excerpt);
                } else {
                    $plugin->description = MarketplacePlugin::firstSentence((string) ($plugin->description ?? ''));
                }

                return $plugin;
            })
            ->sortBy(fn (InstalledPlugin|MarketplacePlugin $plugin) => Str::lower((string) $plugin->name), SORT_NATURAL)
            ->values()
            ->all();
    }

    /**
     * Where a plugin is in Leantime, read from the menu item or the My Work widget it adds. So it is
     * right in every language, and nobody has to keep a list.
     *
     * @return array{path: array<int, string>, url: string|null}|null
     */
    private function placeOf(string $folder): ?array
    {
        $plain = fn (string $name): string => Str::lower(str_replace(['-', '_'], '', $name));
        // The menu item names its plugin as module, or its page's address starts with it.
        $isThisPlugin = fn (string ...$names): bool => in_array($plain($folder), array_map($plain, $names), true);
        $firstPart = fn (string $address): string => (string) (explode('/', ltrim($address, '/'))[0]);

        foreach ($this->menu->listItems() as $item) {
            if (! $isThisPlugin($item['module'], $firstPart($item['href'])) || $item['title'] === '') {
                continue;
            }

            return match ($item['menu']) {
                'personal' => ['path' => [__('popover.my_work'), $item['title']], 'url' => BASE_URL.$item['href']],
                'company' => ['path' => [__('popover.company'), $item['title']], 'url' => BASE_URL.$item['href']],
                default => ['path' => array_values(array_filter([__('label.any_project'), $item['group'], $item['title']])), 'url' => null],
            };
        }

        foreach ($this->widgets->availableWidgets as $widget) {
            $address = Str::after((string) ($widget->widgetUrl ?? ''), BASE_URL);
            if ($isThisPlugin($firstPart((string) preg_replace('#^/?hx/#', '', $address)))) {
                return ['path' => [__('popover.my_work'), trim(strip_tags(__('menu.sidemenu_home')))], 'url' => BASE_URL.'/dashboard/home'];
            }
        }

        return null;
    }
}

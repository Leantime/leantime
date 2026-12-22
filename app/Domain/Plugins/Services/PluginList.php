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

    public function __construct(
        private Plugins $plugins,
        private Menu $menu,
        private Widgets $widgets,
    ) {}

    /**
     * The installed plugins by name, each with the place where people find it.
     *
     * @return array<int, InstalledPlugin>
     */
    #[RequiresPermission(PluginsPermissions::MANAGE, global: true)]
    public function installed(): array
    {
        $plugins = $this->withPlainText($this->plugins->withDisplayNames($this->plugins->getAllPlugins() ?: []));

        foreach ($plugins as $plugin) {
            $plugin->place = $plugin->enabled && $plugin->compatible !== false ? $this->placeOf((string) $plugin->foldername) : null;
        }

        return $plugins;
    }

    /**
     * One installed plugin, as {@see installed()} lists it.
     */
    #[RequiresPermission(PluginsPermissions::MANAGE, global: true)]
    public function find(int $id): ?InstalledPlugin
    {
        return collect($this->installed())->first(fn (InstalledPlugin $plugin) => (int) ($plugin->id ?? 0) === $id);
    }

    /**
     * What can be installed: plugins someone copied into the plugin folder, and the marketplace's
     * plugins that aren't installed. Bundles are left out, there is nothing to install for them.
     *
     * @return array{byHand: array<int, InstalledPlugin>, store: array<int, MarketplacePlugin>, unreadable: array<int, string>, storeReachable: bool}
     */
    #[RequiresPermission(PluginsPermissions::MANAGE, global: true)]
    public function available(): array
    {
        // First: it also refreshes the names the other plugins are shown with.
        try {
            $listings = collect($this->plugins->getMarketplacePlugins(1))
                ->flatMap(fn (array $category) => $category['plugins'])
                ->reject(fn (MarketplacePlugin $plugin) => (string) $plugin->identifier === '' || $this->plugins->isBundle($plugin));
        } catch (MarketplaceUnreachableException) {
            $listings = null;
        }

        $byHand = $this->plugins->discoverNewPlugins();
        $installed = $this->plugins->getAllPlugins() ?: [];
        $unreadable = $this->plugins->unreadablePluginFolders([...array_values($installed), ...array_values($byHand)]);

        $identifier = fn (InstalledPlugin $plugin): string => Str::lower($plugin->getIdentifier());
        $installedIdentifiers = array_map($identifier, $this->plugins->withDisplayNames($installed));

        // A marketplace archive that is in the folder already (left by an earlier version, or unzipped
        // by hand) needs its key, so it is listed with a key box while the marketplace can be asked.
        $byHand = array_filter(
            $this->plugins->withDisplayNames($byHand),
            fn (InstalledPlugin $plugin) => $plugin->format !== 'phar' || $listings === null || ! $listings->has($identifier($plugin))
        );

        return [
            'byHand' => $this->withPlainText($byHand),
            'store' => $this->withPlainText($listings === null ? [] : $listings->except([...$installedIdentifiers, ...array_map($identifier, $byHand)])->all()),
            'unreadable' => $unreadable,
            'storeReachable' => $listings !== null,
        ];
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
    public function turnOnNote(InstalledPlugin $plugin): ?string
    {
        $key = self::TURN_ON_NOTES[Str::lower($plugin->getIdentifier())] ?? null;

        return $key === null ? null : (string) __($key);
    }

    /**
     * The first sentence of a marketplace text, as plain text.
     */
    public static function firstSentence(string $html): string
    {
        // A space for every tag, so "<p>One.</p><p>Two.</p>" keeps its words apart.
        $text = html_entity_decode(strip_tags(str_replace('<', ' <', $html)), ENT_QUOTES | ENT_HTML5);
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        // A full stop inside a name or number ("SAML 2.0 and more") doesn't end a sentence.
        return preg_match('/^.+?[.!?](?=\s+\p{Lu})/u', $text, $sentence) === 1
            ? $sentence[0]
            : Str::limit($text, 200, '…', preserveWords: true);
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
            ->map(function (InstalledPlugin|MarketplacePlugin $plugin) {
                $plugin->name = trim(html_entity_decode(strip_tags((string) $plugin->name), ENT_QUOTES | ENT_HTML5));

                if ($plugin instanceof MarketplacePlugin) {
                    $plugin->excerpt = self::firstSentence((string) $plugin->excerpt);
                } else {
                    $plugin->description = self::firstSentence((string) ($plugin->description ?? ''));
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

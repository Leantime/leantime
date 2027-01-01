<?php

namespace Leantime\Domain\Plugins\Services;

use Exception;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Configuration\AppSettings;
use Leantime\Core\Configuration\Environment as EnvironmentCore;
use Leantime\Core\Events\DispatchesEvents;
use Leantime\Core\Events\EventDispatcher;
use Leantime\Core\Plugins\PluginCompatibility;
use Leantime\Domain\Auth\Models\Roles;
use Leantime\Domain\Notifications\Services\Notifications;
use Leantime\Domain\Plugins\Events\PluginDisabled;
use Leantime\Domain\Plugins\Events\PluginEnabled;
use Leantime\Domain\Plugins\Events\PluginInstalled;
use Leantime\Domain\Plugins\Exceptions\MarketplaceUnreachableException;
use Leantime\Domain\Plugins\Exceptions\PluginChangeRefusedException;
use Leantime\Domain\Plugins\Models\InstalledPlugin;
use Leantime\Domain\Plugins\Models\MarketplacePlugin;
use Leantime\Domain\Plugins\Models\PluginProblem;
use Leantime\Domain\Plugins\Permissions\PluginsPermissions;
use Leantime\Domain\Plugins\Repositories\Plugins as PluginRepository;
use Leantime\Domain\Plugins\Support\PluginLock;
use Leantime\Domain\Setting\Services\Setting as SettingsService;
use Leantime\Domain\Users\Services\Users as UsersService;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * @api
 */
class Plugins
{
    use DispatchesEvents;

    /**
     * Properties accepted from the request when building a MarketplacePlugin for install.
     * A positive allowlist (fail-closed): the security-sensitive control fields `type` and
     * `marketplaceUrl` are deliberately absent so they can't be mass-assigned from client input,
     * and `version` is intentionally excluded because the caller handles it separately. Everything
     * here is benign marketplace descriptor/display data carried by the install round-trip.
     */
    private const MARKETPLACE_INSTALL_PROPS = [
        'identifier',
        'license',
        'name',
        'excerpt',
        'description',
        'imageUrl',
        'icon',
        'vendorDisplayName',
        'vendorId',
        'marketplaceId',
        'compatibility',
        'categories',
        'tags',
        'rating',
        'reviewCount',
    ];

    private string $pluginDirectory = ROOT.'/../app/Plugins/';

    /**
     * Plugin types
     * custom: Plugin is loaded as a folder, available under discover plugins
     * system: Plugin is defined in config and loaded on start. Cannot delete, or disable plugin
     * marketplace: Plugin comes from maarketplace.
     */
    private array $pluginTypes = [
        'custom' => 'custom',
        'system' => 'system',
        'marketplace' => 'marketplace',
    ];

    /**
     * Plugin formats
     * phar: Phar plugins (only from marketplace)
     * folder: Folder plugins
     */
    private array $pluginFormat = [
        'phar' => 'phar',
        'folder' => 'phar',
    ];

    public string $marketplaceUrl;

    private int $timeout = 60;

    /**
     * Why the marketplace refused a plugin's license in this request: plugin id => problem.
     *
     * @var array<int, PluginProblem>
     */
    private array $licenseProblems = [];

    /** Why the last {@see enablePlugin()} didn't turn the plugin on, when that is known. */
    private ?PluginProblem $enableProblem = null;

    /** The id of the plugin the last {@see installMarketplacePlugin()} installed. */
    private ?int $installedPluginId = null;

    /** Whether the last {@see removePlugin()} could not run the plugin's own clean-up, so its data may still be there. */
    private bool $dataLeftBehind = false;

    /** Why the key saved by the last {@see changeLicenseKey()} is not in use here after all; null when it is. */
    private ?PluginProblem $keyChangeProblem = null;

    /** Whether the last {@see removePlugin()} could not release the license: the marketplace didn't answer. */
    private bool $licenseStillInUse = false;

    /** Set while someone turns a plugin on that is off: they see the reason, so nobody is notified. */
    private bool $enablingByHand = false;

    /** Where the running marketplace install is (prepare, download, unpack, load, record), for its result report. */
    private string $installStage = 'prepare';

    /**
     * Who started the install or update in progress: "manual" (an administrator) or "auto" (the
     * scheduled automatic update). Reported to the marketplace with the install result.
     */
    private string $installTrigger = 'manual';

    /** The setting that says a plugin was never turned on, followed by the plugin's id. */
    private const NEVER_TURNED_ON = 'plugins.neverTurnedOn.';

    /** Seconds an install may take. */
    private const INSTALL_SECONDS = 300;

    /** Seconds to wait for a list or details that someone is looking at a loading page for. */
    private const BROWSE_TIMEOUT = 20;

    /** The command that starts PHP here, once it was looked for; empty when there is none. */
    private ?string $phpCommand = null;

    /** Redirect hops followed when downloading a marketplace archive. */
    private const MAX_DOWNLOAD_REDIRECTS = 5;

    /**
     * @throws BindingResolutionException
     **/
    public function __construct(
        private PluginRepository $pluginRepository,
        private EnvironmentCore $config,
        private SettingsService $settingsService,
        private UsersService $usersService,
        private AppSettings $appSettings,
        private PluginArchive $pluginArchive,
        private PluginCompatibility $compatibility,
    ) {
        $this->marketplaceUrl = rtrim($config->marketplaceUrl, '/');
        // $this->marketplaceUrl = 'https://marketplace.leantime.test';
    }

    /**
     * HTTP client for marketplace calls that decide what code gets installed (update checks):
     * certificate-verified, unlike {@see httpClient()} used for browsing, and never redirected.
     */
    protected function verifiedHttpClient()
    {
        // These calls carry the stored license keys (POST body, X-License-Key). A redirect could
        // hand them to another host, so none is followed: a redirected check counts as unanswered.
        return Http::timeout($this->timeout)->withoutRedirecting();
    }

    protected function httpClient()
    {

        return Http::withoutVerifying()->timeout($this->timeout);

    }

    /**
     * Retrieves all plugins, optionally filtering only the enabled ones.
     *
     * @param  bool  $enabledOnly  If set to true, only enabled plugins will be returned.
     * @return false|array<InstalledPlugin> Returns an array of all plugins or false if an error occurs.
     *
     * @api
     */
    #[RequiresPermission(PluginsPermissions::MANAGE, global: true)]
    public function getAllPlugins(bool $enabledOnly = false): false|array
    {
        try {
            $installedPlugins = $this->pluginRepository->getAllPlugins($enabledOnly);
        } catch (\Exception) {
            $installedPlugins = [];
        }

        return $this->buildPluginList($installedPlugins, $enabledOnly);
    }

    /**
     * Decorates installed plugins with marketplace data and adds the system plugins from config.
     *
     * @param  array<InstalledPlugin>  $installedPlugins  Plugins read from the database.
     * @param  bool  $enabledOnly  Whether only enabled plugins were requested (passed to the filter).
     * @return array<InstalledPlugin> Plugins keyed by folder name.
     */
    private function buildPluginList(array $installedPlugins, bool $enabledOnly): array
    {
        $installedPluginsById = [];
        $availableUpdates = $this->getAvailableUpdates();
        $renewalUpdates = $this->getRenewalUpdates();

        // Build array with pluginId as $key
        foreach ($installedPlugins as &$plugin) {

            /** @var array<MarketplacePlugin> */
            $marketplacePluginCache = Cache::store('installation')->get('plugins.marketplacePluginsFlat', false);

            $plugin->type = $plugin->format === $this->pluginFormat['phar']
                ? $plugin->type = $this->pluginTypes['marketplace']
                : $plugin->type = $this->pluginTypes['custom'];

            // Make installed plugins pretty
            $pluginIdentifier = Str::replace('/', '_', Str::lower($plugin->name));
            if ($marketplacePluginCache && isset($marketplacePluginCache[$pluginIdentifier])) {
                $plugin->identifier = $marketplacePluginCache[$pluginIdentifier]->identifier;
                $plugin->name = $marketplacePluginCache[$pluginIdentifier]->name;
                $plugin->imageUrl = $marketplacePluginCache[$pluginIdentifier]->imageUrl;
                $plugin->description = $marketplacePluginCache[$pluginIdentifier]->excerpt;
                $plugin->vendorDisplayName = $marketplacePluginCache[$pluginIdentifier]->vendorDisplayName;
                $plugin->vendorId = $marketplacePluginCache[$pluginIdentifier]->vendorId;
                $plugin->vendorEmail = $marketplacePluginCache[$pluginIdentifier]->vendorEmail;
            }
            $this->applyCompatibility($plugin);
            $update = $availableUpdates[$plugin->foldername] ?? null;
            if (is_string($update) && version_compare($update, (string) $plugin->version, '>')) {
                $plugin->availableUpdate = $update;
            }
            $renewal = $renewalUpdates[$plugin->foldername] ?? null;
            if ($renewal !== null && version_compare(ltrim($renewal['version'], 'v'), ltrim((string) $plugin->version, 'v'), '>')) {
                $plugin->renewalUpdate = $renewal['version'];
                $plugin->updatesEndedOn = $renewal['endedOn'];
                $plugin->renewUrl = $this->marketplaceUrl.'/my-account/subscriptions/';
            }
            // A folder that was installed twice has two rows. The first one counts, as it does for updates,
            // and the plugin runs as soon as one of them is on.
            if (isset($installedPluginsById[$plugin->foldername])) {
                $installedPluginsById[$plugin->foldername]->enabled = $installedPluginsById[$plugin->foldername]->enabled || $plugin->enabled;

                continue;
            }
            $installedPluginsById[$plugin->foldername] = $plugin;

        }

        // Gets plugins from the config, which are automatically enabled
        if (isset($this->config->plugins)) {
            $configplugins = explode(',', $this->config->plugins);
            collect($configplugins)
                ->filter(fn ($plugin): bool => ! empty($plugin))
                ->each(function ($plugin) use (&$installedPluginsById): void {

                    try {
                        $pluginModel = $this->createPluginFromComposer($plugin);

                        $installedPluginsById[$plugin] ??= $pluginModel;
                        $installedPluginsById[$plugin]->enabled = true;
                        $installedPluginsById[$plugin]->type = $this->pluginTypes['system'];
                    } catch (Exception $e) {
                        report($e);
                    }
                });
        }

        /**
         * Filters array of plugins from database and config before returning
         *
         * @var array $allPlugins
         */
        $allPlugins = self::dispatch_filter('beforeReturnAllPlugins', $installedPluginsById, ['enabledOnly' => $enabledOnly], 'getAllPlugins');

        return $allPlugins;
    }

    /**
     * The same plugins with the name, image and text people know them by, for the plugin page.
     *
     * A plugin that still carries its package name ("acme/note-taker") gets its marketplace
     * listing: found by the package name, or by the product id in its composer.json when the two are
     * spelled differently. Without a listing the package name is made readable ("Note Taker").
     *
     * For display only: everything else (console commands, marketplace calls) uses the package name.
     *
     * Not @api: only the plugin page needs it.
     *
     * @param  array<InstalledPlugin>  $plugins
     * @return array<InstalledPlugin>
     */
    public function withDisplayNames(array $plugins): array
    {
        /** @var array<string, MarketplacePlugin> $listings */
        $listings = Cache::store('installation')->get('plugins.marketplacePluginsFlat', []) ?: [];

        foreach ($plugins as $plugin) {
            if (! str_contains((string) $plugin->name, '/')) {
                continue;
            }

            $listing = null;
            if ($listings !== []) {
                $listing = $listings[Str::lower(Str::replace('/', '_', $plugin->name))]
                    ?? $listings[Str::lower($this->marketplaceIdentifier($plugin))]
                    ?? null;
            }

            if ($listing === null) {
                $plugin->name = self::readablePackageName($plugin->name);

                continue;
            }

            $plugin->identifier = (string) $listing->identifier;
            $plugin->name = (string) $listing->name;
            $plugin->imageUrl = (string) $listing->imageUrl;
            $plugin->description = (string) $listing->excerpt;
            $plugin->vendorDisplayName = (string) $listing->vendorDisplayName;
            $plugin->vendorId = $listing->vendorId;
            $plugin->vendorEmail = (string) $listing->vendorEmail;
        }

        return $plugins;
    }

    /**
     * A plugin as the marketplace last listed it, without asking it again. Null when it isn't listed.
     *
     * Not @api: only the plugin page needs it.
     */
    #[RequiresPermission(PluginsPermissions::MANAGE, global: true)]
    public function knownListing(string $identifier): ?MarketplacePlugin
    {
        $listing = $this->knownListings()[Str::lower($identifier)] ?? null;

        return $listing instanceof MarketplacePlugin ? clone $listing : null;
    }

    /**
     * What the marketplace listed last, without asking it again. Empty when that isn't known.
     *
     * Not @api: only the plugin page needs it.
     *
     * @return array<string, MarketplacePlugin> By identifier in lower case.
     */
    #[RequiresPermission(PluginsPermissions::MANAGE, global: true)]
    public function knownListings(): array
    {
        return Cache::store('installation')->get('plugins.marketplacePluginsFlat', []) ?: [];
    }

    /**
     * "acme/note-taker" or "acme/noteTaker" as "Note Taker".
     */
    private static function readablePackageName(string $packageName): string
    {
        $words = preg_split('/[-_.\s]+|(?<=[a-z0-9])(?=[A-Z])/', Str::after($packageName, '/'), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return $words === [] ? $packageName : implode(' ', array_map(Str::ucfirst(...), $words));
    }

    /**
     * What sits in the plugin folder without being a plugin Leantime can read: a folder that is
     * none of the given plugins, or a package that was not unzipped. Only someone adding a plugin
     * by hand has these.
     *
     * Not @api: only the plugin page needs it.
     *
     * @param  array<InstalledPlugin>  $readablePlugins  Every installed and downloaded plugin.
     * @return array<int, string> File and folder names.
     */
    public function unreadablePluginFolders(array $readablePlugins): array
    {
        $readable = array_map(fn (InstalledPlugin $plugin) => Str::lower((string) $plugin->foldername), $readablePlugins);

        return collect(scandir($this->pluginDirectory) ?: [])
            // Dot folders (.git) and the folder macOS adds to a zip are never meant as plugins.
            ->reject(fn (string $entry): bool => str_starts_with($entry, '.') || $entry === '__MACOSX')
            ->filter(fn (string $entry): bool => is_dir($this->pluginDirectory.$entry)
                ? ! in_array(Str::lower($entry), $readable, true)
                // A package left next to the folder it was unzipped to is fine.
                : preg_match('/^(.+)\.(zip|phar)$/', Str::lower($entry), $package) === 1 && ! in_array($package[1], $readable, true))
            ->values()
            ->all();
    }

    /**
     * @throws BindingResolutionException
     *
     * @api
     */
    public function isEnabled($pluginFolder): bool
    {
        $plugins = $this->getEnabledPlugins();

        foreach ($plugins as $plugin) {
            if (strtolower($plugin->foldername) == strtolower($pluginFolder)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns the enabled plugins (database plus system plugins from config), cached.
     *
     * Only plugins that support this Leantime version are returned: everything that loads plugin
     * code (register files, routes, views, the console) goes through here, so an incompatible
     * plugin stays enabled in the database but is not loaded. Administrators are told once.
     *
     * A failing plugin-table query is never cached as "no plugins": the next call retries. Web
     * requests keep running without user plugins in that case; callers that must not silently run
     * without them (the console scheduler) pass $failOnDatabaseError to get the exception instead.
     *
     * @param  bool  $failOnDatabaseError  Rethrow a failing plugin-table query instead of falling back.
     * @return array|false|mixed
     *
     * @throws BindingResolutionException
     * @throws \Exception When the plugin table cannot be read and $failOnDatabaseError is true.
     *
     * @api
     */
    #[RequiresPermission(PluginsPermissions::MANAGE, global: true)]
    public function getEnabledPlugins(bool $failOnDatabaseError = false): mixed
    {

        // Keyed by the Leantime version: after a core update the list is rebuilt, so plugins that
        // don't support the new version drop out on the first request.
        $cacheKey = $this->enabledPluginsCacheKey();

        if (Cache::store('installation')->has($cacheKey) && $this->config->debug === false) {
            $enabledPlugins = static::dispatch_filter('beforeReturnCachedPlugins', Cache::store('installation')->get($cacheKey), ['enabledOnly' => true]);

            return $enabledPlugins;
        }

        try {
            $installedPlugins = $this->pluginRepository->getAllPlugins(true);
        } catch (\Exception $e) {
            if ($failOnDatabaseError) {
                throw $e;
            }

            Log::error('Could not read enabled plugins, continuing without user plugins: '.$e->getMessage());

            return self::dispatch_filter(
                hook: 'beforeReturnCachedPlugins',
                payload: $this->buildPluginList([], true),
                available_params: ['enabledOnly' => true]);
        }

        Cache::store('installation')->set($cacheKey, $this->withoutIncompatible($this->buildPluginList($installedPlugins, true)));

        /**
         * Filters session array of enabled plugins before returning
         */
        return self::dispatch_filter(
            hook: 'beforeReturnCachedPlugins',
            payload: Cache::store('installation')->get($cacheKey),
            available_params: ['enabledOnly' => true]);

    }

    /**
     * @return InstalledPlugin[]
     *
     * @throws BindingResolutionException
     *
     * @api
     */
    #[RequiresPermission(PluginsPermissions::MANAGE, global: true)]
    public function discoverNewPlugins(): array
    {
        $this->clearCache();

        $installedPluginNames = array_map(fn ($plugin) => $plugin->foldername, $this->getAllPlugins());
        $scanned_directory = array_diff(scandir($this->pluginDirectory), ['..', '.']);

        $newPlugins = collect($scanned_directory)
            ->filter(fn ($directory): bool => is_dir("{$this->pluginDirectory}/{$directory}") && ! array_search($directory, $installedPluginNames))
            ->map(function ($directory): ?InstalledPlugin {
                try {
                    return $this->createPluginFromComposer($directory);
                } catch (\Exception $e) {
                    Log::warning("Can't create plugin from composer");
                    Log::warning($e);

                    return null;
                }
            })
            ->filter()->all();

        return $newPlugins;
    }

    public function createPluginFromComposer(string $pluginFolder, string $license_key = ''): InstalledPlugin
    {
        $pluginPath = Str::finish($this->pluginDirectory, DIRECTORY_SEPARATOR).Str::finish($pluginFolder, DIRECTORY_SEPARATOR);

        if (file_exists($composerPath = $pluginPath.'composer.json')) {
            $format = 'folder';
        } elseif (file_exists($composerPath = "phar://{$pluginPath}{$pluginFolder}.phar".DIRECTORY_SEPARATOR.'composer.json')) {
            $format = 'phar';
        } else {
            throw new \Exception(__('notifications.plugin_install_cant_find_composer'));
        }

        $json = file_get_contents($composerPath);
        $pluginFile = json_decode($json, true);

        return $this->pluginFromComposer($pluginFile, $pluginFolder, $license_key, $format);
    }

    /**
     * Builds an installed-plugin model from a plugin's decoded composer.json.
     *
     * The install date is the current UTC time as `Y-m-d H:i:s`, since the installdate column is a DATETIME.
     *
     * @param  array<string, mixed>  $pluginFile  The decoded composer.json.
     * @param  string  $pluginFolder  The plugin's folder name.
     * @param  string  $license_key  The marketplace license key, if any.
     * @param  string  $format  'folder' or 'phar'.
     */
    private function pluginFromComposer(array $pluginFile, string $pluginFolder, string $license_key, string $format): InstalledPlugin
    {
        $plugin = build(new InstalledPlugin)
            ->set('name', $pluginFile['name'])
            ->set('enabled', 0)
            ->set('description', $pluginFile['description'])
            ->set('version', $pluginFile['version'])
            // A four-digit year: PostgreSQL refuses a date like "26-12-15".
            ->set('installdate', dtHelper()->dbNow()->formatDateTimeForDb())
            ->set('foldername', $pluginFolder)
            ->set('license', $license_key)
            ->set('format', $format)
            ->set('homepage', $pluginFile['homepage'])
            ->set('authors', json_encode($pluginFile['authors']))
            ->get();

        $plugin->requires = $this->compatibility->rangeFor($pluginFile);
        $plugin->compatible = $this->compatibility->isCompatible($plugin->requires);
        $plugin->needsLeantime = $plugin->compatible ? null : $this->compatibility->newerLeantimeNeeded($plugin->requires, $this->appSettings->appVersion);

        return $plugin;
    }

    /**
     * Whether plugins can only be turned on and off here (LEAN_PLUGINS_READ_ONLY), because the plugin
     * folder is shared with other installs. {@see refuseWhenReadOnly()} is what enforces it.
     *
     * Not @api: only the plugin pages and the commands need it.
     */
    public function isPluginFolderReadOnly(): bool
    {
        return (bool) $this->config->get('pluginsReadOnly', false);
    }

    /**
     * Comes first in everything that adds, replaces or deletes a plugin.
     *
     * @throws PluginChangeRefusedException When plugins can only be turned on and off here.
     */
    private function refuseWhenReadOnly(): void
    {
        if ($this->isPluginFolderReadOnly()) {
            throw PluginChangeRefusedException::readOnly();
        }
    }

    /**
     * Installs a plugin from a folder in app/Plugins. One that is installed already stays as it is.
     *
     * @return false|string The plugin's id, or false when it could not be installed.
     *
     * @throws PluginChangeRefusedException When plugins can only be turned on and off here.
     * @throws BindingResolutionException
     *
     * @api
     */
    #[RequiresPermission(PluginsPermissions::MANAGE, global: true)]
    public function installPlugin($pluginFolder): false|string
    {
        $this->refuseWhenReadOnly();

        $this->clearCache();

        $pluginFolder = Str::studly($pluginFolder);

        // Never a second row for the same folder.
        $installedIds = $this->pluginRepository->getPluginIdsByFolder($pluginFolder);
        if ($installedIds !== []) {
            return (string) $installedIds[0];
        }

        try {
            $plugin = $this->createPluginFromComposer($pluginFolder);
        } catch (\Exception $e) {
            report($e);

            return false;
        }

        $pluginClassName = $this->getPluginClassName($plugin);
        $newPluginSvc = app()->make($pluginClassName);

        if (method_exists($newPluginSvc, 'install')) {
            try {
                $newPluginSvc->install();
            } catch (Exception $e) {
                report($e);

                return false;
            }
        }

        $added = $this->pluginRepository->addPlugin($plugin);

        if ($added !== false) {
            $this->markNeverTurnedOn((int) $added);
            PluginInstalled::dispatch(plugin: (string) $plugin->foldername, format: (string) $plugin->format);
        }

        return $added;
    }

    /**
     * @api
     */
    #[RequiresPermission(PluginsPermissions::MANAGE, global: true)]
    public function enablePlugin(int $id): bool
    {
        $plugin = $this->pluginRepository->getPlugin($id);

        // Its license is checked with the key it has once it is its turn.
        return $plugin !== false && ($this->oneAtATime($plugin, fn (): bool => $this->enable($id, null)) ?? false);
    }

    /**
     * Why the last {@see enablePlugin()} in this request didn't turn the plugin on; null when it did,
     * or when the reason isn't known.
     *
     * Not @api: only the plugin page shows it.
     *
     * @return array{id: int, plugin: string, problem: string, message: string, help: string, helpUrl: string|null, accountUrl: string}|null
     */
    public function lastEnableProblem(int $id): ?array
    {
        $plugin = $this->enableProblem !== null ? $this->pluginRepository->getPlugin($id) : false;

        return $plugin === false ? null : [
            'id' => $id,
            'plugin' => $this->nameForMessage($plugin),
            'problem' => $this->enableProblem->problem,
            'message' => $this->enableProblem->message,
            'help' => $this->enableProblem->help,
            'helpUrl' => $this->enableProblem->helpUrl,
            'accountUrl' => $this->marketplaceUrl.'/my-account/',
        ];
    }

    /**
     * A plugin's name for a message: its marketplace name when that is known, otherwise its package
     * name made readable ("acme/note-taker" is "Note Taker").
     */
    private function nameForMessage(InstalledPlugin $plugin): string
    {
        $name = (string) ($this->buildPluginList([clone $plugin], false)[$plugin->foldername]->name ?? $plugin->name);

        return str_contains($name, '/') ? Str::headline(Str::after($name, '/')) : html_entity_decode($name);
    }

    /**
     * Whether an installed plugin's files are on this server. They can be gone while the database
     * still lists the plugin: a container without a volume for app/Plugins loses them on an update.
     */
    private function pluginFilesExist(InstalledPlugin $plugin): bool
    {
        $path = $this->pluginDirectory.$plugin->foldername;

        return $plugin->format === 'phar'
            ? is_file("{$path}/{$plugin->foldername}.phar")
            : is_dir($path);
    }

    /**
     * Enables a plugin after a core update, checking it against the version just installed.
     *
     * The updater still runs the previous release's code, so the running version is the old one;
     * a plugin that supports only the new release would otherwise be refused. Not @api: only
     * system:update calls it.
     *
     * @param  int  $id  The plugin id.
     * @param  string  $installedLeantimeVersion  The Leantime version that was just installed.
     */
    public function enablePluginForVersion(int $id, string $installedLeantimeVersion): bool
    {
        return $this->enable($id, $installedLeantimeVersion);
    }

    /**
     * Enables a plugin when it supports $leantimeVersion (default: the running version) and, for
     * marketplace plugins, its license is valid.
     */
    private function enable(int $id, ?string $leantimeVersion): bool
    {
        $this->clearCache();

        $this->enableProblem = null;
        $pluginModel = $this->pluginRepository->getPlugin($id);

        // An archive missing from its folder has to be caught before the license check opens it: where
        // phar.readonly is off, PHP would create an empty one instead of failing.
        $folderExists = is_dir($this->pluginDirectory.$pluginModel->foldername);
        if ($pluginModel->format === 'phar' ? $folderExists && ! $this->pluginFilesExist($pluginModel) : ! $folderExists) {
            $this->enableProblem = PluginProblem::of('files_missing');

            return false;
        }

        $this->applyCompatibility($pluginModel, $leantimeVersion);
        if ($pluginModel->compatible === false) {
            $this->enableProblem = $pluginModel->needsLeantime !== null
                ? PluginProblem::of('needs_newer_leantime', $pluginModel->needsLeantime, $leantimeVersion ?? $this->appSettings->appVersion)
                : PluginProblem::of('needs_newer_plugin', $leantimeVersion ?? $this->appSettings->appVersion);
            Log::warning('Not enabling plugin '.$pluginModel->foldername.': it supports Leantime '.$pluginModel->requires.', not '.($leantimeVersion ?? $this->appSettings->appVersion));

            return false;
        }

        try {
            $this->enablingByHand = $leantimeVersion === null && ! $pluginModel->enabled;
            $licensed = $pluginModel->format !== 'phar' || $this->validLicense($pluginModel);
        } catch (\UnexpectedValueException $e) {
            // The license check reads the plugin's archive, which PHP can't open: its folder is gone too.
            if ($this->pluginFilesExist($pluginModel)) {
                throw $e;
            }
            $this->enableProblem = PluginProblem::of('files_missing');

            return false;
        } finally {
            $this->enablingByHand = false;
        }

        if (! $licensed) {
            $this->enableProblem = $this->licenseProblems[$id] ?? null;

            return false;
        }

        $enabled = $this->pluginRepository->enablePlugin($id);

        if ($enabled) {
            $this->forgetNeverTurnedOn($id);
            PluginEnabled::dispatch(plugin: (string) $pluginModel->foldername);
        }

        return $enabled;

    }

    /**
     * @api
     */
    #[RequiresPermission(PluginsPermissions::MANAGE, global: true)]
    public function disablePlugin(int $id): bool
    {
        $this->clearCache();

        $pluginModel = $this->pluginRepository->getPlugin($id);

        $result = $this->pluginRepository->disablePlugin($id);
        $this->forgetNeverTurnedOn($id);

        // Installed twice, a folder has two rows: the plugin only stops when all of them are off.
        foreach ($this->pluginRepository->getEnabledPluginIdsByFolder((string) $pluginModel->foldername) as $duplicateId) {
            $result = $this->pluginRepository->disablePlugin($duplicateId) || $result;
        }

        if ($pluginModel->format === 'phar') {

            $this->deactivate($pluginModel);

        }

        if ($result) {
            PluginDisabled::dispatch(plugin: (string) $pluginModel->foldername);
        }

        return $result;
    }

    /**
     * Notes that a plugin is new, so "Turn on all" is about it, whoever is signed in. A row per plugin: two
     * installs at the same time can't lose each other's. Without it only that button misses the plugin.
     */
    private function markNeverTurnedOn(int $id): void
    {
        rescue(fn (): bool => $this->settingsService->saveSetting(self::NEVER_TURNED_ON.$id, '1'));
    }

    /** From now on it is off because someone wanted that, or it is gone. */
    private function forgetNeverTurnedOn(int $id): void
    {
        rescue(fn () => $this->settingsService->deleteSetting(self::NEVER_TURNED_ON.$id));
    }

    /**
     * Which of these plugins were installed and never turned on. Not known for plugins from before this was noted.
     *
     * Not @api: only the plugin page needs it.
     *
     * @param  array<int>  $ids
     * @return array<int>
     */
    #[RequiresPermission(PluginsPermissions::MANAGE, global: true)]
    public function neverTurnedOn(array $ids): array
    {
        // Not from the cache: someone else may have just turned one on.
        $marked = $this->settingsService->getSettingsRepo()->getSettingsForKeys(array_map(fn (int $id): string => self::NEVER_TURNED_ON.$id, $ids), useCache: false);

        return array_values(array_filter($ids, fn (int $id): bool => isset($marked[self::NEVER_TURNED_ON.$id])));
    }

    /**
     * Deletes a plugin: runs its own clean-up (`uninstall()`, which deletes its data), releases its
     * license, and removes its files. Everything that can be checked is checked first, and a clean-up
     * that fails stops it, so a plugin is never half deleted. A plugin that is on is not deleted: it has
     * to be turned off first, which keeps its data.
     *
     * @throws PluginChangeRefusedException When it is still on, or plugins can only be turned on and off here.
     * @throws \RuntimeException When nothing was deleted, or only the files are left. The message says which.
     *
     * @api
     */
    #[RequiresPermission(PluginsPermissions::MANAGE, global: true)]
    public function removePlugin(int $id): bool
    {
        $this->refuseWhenReadOnly();

        $this->clearCache();
        $this->dataLeftBehind = false;
        $this->licenseStillInUse = false;

        $plugin = $this->pluginRepository->getPlugin($id);

        // A plugin set in the config file is turned on there, so it can't be deleted from here.
        if (! $plugin || in_array($plugin->foldername, explode(',', (string) ($this->config->plugins ?? '')), true)) {
            return false;
        }

        return $this->oneAtATime($plugin, fn (InstalledPlugin $plugin) => $this->whileNotUpdating(
            $plugin,
            fn (InstalledPlugin $plugin): bool => $this->removeInstalledPlugin($id, $plugin)
        )) ?? false;
    }

    /**
     * Runs $work on an installed plugin while nobody else turns it on or off, deletes it, changes its key
     * or puts its files back. $work may install the plugin itself; {@see whileNotUpdating()} keeps installs out too.
     *
     * @template T
     *
     * @param  \Closure(InstalledPlugin): T  $work  Gets the plugin as it is once it is its turn.
     * @return T|null Null when the plugin is gone by then.
     *
     * @throws \RuntimeException When someone else is at it.
     */
    private function oneAtATime(InstalledPlugin $plugin, \Closure $work): mixed
    {
        return $this->withFreshPlugin($plugin, $this->changeLock((int) $plugin->id), $work);
    }

    /**
     * Runs $work on an installed plugin while no install or update of it runs.
     *
     * @template T
     *
     * @param  \Closure(InstalledPlugin): T  $work  Gets the plugin as it is once it is its turn.
     * @return T|null Null when the plugin is gone by then.
     *
     * @throws \RuntimeException When it is being installed or updated.
     */
    private function whileNotUpdating(InstalledPlugin $plugin, \Closure $work): mixed
    {
        return $this->withFreshPlugin($plugin, $this->installLock($this->marketplaceIdentifier($plugin)), $work);
    }

    /**
     * Runs $work under a lock, with the plugin as it is then: whoever had the lock may have changed it.
     *
     * @template T
     *
     * @param  \Closure(InstalledPlugin): T  $work
     * @return T|null
     *
     * @throws \RuntimeException When the lock is taken.
     */
    private function withFreshPlugin(InstalledPlugin $plugin, PluginLock $lock, \Closure $work): mixed
    {
        if (! $lock->get()) {
            throw new \RuntimeException(__('notification.plugin_update_busy'));
        }

        try {
            $current = $this->pluginRepository->getPlugin((int) $plugin->id);

            return $current === false ? null : $work($current);
        } finally {
            $lock->release();
        }
    }

    /** One change to an installed plugin at a time. */
    private function changeLock(int $id): PluginLock
    {
        return new PluginLock('plugins.change.'.$id);
    }

    /** One install or update of a plugin at a time, however its identifier is spelled. */
    private function installLock(string $identifier): PluginLock
    {
        return new PluginLock('plugins.install.'.self::plainIdentifier($identifier));
    }

    /** One new install of a plugin at a time. */
    private function addLock(string $identifier): PluginLock
    {
        return new PluginLock('plugins.add.'.self::plainIdentifier($identifier));
    }

    /**
     * Gives this request the time a slow download needs, where the server allows that. Never less than it has.
     */
    private static function takeTime(): void
    {
        $limit = (int) ini_get('max_execution_time');
        if ($limit > 0 && $limit < self::INSTALL_SECONDS && function_exists('set_time_limit')) {
            set_time_limit(self::INSTALL_SECONDS);
        }
    }

    /**
     * Whether someone's request is installing this plugin right now.
     *
     * Not @api: only the plugin page needs it.
     */
    #[RequiresPermission(PluginsPermissions::MANAGE, global: true)]
    public function isBeingInstalled(string $identifier): bool
    {
        foreach ([$this->addLock($identifier), $this->installLock($identifier)] as $lock) {
            if (! $lock->get()) {
                return true;
            }
            $lock->release();
        }

        return false;
    }

    /**
     * The marketplace's identifier of an installed plugin. Its package name can be spelled differently
     * ("acme/note-taker" is "acme_noteTaker" there), so the identifier in its composer.json counts. When
     * its files are gone, the marketplace's list knows it.
     *
     * Not @api: only the plugin page needs it.
     */
    #[RequiresPermission(PluginsPermissions::MANAGE, global: true)]
    public function marketplaceIdentifier(InstalledPlugin $plugin): string
    {
        $productId = $this->readComposer((string) $plugin->foldername)['extra']['marketplace']['softwareProductId'] ?? null;
        if (is_string($productId) && preg_match('/^[A-Za-z0-9_-]+$/', $productId) === 1) {
            return $productId;
        }

        $identifier = $plugin->getIdentifier();
        $listing = collect(Cache::store('installation')->get('plugins.marketplacePluginsFlat', []) ?: [])
            ->first(fn (MarketplacePlugin $listing): bool => self::plainIdentifier((string) $listing->identifier) === self::plainIdentifier($identifier));

        return $listing !== null ? (string) $listing->identifier : $identifier;
    }

    /** An identifier without its case and separators, to compare two spellings. */
    private static function plainIdentifier(string $identifier): string
    {
        return Str::lower(str_replace(['-', '_', '/', ' '], '', $identifier));
    }

    /**
     * {@see removePlugin()} for a plugin that is there and isn't being updated.
     */
    private function removeInstalledPlugin(int $id, InstalledPlugin $plugin): bool
    {
        $folder = (string) $plugin->foldername;

        // Every row of the folder goes with its files, so none of them may be on.
        if ($plugin->enabled || $this->pluginRepository->getEnabledPluginIdsByFolder($folder) !== []) {
            throw PluginChangeRefusedException::stillOn($this->nameForMessage($plugin));
        }

        $directory = preg_match('/^[A-Za-z0-9_-]+$/', $folder) === 1 ? $this->pluginDirectory.$folder : null;
        $hasFiles = $directory !== null && is_dir($directory);

        if ($hasFiles && ! (is_writable($this->pluginDirectory) && (is_link($directory) || is_writable($directory)))) {
            throw new \RuntimeException(sprintf(__('notification.plugin_delete_not_allowed'), $folder));
        }

        $this->runPluginCleanUp($plugin);

        // Also when no use of the license is recorded: there can still be one. A refusal is only worth
        // saying when a use was known.
        if ($plugin->format === $this->pluginFormat['phar'] && trim((string) $plugin->license) !== '') {
            $knownUse = $this->pluginRepository->getActivatedInstallId($id) !== null;
            $installId = $this->activatedInstallId($id);
            $released = $installId === null ? null : $this->releaseLicense($plugin, $installId);
            $this->licenseStillInUse = $released === null || ($released === false && $knownUse);
        }

        // Updates used to add a row each time: with the files gone, no other row may stay.
        $removed = $this->pluginRepository->removePlugin($id);
        $this->forgetNeverTurnedOn($id);
        foreach ($this->pluginRepository->getPluginIdsByFolder($folder) as $duplicateId) {
            $this->pluginRepository->removePlugin($duplicateId);
        }

        // Plugins remember here that their tables are ready; added again, they have to make them again.
        Cache::forget('is'.$folder.'Installed');
        $this->forgetAvailableUpdate($folder);
        $this->forgetRenewalUpdate($folder);

        $filesLeft = $hasFiles ? $this->deletePluginFiles($directory) : null;
        $this->clearCache();

        if ($filesLeft !== null) {
            throw new \RuntimeException(sprintf(__('notification.plugin_files_left'), $folder, 'app/Plugins/'.basename($filesLeft)));
        }

        return $removed;
    }

    /**
     * Runs a plugin's own clean-up, if it has one. A plugin that is off isn't loaded, so its archive
     * is loaded here first. One that doesn't support this Leantime version is not loaded: that could
     * stop the whole request, and then it could never be deleted.
     *
     * @throws \RuntimeException When the clean-up fails.
     */
    private function runPluginCleanUp(InstalledPlugin $plugin): void
    {
        if (! $this->pluginFilesExist($plugin)) {
            $this->dataLeftBehind = true;

            return;
        }

        try {
            if ($this->applyCompatibility($plugin)->compatible === false) {
                throw new \RuntimeException('it supports Leantime '.$plugin->requires.', not '.$this->appSettings->appVersion);
            }

            if ($plugin->format === $this->pluginFormat['phar']) {
                include_once "phar://{$this->pluginDirectory}{$plugin->foldername}/{$plugin->foldername}.phar";
            }

            $pluginClassName = $this->getPluginClassName($plugin);
            $hasCleanUp = method_exists($pluginClassName, 'uninstall');
        } catch (\Throwable $e) {
            Log::error('Deleting plugin '.$plugin->foldername.' without its own clean-up: '.$e->getMessage());
            $this->dataLeftBehind = true;

            return;
        }

        if (! $hasCleanUp) {
            return;
        }

        // From here on its data can be deleted, so a failure stops: the next try can still do it.
        try {
            $cleanedUp = app()->make($pluginClassName)->uninstall() !== false;
        } catch (\Throwable $e) {
            report($e);
            $cleanedUp = false;
        }

        if (! $cleanedUp) {
            throw new \RuntimeException(sprintf(__('notification.plugin_clean_up_failed'), $this->nameForMessage($plugin)));
        }
    }

    /**
     * Deletes a plugin's folder, and the previous version an update kept. A link (a plugin in
     * development) is only unlinked.
     *
     * @return string|null The folder that is still there, or null when it is gone.
     */
    private function deletePluginFiles(string $directory): ?string
    {
        $previousVersion = $this->previousVersionPath(basename($directory));
        File::deleteDirectory($previousVersion);
        if (is_dir($previousVersion)) {
            rescue(fn () => Log::error('The previous version of a deleted plugin is still in '.$previousVersion), report: false);
        }

        if (is_link($directory)) {
            return @unlink($directory) ? null : $directory;
        }

        // Renamed first: a folder that is only partly deleted would show up as a plugin again.
        $renamed = dirname($directory).DIRECTORY_SEPARATOR.'.'.basename($directory).'.deleted-'.bin2hex(random_bytes(8));
        if (! @rename($directory, $renamed)) {
            return $directory;
        }

        File::deleteDirectory($renamed);

        return is_dir($renamed) ? $renamed : null;
    }

    /**
     * @throws BindingResolutionException
     *
     * @api
     */
    public function getPluginClassName(InstalledPlugin $plugin): string
    {
        return app()->getNamespace()
            .'Plugins\\'
            .Str::studly($plugin->foldername)
            .'\\Services\\'
            .Str::studly($plugin->foldername);
    }

    /**
     * Asks the marketplace something to show on a page: the plugin list or one plugin's details.
     *
     * @param  string  $path  The path below ltmp-api, with its query string.
     * @return array<string, mixed>|null The answer, or null when the marketplace says there is no such thing.
     *
     * @throws MarketplaceUnreachableException No connection, a timeout, a server error, or a page that isn't data.
     */
    private function askMarketplace(string $path): ?array
    {
        try {
            $response = $this->httpClient()->timeout(self::BROWSE_TIMEOUT)->get("{$this->marketplaceUrl}/ltmp-api{$path}");
        } catch (ConnectionException $e) {
            Log::error('The marketplace could not be reached: '.$e->getMessage());

            throw new MarketplaceUnreachableException($e);
        }

        if ($response->clientError() && ! self::isNoAnswer($response)) {
            return null;
        }

        $answer = $response->successful() ? $response->json() : null;

        if (! is_array($answer)) {
            Log::error('The marketplace gave no usable answer (HTTP '.$response->status().').');

            throw new MarketplaceUnreachableException;
        }

        return $answer;
    }

    /**
     * Whether a response is no answer from the marketplace: it is too busy, or something else
     * answered (an error or maintenance page, a company firewall's "blocked" page). The marketplace
     * says every refusal as JSON with an "error"; that is an answer.
     */
    private static function isNoAnswer(Response $response): bool
    {
        return in_array($response->status(), [408, 429], true)
            || (! $response->successful() && ! is_string($response->json('error')))
            || ($response->successful() && str_contains(strtolower((string) $response->header('Content-Type')), 'text/html'));
    }

    /**
     * A plugin list from the marketplace. An answer that is no list at all counts as no answer, so
     * it is never shown, or kept, as "there are no plugins".
     *
     * @return array<string, mixed> With the plugins under "categories".
     *
     * @throws MarketplaceUnreachableException When the marketplace doesn't answer with a list.
     */
    private function askMarketplaceForPlugins(string $path): array
    {
        $answer = $this->askMarketplace($path) ?? [];

        // Not grouped by category, the marketplace may send the plugins as one list ("data").
        $categories = $answer['categories'] ?? null;
        if ($categories === null && is_array($answer['data'] ?? null)) {
            $categories = $answer['data'] === [] ? [] : [['slug' => 'all', 'name' => __('headlines.plugins'), 'description' => '', 'products' => $answer['data']]];
        }

        if (! is_array($categories)) {
            Log::error('The marketplace answered without a plugin list.');

            throw new MarketplaceUnreachableException;
        }

        return ['categories' => $categories];
    }

    /**
     * Fetches marketplace plugins from a specified URL and organizes them by category.
     *
     * @param  int  $page  The page number to fetch.
     * @param  string  $query  Optional search query to filter plugins by name or identifier.
     * @return array An associative array containing plugin categories, each with associated plugins.
     *               The categories include metadata such as name, description, and plugins categorized under them.
     *
     * @throws MarketplaceUnreachableException When the marketplace doesn't answer. An empty array means it lists no plugins.
     */
    public function getMarketplacePlugins(int $page, string $query = ''): array
    {
        $pluginArray = $this->askMarketplaceForPlugins(
            (! empty($query) ? "/search/$query" : '/index')
            ."/$page".'?lt-v='.$this->appSettings->appVersion.'&groupBy=category'
        );

        $plugins = [];
        $pluginsFlat = [];

        if (isset($pluginArray['categories'])) {
            foreach ($pluginArray['categories'] as $category) {

                $plugins[$category['slug']] = [
                    'name' => $category['name'],
                    'description' => $category['description'],
                    'plugins' => [],

                ];

                foreach ($category['products'] as $plugin) {
                    $priceString = '';
                    if (! empty($plugin['sub_interval']) && $plugin['sub_interval'] === 'year') {
                        $price = $plugin['price'] ?? 0;
                        $months = 12;
                        $lowestUserTier = 10;
                        $perUserMonth = round(($price / $months / $lowestUserTier), 2);
                        $priceString = '$'.$perUserMonth.' per user/month (billed annually) <a href="javascript:void(0)" data-tippy-content="10 user minimum, billed annually" aria-label="10 user minimum, billed annually"><i class="fa fa-circle-info" aria-hidden="true"></i></a>';
                    }

                    $plugins[$category['slug']]['plugins'][Str::lower($plugin['identifier'])] = self::buildMarketplacePluginFromListData($plugin, $priceString);

                    $pluginsFlat[Str::lower($plugin['identifier'])] = $plugins[$category['slug']]['plugins'][Str::lower($plugin['identifier'])];
                }
            }
        }

        Cache::store('installation')->set('plugins.marketplacePlugins', $plugins);
        Cache::store('installation')->set('plugins.marketplacePluginsFlat', $pluginsFlat);

        return $plugins;
    }

    public function getLatestPluginUpdates(int $page, string $query = ''): array
    {
        $pluginArray = $this->askMarketplaceForPlugins(
            (! empty($query) ? "/search/$query" : '/index')
            ."/$page".'?lt-v='.$this->appSettings->appVersion
        );

        $plugins = [];
        $pluginsFlat = [];

        if (isset($pluginArray['categories'])) {
            foreach ($pluginArray['categories'] as $category) {

                $plugins[$category['slug']] = [
                    'name' => $category['name'],
                    'description' => $category['description'],
                    'plugins' => [],

                ];

                foreach ($category['products'] as $plugin) {
                    $priceString = '';
                    if (! empty($plugin['sub_interval']) && $plugin['sub_interval'] === 'year') {
                        $price = $plugin['price'] ?? 0;
                        $months = 12;
                        $lowestUserTier = 10;
                        $perUserMonth = round(($price / $months / $lowestUserTier), 2);
                        $priceString = '$'.$perUserMonth.' per user/month (billed annually) <a href="javascript:void(0)" data-tippy-content="10 user minimum, billed annually" aria-label="10 user minimum, billed annually"><i class="fa fa-circle-info" aria-hidden="true"></i></a>';
                    }

                    $plugins[$category['slug']]['plugins'][Str::lower($plugin['identifier'])] = self::buildMarketplacePluginFromListData($plugin, $priceString);

                    $pluginsFlat[Str::lower($plugin['identifier'])] = $plugins[$category['slug']]['plugins'][Str::lower($plugin['identifier'])];
                }
            }
        }

        Cache::store('installation')->set('plugins.marketplacePlugins', $plugins);
        Cache::store('installation')->set('plugins.marketplacePluginsFlat', $pluginsFlat);

        return $pluginsFlat;
    }

    /**
     * The sections of the plugin list with each plugin only in the first section it belongs to.
     * The marketplace lists a plugin under every category it has. The section order stays, and a
     * section left without plugins is dropped.
     *
     * The "plugins" category holds every plugin and is not shown as a section, so it is left as it is.
     *
     * Not @api: only the plugin list page needs it.
     *
     * @param  array<string, array{name: string, description: string, plugins: array<string, MarketplacePlugin>}>  $categories  From {@see getMarketplacePlugins()}.
     * @return array<string, array{name: string, description: string, plugins: array<string, MarketplacePlugin>}>
     */
    public function listEachPluginOnce(array $categories): array
    {
        $listed = [];

        foreach ($categories as $slug => $category) {
            if ($slug === 'plugins') {
                continue;
            }

            $plugins = array_diff_key($category['plugins'], $listed);
            if ($plugins === []) {
                unset($categories[$slug]);

                continue;
            }

            $categories[$slug]['plugins'] = $plugins;
            $listed += $plugins;
        }

        return $categories;
    }

    /**
     * Builds a MarketplacePlugin from listing API data with proper type coercion.
     *
     * The marketplace API may return unexpected types (string instead of array,
     * null instead of int, etc.) so all values are explicitly cast to match the
     * MarketplacePlugin model's typed properties.
     *
     * @param  array  $plugin  Raw plugin data from the marketplace listing API.
     * @param  string  $priceString  Pre-formatted monthly price string.
     * @return MarketplacePlugin The hydrated plugin model.
     */
    private static function buildMarketplacePluginFromListData(array $plugin, string $priceString): MarketplacePlugin
    {
        return build(new MarketplacePlugin)
            ->set('identifier', (string) ($plugin['identifier'] ?? ''))
            ->set('name', (string) ($plugin['post_title'] ?? ''))
            ->set('excerpt', (string) ($plugin['excerpt'] ?? ''))
            ->set('description', '')
            ->set('imageUrl', (string) ($plugin['icon'] ?? ''))
            ->set('icon', (string) ($plugin['icon'] ?? ''))
            ->set('vendorDisplayName', (string) ($plugin['vendor'] ?? ''))
            ->set('vendorId', (int) ($plugin['vendor_id'] ?? 0))
            ->set('vendorEmail', (string) ($plugin['vendor_email'] ?? ''))
            ->set('marketplaceUrl', '')
            ->set('startingPrice', '$'.($plugin['price'] ?? ''))
            ->set('calculatedMonthlyPrice', $priceString)
            ->set('rating', (string) ($plugin['rating'] ?? ''))
            ->set('reviewCount', (int) ($plugin['review_count'] ?? 0))
            ->set('reviews', is_array($plugin['reviews'] ?? null) ? $plugin['reviews'] : [])
            ->set('marketplaceId', (string) ($plugin['product_id'] ?? ''))
            ->set('version', (string) ($plugin['version'] ?? ''))
            ->set('pricingTiers', is_array($plugin['tiers'] ?? null) ? $plugin['tiers'] : [])
            ->set('categories', is_array($plugin['categories'] ?? null) ? $plugin['categories'] : [])
            ->set('tags', is_array($plugin['tags'] ?? null) ? $plugin['tags'] : [])
            ->set('compatibility', is_array($plugin['compatibility'] ?? null) ? $plugin['compatibility'] : [])
            ->get();
    }

    /**
     * Builds a MarketplacePlugin from raw request properties.
     *
     * Request data arrives with every field encoded as a string. Any field whose
     * value is a valid JSON string (arrays/objects) is decoded back into its native
     * structure before being assigned to the model. The 'version' field is treated
     * separately by the caller and is therefore expected to already be removed.
     *
     * @param  array<string, mixed>  $pluginProps  Raw plugin properties from the request (without 'version').
     * @return MarketplacePlugin The hydrated plugin model.
     *
     * @api
     */
    #[RequiresPermission(PluginsPermissions::MANAGE, global: true)]
    public function buildMarketplacePluginFromRequest(array $pluginProps): MarketplacePlugin
    {
        $builder = build(new MarketplacePlugin);

        foreach ($pluginProps as $key => $value) {
            // Only accept the properties the install round-trip legitimately carries. Everything
            // else — notably control fields like `type` and `marketplaceUrl` — is ignored, so a
            // request can't mass-assign arbitrary model state (the download always targets the
            // server-configured marketplace, keyed by identifier).
            if (! in_array($key, self::MARKETPLACE_INSTALL_PROPS, true)) {
                continue;
            }

            if (is_string($value)) {
                $newValue = json_decode(json: $value, flags: JSON_OBJECT_AS_ARRAY);

                if (json_last_error() === JSON_ERROR_NONE && $newValue !== null) {
                    $value = $newValue;
                }
            }

            $builder->set($key, $value);
        }

        return $builder->get();
    }

    /**
     * Determines whether a marketplace plugin belongs to the "bundles" category.
     *
     * @param  MarketplacePlugin  $plugin  The plugin to inspect.
     * @return bool True if the plugin is part of the bundles category.
     *
     * @api
     */
    public function isBundle(MarketplacePlugin $plugin): bool
    {
        // The details carry a category's name and slug, the plugin list only its slug.
        return collect($plugin->categories)->contains(fn (mixed $category): bool => (is_array($category) ? $category['slug'] ?? '' : $category) === 'bundles');
    }

    /**
     * Parses a marketplace download/install RequestException into a clean,
     * user-facing error message.
     *
     * The marketplace answers with a JSON body ({"error": "..."}). It is read from the response
     * itself: the exception message carries only the first 120 characters of the body, which cut
     * the longer marketplace messages (license key not found, user limit, ...) into invalid JSON.
     * Without one, the marketplace did not answer.
     *
     * @param  RequestException  $exception  The exception thrown while installing.
     * @return string A clean error message safe to show to the user.
     *
     * @api
     */
    public function parseMarketplaceError(RequestException $exception): string
    {
        // Any status: the marketplace also answers 409 for a release that doesn't support this version.
        $errors = json_decode(trim($exception->response->body()));

        $message = $errors->error ?? null;

        if (is_string($message) && $message !== '') {
            return $message;
        }

        // The marketplace explains its refusals (above). Anything else that isn't a plugin package came
        // from something in between, or from a marketplace that is down.
        return __('notification.marketplace_unreachable');
    }

    /**
     * Retrieves a marketplace plugin's details by its identifier.
     *
     * @param  string  $identifier  The unique identifier of the marketplace plugin.
     * @return MarketplacePlugin|false Returns a MarketplacePlugin instance if found, or false if the marketplace doesn't know it.
     *
     * @throws MarketplaceUnreachableException When the marketplace doesn't answer.
     *
     * @api
     */
    public function getMarketplacePlugin(string $identifier): MarketplacePlugin|false
    {
        $data = $this->askMarketplace("/details/$identifier?lt-v=".$this->appSettings->appVersion);

        if ($data === null) {
            return false;
        }

        if (! is_string($data['name'] ?? null)) {
            Log::error('The marketplace answered without the plugin.');

            throw new MarketplaceUnreachableException;
        }

        return build(new MarketplacePlugin)
            ->set('identifier', $identifier)
            ->set('name', $data['name'])
            ->set('icon', (string) ($data['icon'] ?? ''))
            ->set('excerpt', (string) ($data['excerpt'] ?? ''))
            ->set('imageUrl', (string) ($data['icon'] ?? ''))
            ->set('description', nl2br((string) ($data['description'] ?? '')))
            ->set('marketplaceUrl', (string) ($data['marketplaceUrl'] ?? ''))
            ->set('vendorId', (int) ($data['vendor']['id'] ?? 0))
            ->set('vendorDisplayName', (string) ($data['vendor']['name'] ?? ''))
            ->set('vendorEmail', (string) ($data['vendor']['email'] ?? ''))
            ->set('rating', (string) ($data['reviews']['average'] ?? 'N/A'))
            ->set('reviewCount', (int) ($data['reviews']['count'] ?? 0))
            ->set('reviews', is_array($data['reviews']['list'] ?? null) ? $data['reviews']['list'] : [])
            ->set('marketplaceId', (string) ($data['productId'] ?? ''))
            ->set('version', (string) ($data['version'] ?? ''))
            ->set('pricingTiers', is_array($data['tiers'] ?? null) ? $data['tiers'] : [])
            ->set('categories', is_array($data['categories'] ?? null) ? $data['categories'] : [])
            ->set('tags', self::tagList($data['tags'] ?? null))
            ->set('compatibility', is_array($data['compatibility'] ?? null) ? $data['compatibility'] : [])
            ->set('gallery', is_array($data['gallery'] ?? null) ? $data['gallery'] : [])
            ->get();
    }

    /**
     * A plugin's tags as name and slug. The marketplace sends either that or only the slug ("new").
     *
     * @return array<int, array{name: string, slug: string}>
     */
    private static function tagList(mixed $tags): array
    {
        return collect(is_array($tags) ? $tags : [])
            ->map(fn (mixed $tag) => is_string($tag) ? ['name' => Str::ucfirst($tag), 'slug' => $tag] : $tag)
            ->filter(fn (mixed $tag): bool => is_array($tag) && is_string($tag['name'] ?? null) && is_string($tag['slug'] ?? null))
            ->values()
            ->all();
    }

    /**
     * Installs a marketplace plugin by downloading, extracting, and registering it in the plugin repository.
     *
     * The archive is downloaded over verified TLS and checked by {@see PluginArchive} (safe entries,
     * then the phar signature in a staging directory) before it replaces the installed version.
     *
     * @param  MarketplacePlugin  $plugin  The marketplace plugin to be installed, including its identifier and license key.
     * @param  string  $version  The version of the plugin to be installed.
     * @param  string|null  $expectedFolder  For an update: the installed plugin's folder. A download
     *                                       for any other folder is refused before files change.
     *
     * @throws PluginChangeRefusedException When plugins can only be turned on and off here.
     * @throws RequestException If the HTTP request to download the plugin fails or returns an unexpected response type.
     * @throws \Exception If the plugin cannot be downloaded, removed, or added to the system.
     * @throws \RuntimeException If the plugin directory cannot be created.
     */
    public function installMarketplacePlugin(MarketplacePlugin $plugin, string $version, ?string $expectedFolder = null): void
    {
        $this->refuseWhenReadOnly();
        self::takeTime();

        // Two installs of the same plugin at once would share the kept previous version (and the
        // second could restore the first one's files): one at a time per plugin.
        // Before the lock: if this lookup fails, no lock is left behind.
        $wasInstalled = $expectedFolder !== null || $this->findInstalledMarketplacePlugin((string) $plugin->identifier) !== null;

        $lock = $this->installLock((string) $plugin->identifier);
        if (! $lock->get()) {
            throw new \RuntimeException(__('notification.plugin_update_busy'));
        }

        try {
            $this->installMarketplacePluginLocked($plugin, $version, $expectedFolder);
        } catch (\Throwable $e) {
            // Refusals before the download (files missing, not newer) are local decisions, and the
            // marketplace already recorded why it refused a download (wrong key, user limit, ...).
            // Everything else only happens here, so that is reported.
            if ($this->installStage !== 'prepare' && ! self::isMarketplaceRefusal($e)) {
                $this->reportInstallResult($plugin, $version, 'failed', $this->installStage, $e->getMessage());
            }

            throw $e;
        } finally {
            $lock->release();
        }

        $this->reportInstallResult($plugin, $version, $wasInstalled ? 'updated' : 'installed', 'done');
    }

    /**
     * {@see installMarketplacePlugin()} under its per-plugin lock.
     */
    private function installMarketplacePluginLocked(MarketplacePlugin $plugin, string $version, ?string $expectedFolder): void
    {
        $this->installStage = 'prepare';

        $this->clearCache();

        // An update replaces files that must be there to fall back to. Without them it would run as
        // a fresh install (no load check, no rollback), so it is refused before anything is fetched.
        if ($expectedFolder !== null && ! is_dir($this->pluginDirectory.$expectedFolder)) {
            throw new \RuntimeException(sprintf(__('notification.plugin_update_files_missing'), $expectedFolder));
        }

        // Every update is loaded once before it stays. Without a way to do that it would always be put
        // back, so it isn't downloaded either. Installing a plugin that is there already is one too.
        $currentFolder = $expectedFolder ?? $this->findInstalledMarketplacePlugin((string) $plugin->identifier)?->foldername;
        if ($currentFolder !== null && is_dir($this->pluginDirectory.$currentFolder) && $this->phpCommand() === null) {
            throw new \RuntimeException(__('notification.plugin_update_cannot_test'));
        }

        // Decided from an earlier snapshot (the scheduler, or a page opened a while ago): with the
        // lock held, the target must still be newer than what is installed now. Never a reinstall
        // or a downgrade after someone else updated in between.
        $current = $expectedFolder !== null ? $this->installedPluginFor($expectedFolder) : null;
        if ($expectedFolder !== null && $current === null) {
            // Deleted in between: an update must not bring it back.
            throw new \RuntimeException(sprintf(__('notification.plugin_update_deleted'), $expectedFolder));
        }

        // The key too: someone may have changed it in between, and the update saves the one it used.
        if ($current !== null) {
            $plugin->license = $current->license;
        }

        $currentVersion = $current?->version;
        if ($currentVersion !== null && version_compare(ltrim($version, 'v'), ltrim((string) $currentVersion, 'v'), '<=')) {
            throw new \RuntimeException(sprintf(__('notification.plugin_update_not_newer'), $expectedFolder, $currentVersion, $version));
        }

        // Updating an installed plugin: no need to type the license key again.
        if (empty($plugin->license)) {
            $plugin->license = $this->findInstalledMarketplacePlugin((string) $plugin->identifier)?->license;
        }

        // Before the download: the marketplace counts a use of the license then.
        $folderOfPlugin = $expectedFolder ?? $this->findInstalledMarketplacePlugin((string) $plugin->identifier)?->foldername;
        if (! is_writable($this->pluginDirectory) || ($folderOfPlugin !== null && is_dir($this->pluginDirectory.$folderOfPlugin) && ! is_writable($this->pluginDirectory.$folderOfPlugin))) {
            throw new \RuntimeException(__('notification.plugin_folder_not_writable'));
        }

        // Every marketplace plugin needs a key, the free ones too: without one there is nothing to
        // ask the marketplace. An update has no key box, so it says where to enter one.
        if (trim((string) $plugin->license) === '') {
            throw new \RuntimeException(__($expectedFolder === null ? 'notification.plugin_license_key_required' : 'notification.plugin_update_needs_license_key'));
        }

        // The archive is code this server will run, so it is only ever fetched over verified
        // HTTPS (unlike the other marketplace calls made through httpClient()): the marketplace
        // URL must be https and redirects may not leave https (downloadMarketplaceArchive()).
        if (strtolower((string) parse_url($this->marketplaceUrl, PHP_URL_SCHEME)) !== 'https') {
            throw new \Exception(__('notification.plugin_cant_download'));
        }

        $installed = $this->findInstalledMarketplacePlugin((string) $plugin->identifier);
        $installId = $installed !== null ? $this->activatedInstallId((int) $installed->id) : $this->settingsService->getCompanyId();
        if ($installId === null) {
            throw new \RuntimeException(__('notification.plugin_install_id_unavailable'));
        }

        $this->installStage = 'download';
        $response = $this->downloadMarketplaceArchive(
            "{$this->marketplaceUrl}/ltmp-api/download/{$plugin->identifier}/{$version}",
            [
                'X-License-Key' => $plugin->license,
                'X-Instance-Id' => $installId,
                'X-User-Count' => $this->usersService->getNumberOfUsers(activeOnly: true, includeApi: false),
                'X-Leantime-Version' => $this->appSettings->appVersion,
            ] + $this->serverDetailsHeaders()
        );

        if (! $response->ok()) {
            throw new RequestException($response);
        }

        if ($response->header('Content-Type') !== 'application/zip') {
            throw new RequestException($response);
        }

        $filename = $response->header('Content-Disposition');
        $filename = trim(substr($filename, strpos($filename, 'filename=') + 9), " \"'");
        $foldername = Str::studly(basename($filename, '.zip'));

        // The folder name ends up in filesystem paths; only accept a plain identifier.
        if (preg_match('/^[A-Za-z0-9_-]+$/', $foldername) !== 1) {
            throw new \Exception(__('notification.plugin_cant_download'));
        }

        // An installed plugin's files must land in its own folder, never in another plugin's.
        $knownFolder = $expectedFolder ?? $installed?->foldername;
        if ($knownFolder !== null && strcasecmp($foldername, $knownFolder) !== 0) {
            throw new \RuntimeException(sprintf(__('notification.plugin_update_wrong_package'), $knownFolder, $foldername));
        }

        // The download name only matches the folder case-insensitively: a lowercased identifier comes
        // back as "recurringtasks" -> "Recurringtasks", while the archive holds RecurringTasks.phar.
        // An update installs into the folder that is there, and a plugin whose files are gone gets them
        // back in the folder its row names: another one would be a second plugin.
        $foldername = $knownFolder ?? $foldername;

        // A private, unpredictable temp path for the download, always removed afterwards.
        $temporaryFile = Str::finish(sys_get_temp_dir(), '/').'leantime-plugin-'.bin2hex(random_bytes(16)).'.zip';
        $pluginDir = "{$this->pluginDirectory}{$foldername}";
        $isUpdate = is_dir($pluginDir);
        // Files that are there already are only replaced when the new ones can be tested.
        if ($isUpdate && $this->phpCommand() === null) {
            throw new \RuntimeException(__('notification.plugin_update_cannot_test'));
        }
        $previousCopy = $isUpdate ? $this->previousVersionPath($foldername) : null;
        $installedName = $isUpdate ? $this->installedNameFor($foldername) : null;

        $this->installStage = 'unpack';
        try {
            if (! file_put_contents($temporaryFile, $response->body())) {
                throw new \Exception(__('notification.plugin_cant_download'));
            }

            // Verifies the archive (entries, then the phar signature in a staging directory) before
            // anything reaches the plugin directory; the installed version is only replaced after.
            // An update keeps the version it replaces, so a broken one can be rolled back.
            $this->pluginArchive->install($temporaryFile, $foldername, $pluginDir, $previousCopy);
        } finally {
            if (is_file($temporaryFile)) {
                @unlink($temporaryFile);
            }
        }

        // An update must load before it counts; otherwise the previous version comes back. The
        // fresh process also reads the new composer.json, which this process can't: it still
        // holds the previous phar.
        $this->installStage = 'load';
        $composer = $isUpdate ? $this->verifyUpdateOrRollBack($foldername, (string) $previousCopy, $version, $installedName) : null;

        $this->installStage = 'record';

        try {
            // A new install has no previous phar in this process, so it can read composer.json itself.
            $pluginModel = $composer !== null
                ? $this->pluginFromComposer($composer, $foldername, (string) $plugin->license, 'phar')
                : $this->createPluginFromComposer($foldername, (string) $plugin->license);

            $pluginId = $this->recordInstalledPlugin($pluginModel);
        } catch (\Throwable $e) {
            // The files changed but the database didn't: an update goes back to the previous
            // version rather than leaving the two out of step.
            if ($isUpdate) {
                Log::error('Plugin '.$foldername.' update could not be recorded, restoring the previous version: '.$e->getMessage());
                $this->pluginArchive->restore((string) $previousCopy, $pluginDir);
                $this->clearCache();

                throw new \RuntimeException(sprintf(__('notification.plugin_update_rolled_back'), $foldername, Str::limit($e->getMessage(), 300)), 0, $e);
            }

            // A new plugin leaves nothing behind, so the next try is a new install again.
            File::deleteDirectory($pluginDir);

            throw $e;
        }

        $this->recordActivation($pluginId, $installId);
        $this->forgetAvailableUpdate($foldername);
        $this->installedPluginId = $pluginId;
        if ($installed !== null) {
            try {
                $this->afterKeyChange($installed, $installId, (string) $plugin->license);
            } catch (\Throwable $e) {
                // The plugin is installed and saved with its new key by now.
                rescue(fn () => Log::error('Could not finish the key change of plugin '.$foldername.': '.$e->getMessage()), report: false);
            }
        }
        $this->clearCache();
    }

    /**
     * Installs a marketplace plugin with a license key: the newest release this key gets that runs on
     * this Leantime version. A new plugin stays off.
     *
     * Not @api: only the plugin page needs it.
     *
     * @param  string  $identifier  The marketplace identifier, e.g. "acme_notes".
     * @param  string  $licenseKey  As it was typed or pasted.
     * @return int The id of the installed plugin.
     *
     * @throws RequestException When the marketplace refuses the download: {@see installRefusal()}.
     * @throws \RuntimeException With a message for the administrator.
     */
    #[RequiresPermission(PluginsPermissions::MANAGE, global: true)]
    public function installWithKey(string $identifier, #[\SensitiveParameter] string $licenseKey): int
    {
        $this->refuseWhenReadOnly();

        if (preg_match('/^[A-Za-z0-9_-]+$/', $identifier) !== 1) {
            throw new \RuntimeException(__('text.plugin_not_installable'));
        }

        $licenseKey = self::cleanLicenseKey($licenseKey);

        // From two windows at once, the second one has to see what the first one installed.
        $lock = $this->addLock($identifier);
        if (! $lock->get()) {
            throw new \RuntimeException(__('notification.plugin_update_busy'));
        }

        try {
            // Installed in the meantime: then this is another key for it.
            $installed = $this->findInstalledMarketplacePlugin($identifier);
            if ($installed !== null) {
                $problem = $this->changeLicenseKey((int) $installed->id, $licenseKey);

                return $problem === null ? (int) $installed->id : throw new \RuntimeException($problem->message);
            }

            return $this->installNewestRelease($identifier, $licenseKey);
        } finally {
            $lock->release();
        }
    }

    /**
     * Downloads and installs the newest release a license key gets that runs on this Leantime version. An
     * installed plugin whose files are gone gets them back, with this key.
     *
     * @return int The id of the installed plugin.
     */
    private function installNewestRelease(string $identifier, #[\SensitiveParameter] string $licenseKey): int
    {
        // Before the key is sent anywhere.
        $this->refuseWhenReadOnly();
        self::takeTime();

        if (! $this->marketplaceIsHttps()) {
            throw new \RuntimeException(__('notification.plugin_cant_download'));
        }

        // Asked for as if an older version was installed, so every release this key gets counts.
        $wanted = new InstalledPlugin;
        $wanted->name = Str::replaceFirst('_', '/', $identifier);
        $wanted->identifier = $identifier;
        $wanted->foldername = '';
        $wanted->version = '0';
        $wanted->license = $licenseKey;

        ['releases' => $releases, 'withheld' => $withheld] = $this->marketplaceReleases(
            $wanted,
            $this->fetchLatestReleases([$identifier], [$identifier => $licenseKey], self::BROWSE_TIMEOUT)
        );
        $version = $this->findUpdate($wanted, $releases);

        if ($version === null) {
            throw new \RuntimeException($withheld !== null
                ? __('text.plugin_install_updates_ended')
                : sprintf(__('text.plugin_install_no_version'), $this->appSettings->appVersion));
        }

        $this->installedPluginId = null;
        try {
            $this->installMarketplacePlugin(
                build(new MarketplacePlugin)->set('identifier', $identifier)->set('license', $licenseKey)->get(),
                $version
            );
        } catch (RequestException|MarketplaceUnreachableException $e) {
            throw $e;
        } catch (\Throwable $e) {
            // What goes wrong with the archive itself is written for the log, not for the page.
            if (! in_array($this->installStage, ['unpack', 'record'], true)) {
                throw $e;
            }

            Log::error('Could not install plugin '.$identifier.' ('.$this->installStage.'): '.$e->getMessage());

            throw new \RuntimeException(__('text.plugin_install_not_unpacked'));
        }

        return $this->installedPluginId ?? throw new \RuntimeException(__('notification.plugin_install_error'));
    }

    /**
     * Why the marketplace refused to install a plugin, in words for an administrator.
     *
     * Not @api: only the plugin page needs it.
     */
    public function installRefusal(RequestException $exception): PluginProblem
    {
        $answer = $exception->response->json();

        return is_array($answer) && is_string($answer['error'] ?? null)
            ? PluginProblem::fromTypedKey($answer, (int) $this->usersService->getNumberOfUsers(activeOnly: true, includeApi: false))
            : PluginProblem::unreachable();
    }

    /**
     * Whether an installed plugin's files are gone from this server, so it isn't running whatever its
     * row says. A container without a volume for app/Plugins loses them on every update.
     *
     * Not @api: only the plugin page needs it.
     */
    #[RequiresPermission(PluginsPermissions::MANAGE, global: true)]
    public function areFilesMissing(InstalledPlugin $plugin): bool
    {
        return ($plugin->type ?? null) !== $this->pluginTypes['system'] && ! $this->pluginFilesExist($plugin);
    }

    /**
     * Puts the files of an installed marketplace plugin back, with the license key it has. It stays on
     * or off as it was.
     *
     * Not @api: only the plugin page needs it.
     *
     * @throws RequestException When the marketplace refuses the download: {@see installRefusal()}.
     * @throws \RuntimeException With a message for the administrator.
     */
    #[RequiresPermission(PluginsPermissions::MANAGE, global: true)]
    public function installAgain(int $id): void
    {
        $this->refuseWhenReadOnly();

        $installed = $this->pluginRepository->getPlugin($id);
        if ($installed === false || $installed->format !== $this->pluginFormat['phar']) {
            throw new \RuntimeException(__('text.plugin_not_installable'));
        }

        $this->oneAtATime($installed, function (InstalledPlugin $installed): void {
            // Someone else may have put them back already.
            if (! $this->pluginFilesExist($installed)) {
                $this->installNewestRelease($this->marketplaceIdentifier($installed), self::cleanLicenseKey((string) $installed->license));
            }
        });
    }

    /**
     * Saves another license key for an installed marketplace plugin, once the marketplace has said
     * that the key is good for it here. The old key is released, so it can be used somewhere else.
     *
     * Not @api: only the plugin page needs it.
     *
     * @return PluginProblem|null Why the plugin can't use the key; null when it can.
     *
     * @throws \RuntimeException With a message for the administrator.
     */
    #[RequiresPermission(PluginsPermissions::MANAGE, global: true)]
    public function changeLicenseKey(int $id, #[\SensitiveParameter] string $licenseKey): ?PluginProblem
    {
        $installed = $this->pluginRepository->getPlugin($id);
        if ($installed === false || $installed->format !== $this->pluginFormat['phar']) {
            throw new \RuntimeException(__('text.plugin_not_installable'));
        }

        $licenseKey = self::cleanLicenseKey($licenseKey);

        if (! $this->marketplaceIsHttps()) {
            throw new \RuntimeException(__('notification.plugin_cant_download'));
        }

        $this->keyChangeProblem = null;

        return $this->oneAtATime($installed, function (InstalledPlugin $installed) use ($licenseKey): ?PluginProblem {
            // Without its files there is nothing to check the key for: installing puts them back.
            if (! $this->pluginFilesExist($installed)) {
                $this->installNewestRelease($this->marketplaceIdentifier($installed), $licenseKey);

                return $this->keyChangeProblem;
            }

            return $this->whileNotUpdating($installed, fn (InstalledPlugin $installed): ?PluginProblem => $this->replaceLicenseKey($installed, $licenseKey));
        });
    }

    /**
     * {@see changeLicenseKey()} for a key without spaces and a plugin whose files are there.
     */
    private function replaceLicenseKey(InstalledPlugin $installed, #[\SensitiveParameter] string $licenseKey): ?PluginProblem
    {
        $id = (int) $installed->id;
        $installId = $this->requireInstallId();
        $heldWith = $this->activatedInstallId($id);

        $wanted = clone $installed;
        $wanted->license = $licenseKey;

        $answer = $this->askWhetherLicensed($wanted, $installId);
        if (! $answer['valid']) {
            return PluginProblem::fromTypedKey($answer, (int) $this->usersService->getNumberOfUsers(activeOnly: true, includeApi: false));
        }

        try {
            $this->pluginRepository->saveLicense($id, $licenseKey, $installId);
        } catch (\RuntimeException $e) {
            // The old key stays. Asking took a use of the new one, unless it is the one that was in use.
            if ($installed->license !== $licenseKey || $heldWith !== $installId) {
                $this->releaseLicense($wanted, $installId);
            }

            throw $e;
        }

        $this->afterKeyChange($installed, $heldWith, $licenseKey);
        $this->clearCache();

        return $this->keyChangeProblem;
    }

    /**
     * Once a plugin has another key, or another install ID: releases the use of the old one, so it can be
     * used somewhere else, and forgets what was known about its updates. Does nothing when both stayed.
     *
     * @param  InstalledPlugin  $before  The plugin with its old key.
     * @param  string|null  $heldWith  The install ID the old key was used with; null when that can't be read.
     */
    private function afterKeyChange(InstalledPlugin $before, ?string $heldWith, #[\SensitiveParameter] string $newKey): void
    {
        $installId = $this->activatedInstallId((int) $before->id);
        if ($heldWith === null || trim((string) $before->license) === '' || ($before->license === $newKey && $heldWith === $installId)) {
            return;
        }

        $this->forgetRenewalUpdate((string) $before->foldername);

        if ($this->releaseLicense($before, $heldWith) !== true) {
            Log::info('The marketplace did not release the old license key of plugin '.$before->foldername.'. It may not have been in use.');
        }

        // A bundle's key and a plugin's own key can stand for the same license. Releasing the old one then
        // released the new one too, so it is taken again.
        if ($heldWith === $installId) {
            $after = clone $before;
            $after->license = $newKey;

            try {
                $answer = $this->askWhetherLicensed($after, $installId);
                if (! $answer['valid']) {
                    // Someone else took the use in between. The new key is saved, but not in use here.
                    $this->keyChangeProblem = PluginProblem::fromTypedKey($answer, (int) $this->usersService->getNumberOfUsers(activeOnly: true, includeApi: false));
                    rescue(fn () => $this->pluginRepository->clearActivatedInstallId((int) $before->id, $newKey, $installId));
                }
            } catch (MarketplaceUnreachableException) {
                Log::info('The new license key of plugin '.$before->foldername.' is checked again by the daily license check.');
            }
        }
    }

    /**
     * Asks the marketplace whether a plugin may run here with its license key. A yes takes a use of the
     * license for this install ID, if it had none.
     *
     * @return array{valid: bool, error?: mixed, reason?: mixed}
     *
     * @throws MarketplaceUnreachableException Without a clear answer.
     */
    private function askWhetherLicensed(InstalledPlugin $plugin, string $installId): array
    {
        try {
            $response = $this->verifiedHttpClient()->timeout(self::BROWSE_TIMEOUT)->withHeaders([
                'X-License-Key' => $plugin->license,
                'X-Instance-Id' => $installId,
                'X-User-Count' => $this->usersService->getNumberOfUsers(activeOnly: true, includeApi: false),
                'X-Leantime-Version' => $this->appSettings->appVersion,
            ] + $this->signatureHeader($plugin))->get("{$this->marketplaceUrl}/ltmp-api/verify/{$this->marketplaceIdentifier($plugin)}");
        } catch (ConnectionException $e) {
            throw new MarketplaceUnreachableException($e);
        }

        $answer = $response->ok() ? $response->json() : null;

        return is_array($answer) && is_bool($answer['valid'] ?? null) ? $answer : throw new MarketplaceUnreachableException;
    }

    /**
     * A pasted license key without the spaces and line breaks an email puts in and around it.
     *
     * It is sent in a request header, so one with characters that can't be in a header is refused here.
     *
     * @throws \RuntimeException When it is empty or can't be a key.
     */
    private static function cleanLicenseKey(#[\SensitiveParameter] string $licenseKey): string
    {
        $licenseKey = (string) preg_replace('/[\s\x{00A0}\x{200B}-\x{200D}\x{2060}\x{FEFF}]+/u', '', mb_scrub($licenseKey));

        if ($licenseKey === '') {
            throw new \RuntimeException(__('text.plugin_install_key_missing'));
        }

        if (preg_match('/^[\x21-\x7E]{1,255}$/', $licenseKey) !== 1) {
            throw new \RuntimeException(__('text.plugin_install_key_unknown'));
        }

        return $licenseKey;
    }

    /**
     * This installation's id, for a marketplace call that can't be made without it.
     *
     * @throws \RuntimeException When the id can't be read right now: the call must not be made.
     */
    private function requireInstallId(): string
    {
        return $this->settingsService->getCompanyId()
            ?? throw new \RuntimeException(__('notification.plugin_install_id_unavailable'));
    }

    /**
     * Keeps the install ID a plugin's license was activated with, so exactly that activation is
     * released later ({@see deactivate()}). Failing to save it never fails the caller: the license
     * is activated already, and the next license check records it again.
     */
    private function recordActivation(int $pluginId, string $installId): void
    {
        try {
            $this->pluginRepository->recordActivatedInstallId($pluginId, $installId);
        } catch (\Exception $e) {
            Log::error('Could not save the install ID plugin '.$pluginId.' was activated with: '.$e->getMessage());
        }
    }

    /**
     * The install ID for the marketplace calls of an installed plugin: the one it was activated
     * with, or the current one when none is recorded (not activated, or before this was stored).
     * A plugin's license is always checked and released with the same ID. The push relay uses it too,
     * for the license it sends.
     *
     * Not @api: which install ID a license uses is only for calls core makes itself.
     *
     * @return string|null Null when it can't be read: the call must not be made.
     */
    public function activatedInstallId(int $pluginId): ?string
    {
        try {
            $activated = $this->pluginRepository->getActivatedInstallId($pluginId);
        } catch (\Exception $e) {
            Log::error('Could not read the install ID plugin '.$pluginId.' was activated with: '.$e->getMessage());

            return null;
        }

        return $activated ?: $this->settingsService->getCompanyId();
    }

    /**
     * A download the marketplace itself refused: its JSON `{"error": ...}` answer. Not a response
     * that only looked wrong here (a 200 that isn't a zip, an error from a redirect host).
     */
    private static function isMarketplaceRefusal(\Throwable $exception): bool
    {
        return $exception instanceof RequestException
            && ! $exception->response->successful()
            && is_string($exception->response->json('error'));
    }

    /**
     * Tells the marketplace how an install or update ended (POST /ltmp-api/install-result/{plugin}).
     * The marketplace only sees the download; whatever goes wrong after it (signature check, unzip,
     * the plugin not loading) only shows up here. Never throws and never slows an install down by
     * more than a few seconds: a report that can't be sent is dropped.
     *
     * @param  string  $outcome  installed, updated or failed
     * @param  string  $stage  Where it ended: prepare, download, unpack, load, record or done.
     */
    private function reportInstallResult(MarketplacePlugin $plugin, string $version, string $outcome, string $stage, string $error = ''): void
    {
        try {
            Http::timeout(3)
                ->withHeaders([
                    'X-Instance-Id' => $this->requireInstallId(),
                    'X-Leantime-Version' => $this->appSettings->appVersion,
                    'X-User-Count' => $this->usersService->getNumberOfUsers(activeOnly: true, includeApi: false),
                ] + $this->serverDetailsHeaders())
                ->asForm()
                ->post("{$this->marketplaceUrl}/ltmp-api/install-result/{$plugin->identifier}", [
                    'version' => $version,
                    'outcome' => $outcome,
                    'stage' => $stage,
                    'error' => Str::limit($error, 1000, ''),
                    'trigger' => $this->installTrigger,
                ])
                ->throw();
        } catch (\Throwable $e) {
            Log::info('Could not report the plugin install result to the marketplace: '.$e->getMessage());
        }
    }

    /**
     * PHP, OpenSSL and OS versions of this server, sent with marketplace downloads and install
     * results: when a package installs on one server but not another, these are the difference.
     *
     * @return array<string, string>
     */
    private function serverDetailsHeaders(): array
    {
        $osName = PHP_OS_FAMILY;
        $osRelease = @file_get_contents('/etc/os-release');
        if (is_string($osRelease) && preg_match('/^PRETTY_NAME="?([^"\n]+)"?$/m', $osRelease, $match) === 1) {
            $osName = $match[1];
        }

        return [
            'X-PHP-Version' => PHP_VERSION,
            'X-OpenSSL-Version' => defined('OPENSSL_VERSION_TEXT') ? OPENSSL_VERSION_TEXT : 'none',
            'X-OS' => Str::limit($osName, 100, ''),
        ];
    }

    /**
     * Saves a just-installed plugin: one row per plugin. An update rewrites the existing row
     * (keeping it enabled and, when no new key was given, its license) instead of adding a
     * second, disabled one; extra rows left by earlier updates are removed.
     *
     * @return int The id of the plugin's row.
     *
     * @throws \Exception When a new plugin can't be added.
     */
    private function recordInstalledPlugin(InstalledPlugin $pluginModel): int
    {
        $existingIds = $this->pluginRepository->getPluginIdsByFolder((string) $pluginModel->foldername);

        if ($existingIds === []) {
            $id = $this->pluginRepository->addPlugin($pluginModel);
            if (! $id) {
                throw new \Exception(__('notification_cant_add_to_db'));
            }

            $this->markNeverTurnedOn((int) $id);
            PluginInstalled::dispatch(plugin: (string) $pluginModel->foldername, format: (string) $pluginModel->format);

            return (int) $id;
        }

        $id = array_shift($existingIds);
        $this->pluginRepository->replacePluginRows($id, $pluginModel, $existingIds);

        return $id;
    }

    /**
     * Updates an installed marketplace plugin to its newest version that supports this Leantime
     * version, with the license key it was installed with. A version that doesn't load is rolled
     * back (the error says so).
     *
     * @param  int  $id  The plugin id.
     * @return bool False when there is nothing to update to.
     *
     * @throws PluginChangeRefusedException When plugins can only be turned on and off here.
     * @throws \Exception When the download, install or verification fails (rolled back where possible).
     *
     * @api
     */
    #[RequiresPermission(PluginsPermissions::MANAGE, global: true)]
    public function updatePlugin(int $id): bool
    {
        $this->refuseWhenReadOnly();

        $installed = $this->pluginRepository->getPlugin($id);

        if ($installed === false || $installed->format !== $this->pluginFormat['phar']) {
            return false;
        }

        // Before asking the marketplace which version is newest: that answer can't help without a key.
        if (trim((string) $installed->license) === '') {
            throw new \RuntimeException(__('notification.plugin_update_needs_license_key'));
        }

        $version = $this->findUpdate($installed);
        if ($version === null) {
            return false;
        }

        $this->updatePluginTo($installed, $version);

        return true;
    }

    /**
     * Updates an installed marketplace plugin to exactly $version (with its stored license key).
     * The install verifies that this version is what got installed, else it rolls back.
     * Protected (never reachable over JSON-RPC) only so tests can stand in for the install.
     *
     * @throws \Exception When the download, install or verification fails (rolled back where possible).
     */
    protected function updatePluginTo(InstalledPlugin $installed, string $version): void
    {
        $marketplacePlugin = build(new MarketplacePlugin)
            ->set('identifier', $this->marketplaceIdentifier($installed))
            ->set('license', (string) $installed->license)
            ->get();

        try {
            $this->installMarketplacePlugin($marketplacePlugin, $version, (string) $installed->foldername);
        } catch (RequestException $e) {
            // The exception's own text is the raw HTTP response; this one is shown on the page and
            // sent to the administrators by the daily automatic update.
            throw new \RuntimeException($this->parseMarketplaceError($e), 0, $e);
        }
    }

    /**
     * Asks the marketplace for a newer version of every installed marketplace plugin, keeps the
     * result for My Apps, and tells the administrators about each new version once.
     *
     * The marketplace lists only versions whose range includes this Leantime version (it gets
     * `lt-v`); the range is checked here again so a listing mistake can't offer an incompatible one.
     * A plugin the marketplace can't answer for (outage, error) is not reported as up to date: it
     * keeps what the previous check found and is listed in `failed` (logged).
     *
     * @return array{updates: array<string, string>, failed: array<int, string>}
     *                                                                           updates: plugin folder => version; failed: plugin folders that could not be checked.
     *
     * @api
     */
    #[RequiresPermission(PluginsPermissions::MANAGE, global: true)]
    public function checkForUpdates(): array
    {
        $updates = [];
        $failed = [];
        $previousUpdates = $this->getAvailableUpdates();
        $renewals = [];
        $previousRenewals = $this->getRenewalUpdates();

        $marketplacePlugins = collect($this->pluginRepository->getAllPlugins(false) ?: [])
            ->filter(fn (InstalledPlugin $plugin): bool => $plugin->format === $this->pluginFormat['phar']);

        // One request for all plugins when the marketplace offers it; otherwise one per plugin.
        // The license keys go along, so the marketplace only lists the releases each key gets:
        // a key whose updates plan ended is not offered releases published after it.
        $batch = $marketplacePlugins->isEmpty()
            ? null
            : $this->fetchLatestReleases(
                $marketplacePlugins->map(fn (InstalledPlugin $plugin): string => $this->marketplaceIdentifier($plugin))->values()->all(),
                $marketplacePlugins
                    ->filter(fn (InstalledPlugin $plugin): bool => $this->marketplaceIsHttps() && ! empty($plugin->license))
                    ->mapWithKeys(fn (InstalledPlugin $plugin): array => [$this->marketplaceIdentifier($plugin) => (string) $plugin->license])
                    ->all()
            );

        foreach ($marketplacePlugins as $plugin) {
            try {
                // A plugin the batch answer left out is asked about on its own (never "up to date").
                $answer = $this->marketplaceReleases($plugin, $batch);
                $version = $this->findUpdate($plugin, $answer['releases']);
            } catch (\Throwable $e) {
                Log::error('Could not check for an update of plugin '.$plugin->foldername.': '.($e->getPrevious() ?? $e)->getMessage());
                $failed[] = (string) $plugin->foldername;
                if (isset($previousUpdates[$plugin->foldername])) {
                    $updates[$plugin->foldername] = $previousUpdates[$plugin->foldername];
                }
                if (isset($previousRenewals[$plugin->foldername])) {
                    $renewals[$plugin->foldername] = $previousRenewals[$plugin->foldername];
                }

                continue;
            }

            // A newer release the license key doesn't get, because its updates plan ended before
            // the release came out: shown in My Apps with "renew to update", never installed.
            $withheld = $answer['withheld'];
            if ($withheld !== null && version_compare(ltrim($withheld['version'], 'v'), ltrim((string) $plugin->version, 'v'), '>')) {
                $renewals[$plugin->foldername] = $withheld;
                $this->notifyUpdateOnce($plugin, $withheld['version'], $withheld['endedOn']);
            }

            if ($version === null) {
                continue;
            }

            $updates[$plugin->foldername] = $version;
            $this->notifyUpdateOnce($plugin, $version);
        }

        $this->settingsService->saveSetting('plugins.availableUpdates', json_encode($updates));
        $this->settingsService->saveSetting('plugins.renewalUpdates', json_encode($renewals));
        $this->settingsService->saveSetting('plugins.updatesCheckedAt', dtHelper()->dbNow()->formatDateTimeForDb());
        $this->clearCache();

        return ['updates' => $updates, 'failed' => $failed];
    }

    /**
     * The releases of several marketplace plugins in one request (`ltmp-api/latest`), keyed by
     * lower-cased identifier, each in the shape of a plugin's compatibility list, plus the newer
     * releases the license keys don't get (`withheld`, same keys). Null when the
     * marketplace doesn't offer the batch call (older marketplace) or it fails: the caller then
     * asks per plugin.
     *
     * License keys are only ever sent in a POST body, never in the URL.
     *
     * @param  array<int, string>  $identifiers  Marketplace identifiers of the installed plugins.
     * @param  array<string, string>  $licenses  Marketplace identifier => license key.
     * @param  int|null  $timeout  Seconds to wait, when someone is watching.
     * @return array{plugins: array<string, array<int, array<string, mixed>>>, withheld: array<string, mixed>}|null
     */
    private function fetchLatestReleases(array $identifiers, #[\SensitiveParameter] array $licenses = [], ?int $timeout = null): ?array
    {
        $request = [
            'identifiers' => implode(',', $identifiers),
            'lt-v' => $this->appSettings->appVersion,
        ];

        try {
            $client = $this->verifiedHttpClient()->timeout($timeout ?? $this->timeout)->withHeaders($this->updateCheckHeaders());
            $response = $licenses === []
                ? $client->get("{$this->marketplaceUrl}/ltmp-api/latest", $request)
                : $client->post("{$this->marketplaceUrl}/ltmp-api/latest", $request + ['licenses' => $licenses]);
        } catch (\Throwable) {
            return null;
        }

        $releases = $response->ok() ? $response->json('plugins') : null;

        if (! is_array($releases)) {
            return null;
        }

        return [
            'plugins' => collect($releases)
                ->filter(fn ($pluginReleases): bool => is_array($pluginReleases))
                ->mapWithKeys(fn ($pluginReleases, $identifier): array => [strtolower((string) $identifier) => array_values($pluginReleases)])
                ->all(),
            'withheld' => collect((array) $response->json('withheld'))
                ->mapWithKeys(fn ($withheld, $identifier): array => [strtolower((string) $identifier) => $withheld])
                ->all(),
        ];
    }

    /**
     * What the marketplace offers this license key for one plugin: the releases for this Leantime
     * version, and the newest release the key doesn't get (its updates plan ended), if any.
     * Taken from the batch answer when the plugin is in it, else asked for on its own.
     *
     * @param  array{plugins: array<string, mixed>, withheld: array<string, mixed>}|null  $batch  {@see fetchLatestReleases()}
     * @return array{releases: array<int, array<string, mixed>>, withheld: array{version: string, endedOn: string}|null}
     *
     * @throws \RuntimeException When the marketplace doesn't answer for the plugin (never "no update").
     */
    private function marketplaceReleases(InstalledPlugin $plugin, ?array $batch): array
    {
        $productId = $this->marketplaceIdentifier($plugin);
        $identifier = strtolower($productId);

        if (isset($batch['plugins'][$identifier])) {
            return ['releases' => $batch['plugins'][$identifier], 'withheld' => self::withheldUpdate($batch['withheld'][$identifier] ?? null)];
        }

        // Verified TLS: this answer picks the version that gets installed.
        try {
            $response = $this->verifiedHttpClient()
                ->withHeaders($this->updateCheckHeaders() + (empty($plugin->license) || ! $this->marketplaceIsHttps() ? [] : ['X-License-Key' => (string) $plugin->license]))
                ->get("{$this->marketplaceUrl}/ltmp-api/details/".rawurlencode($productId), [
                    'lt-v' => $this->appSettings->appVersion,
                ]);
        } catch (ConnectionException $e) {
            throw new MarketplaceUnreachableException($e);
        }
        $releases = $response->ok() ? $response->json('compatibility') : null;

        // Anything but its list of releases, or its own "no such plugin", is something else answering.
        if (! is_array($releases) && ($response->successful() || $response->serverError() || self::isNoAnswer($response))) {
            throw new MarketplaceUnreachableException;
        }

        if (! is_array($releases)) {
            throw new \RuntimeException('The marketplace did not answer for '.$productId);
        }

        return ['releases' => $releases, 'withheld' => self::withheldUpdate($response->json('withheld_update'))];
    }

    /**
     * A marketplace "withheld update" answer ({version, updates_ended}) as [version, endedOn], or
     * null when there is none or it is not a plain version and date.
     *
     * @return array{version: string, endedOn: string}|null
     */
    private static function withheldUpdate(mixed $withheld): ?array
    {
        $version = is_array($withheld) ? ($withheld['version'] ?? null) : null;
        $endedOn = is_array($withheld) ? ($withheld['updates_ended'] ?? $withheld['endedOn'] ?? null) : null;

        if (! is_string($version) || preg_match('/^v?\d+(\.\d+)*$/', $version) !== 1) {
            return null;
        }

        if (! is_string($endedOn) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $endedOn, $date) !== 1) {
            return null;
        }

        // A real calendar day: "2026-02-30" would otherwise be shown as March 2.
        if (! checkdate((int) $date[2], (int) $date[3], (int) $date[1])) {
            return null;
        }

        return ['version' => ltrim($version, 'v'), 'endedOn' => $endedOn];
    }

    /**
     * Stored license keys only ever leave over https. With a plain-http marketplace URL the update
     * check still runs, without keys: it then lists every release, and the download (https only)
     * decides.
     */
    private function marketplaceIsHttps(): bool
    {
        return strtolower((string) parse_url($this->marketplaceUrl, PHP_URL_SCHEME)) === 'https';
    }

    /**
     * Headers that tell the marketplace which instance is checking for updates, so it can record
     * an update it held back (the license key's updates plan ended) on this instance.
     *
     * @return array<string, string>
     *
     * @throws \RuntimeException When the install ID can't be read: the check is not made.
     */
    private function updateCheckHeaders(): array
    {
        return [
            'X-Instance-Id' => $this->requireInstallId(),
            'X-Leantime-Version' => (string) $this->appSettings->appVersion,
        ];
    }

    /**
     * Turns automatic plugin updates on or off (off by default). When on, the daily update check
     * installs new minor and patch releases of marketplace plugins; major releases wait for an
     * administrator.
     *
     * @api
     */
    #[RequiresPermission(PluginsPermissions::MANAGE, global: true)]
    public function setAutoUpdate(bool $enabled): void
    {
        $this->settingsService->saveSetting('plugins.autoUpdate', $enabled ? '1' : '0');
    }

    /**
     * Whether automatic plugin updates are on (off unless an administrator turned them on).
     *
     * @api
     */
    #[RequiresPermission(PluginsPermissions::MANAGE, global: true)]
    public function isAutoUpdateEnabled(): bool
    {
        return (string) $this->settingsService->getSetting('plugins.autoUpdate', '0') === '1';
    }

    /**
     * Whether pictures from the marketplace are shown (on unless an administrator turned them off).
     * They load from the marketplace's server, straight into the browser.
     *
     * @api
     */
    #[RequiresPermission(PluginsPermissions::MANAGE, global: true)]
    public function showsStorePictures(): bool
    {
        return (string) $this->settingsService->getSetting('plugins.showStorePictures', '1') !== '0';
    }

    /**
     * Shows or hides the pictures from the marketplace.
     *
     * @api
     */
    #[RequiresPermission(PluginsPermissions::MANAGE, global: true)]
    public function setShowStorePictures(bool $shown): void
    {
        $this->settingsService->saveSetting('plugins.showStorePictures', $shown ? '1' : '0');
    }

    /**
     * The daily plugin update job: checks for updates and, when automatic updates are on, installs
     * the minor and patch ones. Each automatic update (or its rollback) is reported to the admins.
     *
     * Not @api: the scheduler calls it.
     *
     * Result (all keyed by plugin folder): available = folder => version found; checkFailed = folders
     * the marketplace didn't answer for (their earlier result is kept); updated = folder => version
     * installed; failed = folder => reason; waiting = folder => major version left for an admin.
     *
     * @return array{available: array<string, string>, checkFailed: array<int, string>, updated: array<string, string>, failed: array<string, string>, waiting: array<string, string>}
     */
    public function runScheduledUpdates(): array
    {
        // Nobody here can install an update, so nobody is told about one.
        if ($this->isPluginFolderReadOnly()) {
            return ['available' => [], 'checkFailed' => [], 'updated' => [], 'failed' => [], 'waiting' => []];
        }

        $check = $this->checkForUpdates();
        $result = ['available' => $check['updates'], 'checkFailed' => $check['failed'], 'updated' => [], 'failed' => [], 'waiting' => []];

        if ($result['available'] === [] || ! $this->isAutoUpdateEnabled()) {
            return $result;
        }

        // The same answer every day helps nobody: the plugin page says it when someone presses Update.
        if ($this->phpCommand() === null) {
            Log::error('Plugins are not updated automatically: this server cannot start PHP to test an update first.');

            return $result;
        }

        $installedByFolder = collect($this->pluginRepository->getAllPlugins(false) ?: [])->keyBy('foldername');

        foreach ($result['available'] as $folder => $version) {
            $plugin = $installedByFolder->get($folder);
            if ($plugin === null) {
                continue;
            }

            if (! self::isMinorOrPatchUpdate((string) $plugin->version, $version)) {
                $result['waiting'][$folder] = $version;

                continue;
            }

            try {
                // Exactly the version that passed the minor/patch check, never a newer one the
                // marketplace may list by now.
                $this->installTrigger = 'auto';
                $this->updatePluginTo($plugin, $version);
                $result['updated'][$folder] = $version;
                $message = sprintf(__('notification.plugin_auto_updated'), $plugin->name, $version);
            } catch (\Throwable $e) {
                $result['failed'][$folder] = $e->getMessage();
                $message = sprintf(__('notification.plugin_auto_update_failed'), $plugin->name, $version, Str::limit($e->getMessage(), 300));
                Log::warning('Automatic update of plugin '.$folder.' to '.$version.' failed: '.$e->getMessage());
            } finally {
                $this->installTrigger = 'manual';
            }

            try {
                $this->notifyAdmins($plugin->id, 'plugin_update', $message);
            } catch (\Throwable $e) {
                Log::warning('Could not notify about the automatic update of plugin '.$folder.': '.$e->getMessage());
            }
        }

        return $result;
    }

    /**
     * Whether $to is a minor or patch release after $from (same major version), which automatic
     * updates may install.
     */
    public static function isMinorOrPatchUpdate(string $from, string $to): bool
    {
        $fromMajor = (int) explode('.', ltrim($from, 'v'))[0];
        $toMajor = (int) explode('.', ltrim($to, 'v'))[0];

        return $fromMajor === $toMajor && version_compare(ltrim($to, 'v'), ltrim($from, 'v'), '>');
    }

    /**
     * The updates found by the last {@see checkForUpdates()}: plugin folder => version.
     *
     * @return array<string, string>
     */
    private function getAvailableUpdates(): array
    {
        // Found before the plugin folder became read-only: there is no button for it any more.
        if ($this->isPluginFolderReadOnly()) {
            return [];
        }

        // Also read on the plugin list's database-error path: no update badges then, never an error.
        try {
            $stored = json_decode((string) $this->settingsService->getSetting('plugins.availableUpdates', '[]'), true);
        } catch (\Throwable) {
            return [];
        }

        return is_array($stored) ? array_filter($stored, is_string(...)) : [];
    }

    /**
     * The newer releases the last {@see checkForUpdates()} found that the license keys don't get
     * (updates plan ended): plugin folder => [version, endedOn (Y-m-d)].
     *
     * @return array<string, array{version: string, endedOn: string}>
     */
    private function getRenewalUpdates(): array
    {
        if ($this->isPluginFolderReadOnly()) {
            return [];
        }

        // Read for the plugin list like getAvailableUpdates(): no hint on a database error, never an error.
        try {
            $stored = json_decode((string) $this->settingsService->getSetting('plugins.renewalUpdates', '[]'), true);
        } catch (\Throwable) {
            return [];
        }

        return array_filter(array_map(fn ($renewal): ?array => self::withheldUpdate($renewal), is_array($stored) ? $stored : []));
    }

    /**
     * The newest marketplace version of a plugin that supports this Leantime version and is newer
     * than the installed one, or null when there is none. A release core knows is broken on this
     * version ({@see PluginCompatibility::BROKEN_RELEASES}) is never offered, whatever its
     * marketplace range says.
     *
     * @param  array<int, array<string, mixed>>|null  $releases  The plugin's releases, when already
     *                                                           fetched in a batch; null asks the marketplace.
     *
     * @throws \RuntimeException When the marketplace doesn't answer for the plugin (never "no update").
     */
    private function findUpdate(InstalledPlugin $plugin, ?array $releases = null): ?string
    {
        $releases ??= $this->marketplaceReleases($plugin, null)['releases'];

        $latest = collect($releases)
            ->filter(fn ($release): bool => is_array($release) && ! empty($release['version_number']))
            ->filter(fn ($release): bool => $this->compatibility->isCompatible($this->compatibility->capBrokenRelease(
                $this->releaseRange($release),
                (string) $plugin->name,
                (string) $release['version_number'],
            )))
            ->map(fn ($release): string => ltrim((string) $release['version_number'], 'v'))
            ->sort(fn ($a, $b): int => version_compare($b, $a))
            ->first();

        return $latest !== null && version_compare($latest, ltrim((string) $plugin->version, 'v'), '>') ? $latest : null;
    }

    /**
     * The Leantime range of one marketplace release ("supported from / to"; "latest", "dev" or
     * "master" as "to" means no upper bound).
     *
     * @param  array<string, mixed>  $release  One entry of a marketplace plugin's compatibility list.
     */
    private function releaseRange(array $release): string
    {
        $from = ltrim((string) ($release['supported_version_from'] ?? '0'), 'v');
        $to = strtolower(ltrim((string) ($release['supported_version_to'] ?? ''), 'v'));

        if ($to === '' || in_array($to, ['latest', 'dev', 'master'], true)) {
            return '>='.$from;
        }

        return '>='.$from.' <='.$to;
    }

    /**
     * Runs `plugin:verify` for an updated plugin in a fresh process. When the new version doesn't
     * load or doesn't support this Leantime version, the previous version is put back and the
     * update fails with the reason.
     *
     * Without a PHP CLI, a timeout, or no readable result, the update is rolled back too: it is
     * only kept once it has been seen to load (and this process can't read the new phar's
     * composer.json, so the database would otherwise record the old version).
     *
     * The installed release must also be the one requested: the same package name as before and
     * the requested version.
     *
     * @param  string  $requestedVersion  The version that was asked for.
     * @param  string|null  $installedName  The package name of the version being replaced.
     * @return array<string, mixed> The new version's composer.json.
     *
     * @throws \RuntimeException When the update was rolled back.
     */
    private function verifyUpdateOrRollBack(string $folder, string $previousCopy, string $requestedVersion, ?string $installedName): array
    {
        [$composer, $problem] = $this->runPluginVerify($folder);

        // What was installed must be what was asked for: the same package, the requested release.
        $installedVersion = ltrim((string) ($composer['version'] ?? ''), 'v');
        $problem ??= match (true) {
            $installedVersion !== ltrim($requestedVersion, 'v') => 'the download was version '.($installedVersion ?: 'unknown').', not '.$requestedVersion,
            $installedName !== null && strcasecmp((string) ($composer['name'] ?? ''), $installedName) !== 0 => 'the download was the package '.($composer['name'] ?? 'unknown').', not '.$installedName,
            ! $this->compatibility->isCompatible($this->compatibility->rangeFor($composer)) => 'it does not support Leantime '.$this->appSettings->appVersion,
            default => null,
        };

        if ($problem === null) {
            return $composer;
        }

        Log::error('Plugin '.$folder.' update failed its load check, restoring the previous version: '.$problem);
        $this->pluginArchive->restore($previousCopy, "{$this->pluginDirectory}{$folder}");
        $this->clearCache();

        throw new \RuntimeException(sprintf(__('notification.plugin_update_rolled_back'), $folder, Str::limit($problem, 300)));
    }

    /**
     * Runs `plugin:verify {folder} --json` in a fresh PHP process.
     *
     * Protected (not public, so never reachable over JSON-RPC) only so tests can stand in for the
     * fresh process.
     *
     * @return array{0: array<string, mixed>, 1: string|null} [composer.json of the installed version, problem or null]
     */
    protected function runPluginVerify(string $folder): array
    {
        $php = $this->phpCommand();

        if ($php === null) {
            return [[], 'no PHP command line binary was found to check that it loads'];
        }

        try {
            $process = new Process([$php, APP_ROOT.'/bin/leantime', 'plugin:verify', $folder, '--json'], APP_ROOT, null, null, 120);
            $process->run();
        } catch (\Throwable $e) {
            // Timeout or the process could not start.
            return [[], 'the load check did not complete: '.$e->getMessage()];
        }

        $lines = array_filter(explode("\n", trim($process->getOutput())));
        $result = json_decode((string) end($lines), true);

        if (! $process->isSuccessful() || ! is_array($result) || ($result['ok'] ?? false) !== true) {
            return [[], (string) ($result['error'] ?? trim($process->getErrorOutput().' '.$process->getOutput()))];
        }

        if (! is_array($result['composer'] ?? null)) {
            return [[], 'its composer.json could not be read'];
        }

        return [$result['composer'], null];
    }

    /**
     * The PHP command line that can check an update, or null when this server can't start one.
     *
     * Protected (not public, so never reachable over JSON-RPC) only so tests can stand in for the server.
     */
    protected function phpCommand(): ?string
    {
        // Hosts can switch off starting processes. Then nothing below works either.
        if (! function_exists('proc_open')) {
            return null;
        }

        if ($this->phpCommand !== null) {
            return $this->phpCommand ?: null;
        }

        // Tried by starting them: open_basedir can hide a command from PHP that it may start. First the one
        // with this PHP's own version, on servers that have several.
        $commands = [
            PHP_BINDIR.DIRECTORY_SEPARATOR.'php'.PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION,
            // open_basedir can make looking for it an error. The others are still tried.
            rescue(fn (): string|false => (new PhpExecutableFinder)->find(false), false, false),
            PHP_BINDIR.DIRECTORY_SEPARATOR.'php',
        ];

        foreach (array_unique(array_filter($commands)) as $php) {
            try {
                $process = new Process([$php, '-r', 'echo PHP_SAPI;'], null, null, null, 10);
                $process->run();
                if ($process->isSuccessful() && str_starts_with(trim($process->getOutput()), 'cli')) {
                    return $this->phpCommand = $php;
                }
            } catch (\Throwable $e) {
                Log::info('PHP could not be started as '.$php.': '.$e->getMessage());
            }
        }

        $this->phpCommand = '';

        return null;
    }

    /**
     * Where an update keeps the version it replaced (outside the plugin directory, so the
     * new-plugin scan never mistakes it for a plugin).
     */
    private function previousVersionPath(string $folder): string
    {
        return storage_path('app/plugins-previous/'.$folder);
    }

    /**
     * The package name (composer "name") recorded for an installed plugin folder, if any.
     */
    private function installedNameFor(string $folder): ?string
    {
        $installed = $this->installedPluginFor($folder);

        return $installed !== null && ! empty($installed->name) ? (string) $installed->name : null;
    }

    /**
     * The installed plugin row for a folder, read fresh from the database.
     */
    private function installedPluginFor(string $folder): ?InstalledPlugin
    {
        return collect($this->pluginRepository->getAllPlugins(false) ?: [])
            ->first(fn (InstalledPlugin $plugin): bool => strcasecmp((string) $plugin->foldername, $folder) === 0);
    }

    /**
     * The installed marketplace plugin with this marketplace identifier, if any.
     */
    private function findInstalledMarketplacePlugin(string $identifier): ?InstalledPlugin
    {
        if ($identifier === '') {
            return null;
        }

        return collect($this->pluginRepository->getAllPlugins(false) ?: [])
            ->first(fn (InstalledPlugin $installed): bool => $installed->format === $this->pluginFormat['phar']
                && self::plainIdentifier($this->marketplaceIdentifier($installed)) === self::plainIdentifier($identifier));
    }

    /**
     * Whether this marketplace plugin is installed with a license key, so an update can go ahead
     * without typing the key again.
     *
     * Not @api: only the plugin details dialog needs it.
     */
    public function hasStoredLicenseKey(string $identifier): bool
    {
        return trim((string) $this->findInstalledMarketplacePlugin($identifier)?->license) !== '';
    }

    /**
     * The folder of an installed plugin, by its marketplace identifier; null when it isn't installed.
     *
     * Not @api: only the plugin window needs it.
     */
    #[RequiresPermission(PluginsPermissions::MANAGE, global: true)]
    public function installedFolder(string $identifier): ?string
    {
        $isIt = fn (InstalledPlugin $plugin): bool => strcasecmp($plugin->getIdentifier(), $identifier) === 0;
        $installed = collect($this->getAllPlugins() ?: []);

        // By its own name first. The marketplace may spell it differently.
        return ($installed->first($isIt)
            ?? $installed->first(fn (InstalledPlugin $plugin): bool => strcasecmp($this->marketplaceIdentifier($plugin), $identifier) === 0))?->foldername;
    }

    /**
     * Where people find their license keys in their marketplace account.
     *
     * Not @api: only the plugin details dialog needs it.
     */
    public function licenseKeysUrl(): string
    {
        return $this->marketplaceUrl.'/my-account/my-license-keys/';
    }

    /**
     * Drops a plugin from the stored available updates once it has been updated.
     */
    private function forgetAvailableUpdate(string $folder): void
    {
        $updates = $this->getAvailableUpdates();

        if (! isset($updates[$folder])) {
            return;
        }

        unset($updates[$folder]);
        $this->settingsService->saveSetting('plugins.availableUpdates', json_encode($updates));
    }

    /**
     * Drops "updates for this license ended" for a plugin that has another key now, or is gone. The next
     * check says it again when it is true for the new key.
     */
    private function forgetRenewalUpdate(string $folder): void
    {
        $renewals = $this->getRenewalUpdates();

        if (! isset($renewals[$folder])) {
            return;
        }

        unset($renewals[$folder]);
        $this->settingsService->saveSetting('plugins.renewalUpdates', json_encode($renewals));
    }

    /**
     * One admin notification per plugin and new version (saved after it went out, so a failed
     * send is retried by the next check).
     *
     * @param  string|null  $updatesEndedOn  Set (Y-m-d) for a version the license key doesn't get:
     *                                       the notification then says to renew the updates plan.
     */
    private function notifyUpdateOnce(InstalledPlugin $plugin, string $version, ?string $updatesEndedOn = null): void
    {
        $settingKey = ($updatesEndedOn === null ? 'plugins.updateNotified.' : 'plugins.renewalNotified.').$plugin->foldername;

        if (! isset($plugin->id) || $this->settingsService->getSetting($settingKey) === $version) {
            return;
        }

        // The daily job and a manual check can run at once: only the lock holder sends, and it
        // re-reads the marker inside the lock.
        $lock = Cache::lock('plugins.updateNotify.'.$plugin->foldername, 30);
        if (! $lock->get()) {
            return;
        }

        try {
            if ($this->settingsService->getSetting($settingKey) === $version) {
                return;
            }

            $this->notifyAdmins(
                $plugin->id,
                'plugin_update',
                $updatesEndedOn === null
                    ? sprintf(__('notification.plugin_update_available'), $plugin->name, $version, $plugin->version)
                    : sprintf(__('notification.plugin_update_needs_renewal'), $plugin->name, $version, $plugin->version)
            );
            $this->settingsService->saveSetting($settingKey, $version);
        } catch (\Throwable $e) {
            Log::warning('Could not notify about the update of plugin '.$plugin->foldername.': '.$e->getMessage());
        } finally {
            $lock->release();
        }
    }

    /**
     * Downloads a marketplace archive over verified HTTPS, following at most
     * MAX_DOWNLOAD_REDIRECTS https redirects itself. The marketplace headers (license key,
     * instance id, user count) are sent only to the configured marketplace origin and are never
     * forwarded to a redirect target on another origin.
     *
     * @param  string  $url  The marketplace download URL.
     * @param  array<string, mixed>  $marketplaceHeaders  Headers meant for the marketplace only.
     *
     * @throws MarketplaceUnreachableException When the marketplace doesn't answer.
     * @throws \Exception When a redirect leaves https or the redirect limit is exceeded.
     */
    private function downloadMarketplaceArchive(string $url, array $marketplaceHeaders): Response
    {
        $marketplaceOrigin = self::urlOrigin($this->marketplaceUrl);

        for ($hop = 0; ; $hop++) {
            if (strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https') {
                throw new \Exception(__('notification.plugin_cant_download'));
            }

            $headers = self::urlOrigin($url) === $marketplaceOrigin ? $marketplaceHeaders : [];

            try {
                $response = Http::timeout($this->timeout)
                    ->withOptions(['allow_redirects' => false])
                    ->withHeaders($headers)
                    ->get($url);
            } catch (ConnectionException $e) {
                throw new MarketplaceUnreachableException($e);
            }

            if (! $response->redirect()) {
                return $response;
            }

            $location = (string) $response->header('Location');
            if ($location === '' || $hop >= self::MAX_DOWNLOAD_REDIRECTS) {
                throw new \Exception(__('notification.plugin_cant_download'));
            }

            $url = (string) UriResolver::resolve(new Uri($url), new Uri($location));
        }
    }

    /**
     * The origin (scheme, host, effective port) of a URL, lower-cased.
     */
    private static function urlOrigin(string $url): string
    {
        $uri = new Uri($url);
        $port = $uri->getPort() ?? ($uri->getScheme() === 'https' ? 443 : 80);

        return $uri->getScheme().'://'.$uri->getHost().':'.$port;
    }

    /**
     * Validates the license of a given plugin. A plugin the marketplace can't be asked about
     * (unreachable, or the install ID can't be read) keeps running. The check uses the install ID
     * the plugin was activated with.
     *
     * @param  InstalledPlugin  $plugin  The plugin object for which the license validity is being checked.
     * @return bool Returns true if the license is valid or the plugin is not of the marketplace type; returns false otherwise.
     */
    public function validLicense(InstalledPlugin $plugin): bool
    {

        if ($plugin->getType() !== $this->pluginTypes['marketplace']) {
            return true;
        }

        $instanceId = $this->activatedInstallId((int) $plugin->id);
        if ($instanceId === null) {
            return true;
        }

        $numberOfUsers = $this->usersService->getNumberOfUsers(activeOnly: true, includeApi: false);

        $signature = $this->pharSignature($plugin);

        $response = null;

        try {
            $response = $this->httpClient()->withHeaders([
                'X-License-Key' => $plugin->license,
                'X-Instance-Id' => $instanceId,
                'X-User-Count' => $numberOfUsers,
                'X-Phar-Hash' => $signature,
                'X-Leantime-Version' => $this->appSettings->appVersion,
            ])->get("{$this->marketplaceUrl}/ltmp-api/verify/{$this->marketplaceIdentifier($plugin)}");

        } catch (\Exception $e) {
            Log::error($e);
        }

        // Could not reach the marketplace (transient error); keep the plugin enabled.
        if ($response === null) {
            return true;
        }

        $jsonResult = [];

        try {
            $body = $response->getBody()->getContents();
            $jsonResult = json_decode($body, true);
        } catch (Exception $e) {
            Log::error($e);
        }

        if ($response->ok() && ($jsonResult['valid'] ?? null) === false) {

            // Notify owners of system
            $this->licenseProblems[(int) $plugin->id] = PluginProblem::fromMarketplace($jsonResult, (int) $numberOfUsers);
            if (! $this->enablingByHand) {
                $this->disablePluginNotifyOwner($plugin->id);
            }

            return false;
        }

        // Enabling a plugin again after Disable, or one installed before the ID was recorded. Any
        // other ID than the current one came from the record; saving it again could bring it back
        // after a Disable that ran during this check.
        if ($response->ok() && ($jsonResult['valid'] ?? null) === true && $instanceId === $this->settingsService->getCompanyId()) {
            $this->recordActivation((int) $plugin->id, $instanceId);
        }

        return true;
    }

    /**
     * The header with the signature of a plugin's archive. Without the archive (its files are gone) or
     * when it can't be read there is none: a license can still be released then.
     *
     * @return array<string, array{hash: string, hash_type: string}>
     */
    private function signatureHeader(InstalledPlugin $plugin): array
    {
        // Checked first: where phar.readonly is off, PHP would create the missing archive.
        if (! $this->pluginFilesExist($plugin)) {
            return [];
        }

        try {
            $signature = $this->pharSignature($plugin);
        } catch (\Throwable $e) {
            Log::error('Could not read the archive of plugin '.$plugin->foldername.': '.$e->getMessage());
            $signature = false;
        }

        return $signature === false ? [] : ['X-Phar-Hash' => $signature];
    }

    /**
     * The signature of a marketplace plugin's archive, sent along with license calls.
     *
     * @return array{hash: string, hash_type: string}|false
     */
    protected function pharSignature(InstalledPlugin $plugin): array|false
    {
        $phar = new \Phar(
            Str::finish($this->pluginDirectory, DIRECTORY_SEPARATOR)
            .Str::finish($plugin->foldername, DIRECTORY_SEPARATOR)
            .Str::finish($plugin->foldername, '.phar')
        );

        return $phar->getSignature();
    }

    /**
     * Disables the specified plugin and notifies the owner or administrators of the action.
     *
     * @param  int  $pluginId  The ID of the plugin to disable.
     * @return void
     */
    public function disablePluginNotifyOwner($pluginId)
    {
        $this->clearCache();
        $this->disablePlugin($pluginId);

        $plugin = $this->pluginRepository->getPlugin($pluginId);

        $this->notifyAdmins(
            $pluginId,
            'plugin_license',
            sprintf(
                __('notification.plugin_switched_off'),
                $this->nameForMessage($plugin),
                ($this->licenseProblems[(int) $pluginId] ?? PluginProblem::of('license_not_confirmed'))->message
            )
        );
    }

    /**
     * Disables a plugin that keeps failing requests (called by the core plugin crash breaker)
     * and tells the administrators why.
     *
     * Only the local switch is flipped: the marketplace license stays activated, so turning the
     * plugin back on after a fix needs no new activation. System plugins (from config) can't be
     * disabled here.
     *
     * Not @api: only the crash breaker calls it.
     *
     * @param  string  $pluginFolder  The plugin's folder name.
     * @param  string  $lastError  The message of the error that tripped the breaker.
     * @return bool Whether a plugin was disabled.
     */
    public function disableAfterFailures(string $pluginFolder, string $lastError): bool
    {
        $plugin = collect($this->pluginRepository->getAllPlugins(true))
            ->first(fn (InstalledPlugin $installed): bool => strcasecmp($installed->foldername, $pluginFolder) === 0);

        if ($plugin === null) {
            Log::error('Plugin '.$pluginFolder.' keeps failing requests but is not a disableable plugin (system plugin or not installed): '.$lastError);

            return false;
        }

        $this->pluginRepository->disablePlugin($plugin->id);
        $this->clearCache();

        Log::error('Disabled plugin '.$plugin->foldername.' after repeated errors: '.$lastError);
        PluginDisabled::dispatch(plugin: (string) $plugin->foldername);

        $this->notifyAdmins(
            $plugin->id,
            'plugin_failing',
            sprintf(self::translatedOr('notification.plugin_disabled_after_errors', "The plugin '%s' was turned off because it kept causing errors: %s"), $plugin->name, Str::limit($lastError, 200))
        );

        return true;
    }

    /**
     * Sets a plugin's supported range and whether this Leantime version is in it, read from the
     * plugin's composer.json. A plugin without a readable composer.json declares no range, so it
     * gets the undeclared (3.x) range: its folder may still hold a register.php or routes.php.
     *
     * @param  string|null  $leantimeVersion  The version to check against; default the running one.
     * @return InstalledPlugin The same plugin, for chaining.
     */
    private function applyCompatibility(InstalledPlugin $plugin, ?string $leantimeVersion = null): InstalledPlugin
    {
        $composer = $this->readComposer((string) $plugin->foldername) ?? [];

        $plugin->requires = $this->compatibility->rangeFor($composer);
        $plugin->compatible = $this->compatibility->isCompatible($plugin->requires, $leantimeVersion);
        $plugin->needsLeantime = $plugin->compatible ? null : $this->compatibility->newerLeantimeNeeded($plugin->requires, $leantimeVersion ?? $this->appSettings->appVersion);

        return $plugin;
    }

    /**
     * The decoded composer.json of an installed plugin (folder or phar), or null when missing.
     *
     * @return array<string, mixed>|null
     */
    private function readComposer(string $pluginFolder): ?array
    {
        if (preg_match('/^[A-Za-z0-9_-]+$/', $pluginFolder) !== 1) {
            return null;
        }

        $pluginPath = Str::finish($this->pluginDirectory, DIRECTORY_SEPARATOR).$pluginFolder.DIRECTORY_SEPARATOR;
        foreach ([$pluginPath.'composer.json', "phar://{$pluginPath}{$pluginFolder}.phar/composer.json"] as $composerPath) {
            if (! @file_exists($composerPath)) {
                continue;
            }
            $composer = json_decode((string) @file_get_contents($composerPath), true);

            return is_array($composer) ? $composer : null;
        }

        return null;
    }

    /**
     * Drops the plugins that don't support this Leantime version from an enabled-plugin list,
     * and tells the administrators once per plugin version and Leantime version. System plugins
     * (from config) are left alone: the deployment that configures them owns their compatibility.
     *
     * @param  array<string, InstalledPlugin>  $plugins  Enabled plugins keyed by folder.
     * @return array<string, InstalledPlugin>
     */
    private function withoutIncompatible(array $plugins): array
    {
        foreach ($plugins as $folder => $plugin) {
            // System plugins come from the deployment's config: whoever configures them owns their compatibility.
            if ($plugin->type === $this->pluginTypes['system'] || $plugin->compatible !== false) {
                continue;
            }

            unset($plugins[$folder]);
            Log::warning('Not loading plugin '.$plugin->foldername.' '.$plugin->version.': it supports Leantime '.$plugin->requires.', this is '.$this->appSettings->appVersion);

            try {
                $this->notifyIncompatibleOnce($plugin);
            } catch (\Throwable $e) {
                Log::warning('Could not notify about incompatible plugin '.$plugin->foldername.': '.$e->getMessage());
            }
        }

        return $plugins;
    }

    /**
     * One admin notification per plugin version and Leantime version, not one per cache rebuild.
     */
    private function notifyIncompatibleOnce(InstalledPlugin $plugin): void
    {
        $settingKey = 'plugins.incompatibleNotified.'.$plugin->foldername;
        $marker = $plugin->version.'|'.$this->appSettings->appVersion;

        if (! isset($plugin->id) || $this->settingsService->getSetting($settingKey) === $marker) {
            return;
        }

        // Several workers rebuild the list at once after an update: only the lock holder sends,
        // and it re-reads the marker inside the lock. The others skip (the holder covers them).
        $lock = Cache::lock('plugins.incompatibleNotify.'.$plugin->foldername, 30);
        if (! $lock->get()) {
            return;
        }

        try {
            if ($this->settingsService->getSetting($settingKey) === $marker) {
                return;
            }

            $this->notifyAdmins(
                $plugin->id,
                'plugin_incompatible',
                sprintf(
                    self::translatedOr('notification.plugin_incompatible_paused', "The plugin '%s' (v%s) doesn't support Leantime %s (it supports %s), so it is not being loaded. Update the plugin to turn it back on."),
                    $plugin->name, $plugin->version, $this->appSettings->appVersion, $plugin->requires)
            );
            // Only after the notification went out, so a failed send is retried on the next rebuild.
            $this->settingsService->saveSetting($settingKey, $marker);
        } finally {
            $lock->release();
        }
    }

    /**
     * The translation of $key, or $english when the language isn't loaded yet (an error early in a
     * request or console boot): an admin notification must never read as a bare language key.
     */
    private static function translatedOr(string $key, string $english): string
    {
        // Without a loaded language the lookup gives the bare key (or nothing at all).
        $text = (string) __($key);

        return $text !== '' && $text !== $key ? $text : $english;
    }

    /**
     * Sends an in-app notification about a plugin to every administrator and owner.
     */
    private function notifyAdmins(int $pluginId, string $type, string $message): void
    {
        $userService = app()->make(UsersService::class);
        $notificationService = app()->make(Notifications::class);

        $admins = collect($userService->getAll())->filter(fn ($user): bool => in_array((string) $user['role'], Roles::keysAtLeast(Roles::$admin), true));

        $notifications = $admins->map(fn ($admin): array => [
            'userId' => $admin['id'],
            'read' => '0',
            'type' => $type,
            'module' => 'plugins',
            'moduleId' => $pluginId,
            'message' => $message,
            'datetime' => dtHelper()->dbNow()->formatDateTimeForDb(), // UTC; date() is the user's tz here (#3201)
            'url' => '/plugins/myapps',
            'authorId' => 1,
        ])->values()->toArray();

        $notificationService->addNotifications($notifications);
    }

    /**
     * The installation-cache key of the enabled-plugin list for the running Leantime version.
     */
    private function enabledPluginsCacheKey(): string
    {
        return 'plugins.enabledPlugins.'.$this->appSettings->appVersion;
    }

    /**
     * Deactivates the specified plugin by performing necessary operations
     * such as sending a request to the marketplace and validating the response.
     *
     * The license is released from the install ID it was activated with, also when this
     * installation has another one by now.
     *
     * @param  InstalledPlugin  $plugin  The plugin instance to be deactivated.
     * @return bool Returns true if the plugin was successfully deactivated
     *              or does not require deactivation; false otherwise.
     */
    public function deactivate(InstalledPlugin $plugin): bool
    {
        if ($plugin->getType() !== $this->pluginTypes['marketplace']) {
            return true;
        }

        $instanceId = $this->activatedInstallId((int) $plugin->id);
        if ($instanceId === null) {
            return true;
        }

        $released = $this->releaseLicense($plugin, $instanceId);

        // Released: enabling the plugin again activates it with the install ID of that moment.
        // Without a clear answer the ID stays, so the next attempt releases the same activation.
        if ($released === true) {
            try {
                $this->pluginRepository->clearActivatedInstallId((int) $plugin->id, (string) $plugin->license, $instanceId);
            } catch (\Exception $e) {
                Log::error('Could not clear the install ID plugin '.$plugin->id.' was activated with: '.$e->getMessage());
            }
        }

        return $released !== false;
    }

    /**
     * Asks the marketplace to release a plugin's license from an install ID.
     *
     * @return bool|null True when it is released, false when the marketplace refused, null without a
     *                   clear answer (it could not be reached).
     */
    private function releaseLicense(InstalledPlugin $plugin, string $instanceId): ?bool
    {
        $numberOfUsers = $this->usersService->getNumberOfUsers(activeOnly: true, includeApi: false);

        $response = null;

        try {
            $response = $this->verifiedHttpClient()->timeout(self::BROWSE_TIMEOUT)->withHeaders([
                'X-License-Key' => $plugin->license,
                'X-Instance-Id' => $instanceId,
                'X-User-Count' => $numberOfUsers,
                'X-Leantime-Version' => $this->appSettings->appVersion,
            ] + $this->signatureHeader($plugin))->get("{$this->marketplaceUrl}/ltmp-api/deactivate/{$this->marketplaceIdentifier($plugin)}");

        } catch (\Exception $e) {
            Log::error($e);
        }

        if ($response === null) {
            return null;
        }

        $jsonResult = $response->json();

        if ($response->ok() && ($jsonResult['valid'] ?? null) === false) {
            Log::warning($jsonResult['error'] ?? 'The marketplace did not release the license of plugin '.$plugin->foldername);

            return false;
        }

        return $response->ok() && ($jsonResult['valid'] ?? null) === true ? true : null;
    }

    /**
     * Runs a single plugin lifecycle action (install, enable, disable, remove) and
     * returns the notification descriptor describing the outcome.
     *
     * The returned array is a [messageKey, type] pair where messageKey is a language
     * key and type is the notification severity ('success' or 'error'). This keeps the
     * dynamic dispatch and notification-key assembly out of the controller.
     *
     * @param  string  $action  One of: install, enable, disable, remove, update.
     * @param  mixed  $id  The plugin identifier (folder name for install, numeric id otherwise).
     * @return array{0: string, 1: string} A [messageKey, type] notification descriptor.
     *
     * @throws \InvalidArgumentException If the action is not a supported lifecycle action.
     * @throws PluginChangeRefusedException When the plugin is still on, or plugins can only be turned on and off here.
     * @throws BindingResolutionException
     *
     * @api
     */
    #[RequiresPermission(PluginsPermissions::MANAGE, global: true)]
    public function performPluginAction(string $action, mixed $id): array
    {
        $allowedActions = ['install', 'enable', 'disable', 'remove', 'update'];

        if (! in_array($action, $allowedActions, true)) {
            throw new \InvalidArgumentException("Unsupported plugin action: {$action}");
        }

        if ($action === 'disable') {
            // The key it has once it is its turn is the one that is released.
            $plugin = $this->pluginRepository->getPlugin((int) $id);
            $succeeded = $plugin !== false && ($this->oneAtATime($plugin, fn (): bool => $this->disablePlugin((int) $id)) ?? false);
        } else {
            $succeeded = $this->{"{$action}Plugin"}($id);
        }

        if (! $succeeded && $action === 'enable') {
            $plugin = $this->pluginRepository->getPlugin((int) $id);
            if ($plugin !== false && $this->applyCompatibility($plugin)->compatible === false) {
                return ['notification.plugin_incompatible', 'error'];
            }
        }

        if ($succeeded && $action === 'remove') {
            return [match (true) {
                $this->dataLeftBehind && $this->licenseStillInUse => 'notification.plugin_remove_data_left_license_in_use',
                $this->dataLeftBehind => 'notification.plugin_remove_data_left',
                $this->licenseStillInUse => 'notification.plugin_remove_license_in_use',
                default => 'notification.plugin_remove_success',
            }, 'success'];
        }

        return $succeeded
            ? ["notification.plugin_{$action}_success", 'success']
            : ["notification.plugin_{$action}_error", 'error'];
    }

    /**
     * Aggregates the CSS contributed by enabled plugins into a single payload.
     *
     * Runs the 'pluginCss' filter to collect the list of plugin CSS files, keeps only
     * the files that actually exist under APP_ROOT/plugins, reads their contents and
     * concatenates them into one string.
     *
     * @return string The combined CSS contents of all registered, existing plugin files.
     *
     * @api
     */
    public function getAggregatedPluginCss(): string
    {
        $cssFiles = self::dispatch_filter('pluginCss', []);

        $cssStrs = collect($cssFiles)
            ->filter(fn ($file): bool => file_exists(APP_ROOT."/plugins/$file"))
            ->map(fn ($file): string|false => file_get_contents(APP_ROOT."/plugins/$file"))
            ->all();

        return implode('', $cssStrs);
    }

    /**
     * Clears cached data related to installation, sessions, and predefined file paths.
     *
     * Removes cached domain events, commands, and enabled plugins from the installation cache store.
     * Clears specific session variables related to template paths and composers.
     * Deletes stored cached files for view paths and composer paths in the framework's storage.
     *
     * @return void
     */
    public function clearCache()
    {
        Cache::store('installation')->forget('domainEvents');
        Cache::store('installation')->forget(EventDispatcher::domainCacheKey('domainEvents'));
        Cache::store('installation')->forget(EventDispatcher::domainCacheKey('domainRoutes'));
        Cache::store('installation')->forget('commands');
        Cache::store('installation')->forget('plugins.enabledPlugins');
        Cache::store('installation')->forget($this->enabledPluginsCacheKey());
        // Permission engine caches — a documented cache clear must bust them too, or a
        // newly-shipped domain/plugin permission class stays invisible (and acts as a recovery
        // path if the provider cache ever goes stale). Provider discovery is code-derived and
        // lives on the installation store; the role->permission map/meta come from this
        // instance's database and live on the instance store, so the engine flushes those.
        Cache::store('installation')->forget('permissionProviders');
        app(\Leantime\Core\Auth\Permissions\PermissionService::class)->flushCache();

        session()->forget('template_paths');
        session()->forget('composers');

        $files = app()->make(\Illuminate\Filesystem\Filesystem::class);
        $viewPathCachePath = storage_path('framework/viewPaths.php');
        $files->delete($viewPathCachePath);

        $composerPathCachePath = storage_path('framework/composerPaths.php');
        $files->delete($composerPathCachePath);

        // Compiled Blade views are invalidated by the source file's mtime, which a phar-packaged
        // plugin does not change across releases, so an upgraded plugin kept executing its OLD
        // templates (including already-fixed crashes) until someone cleared the folder by hand
        // (#3594). Plugin changes are rare, so recompiling everything once is cheap.
        $compiledViewsPath = config('view.compiled');
        if (is_string($compiledViewsPath) && $files->isDirectory($compiledViewsPath)) {
            foreach ($files->glob($compiledViewsPath.'/*.php') as $compiledView) {
                $files->delete($compiledView);
            }
        }
    }
}

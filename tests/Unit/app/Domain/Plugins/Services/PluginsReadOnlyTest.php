<?php

namespace Unit\app\Domain\Plugins\Services;

use Codeception\Test\Feature\Stub;
use Illuminate\Support\Facades\Http;
use Leantime\Core\Configuration\AppSettings;
use Leantime\Core\Configuration\Environment;
use Leantime\Core\Db\Db as DbCore;
use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\Plugins\PluginCompatibility;
use Leantime\Core\UI\Template;
use Leantime\Domain\Plugins\Controllers\Myapps;
use Leantime\Domain\Plugins\Exceptions\PluginChangeRefusedException;
use Leantime\Domain\Plugins\Models\MarketplacePlugin;
use Leantime\Domain\Plugins\Repositories\Plugins as PluginRepository;
use Leantime\Domain\Plugins\Services\PluginList;
use Leantime\Domain\Plugins\Services\Plugins;
use Leantime\Domain\Setting\Services\Setting as SettingsService;
use Leantime\Domain\Users\Services\Users as UsersService;
use Unit\app\Domain\Install\SqliteStandInForInstalledDatabase;
use Unit\TestCase;

/**
 * LEAN_PLUGINS_READ_ONLY, for servers where several installs share one plugin folder: nothing that
 * writes to the folder runs, whichever way it is asked for, and no license key is sent. Turning
 * plugins on and off, and changing a key, still work.
 */
final class PluginsReadOnlyTest extends TestCase
{
    use Stub;

    private const KEY = 'MADE-UP-KEY-1234';

    private string $pluginFolder;

    /** @var array<string, mixed> */
    private array $settings = [];

    private SqliteStandInForInstalledDatabase $database;

    protected function setUp(): void
    {
        parent::setUp();

        $this->settings = ['plugins.autoUpdate' => '1', 'plugins.availableUpdates' => '{"Notes":"1.1.0"}', 'plugins.renewalUpdates' => '{"Notes":{"version":"2.0.0","endedOn":"2026-01-01"}}'];
        $this->pluginFolder = sys_get_temp_dir().'/leantime-plugins-'.bin2hex(random_bytes(6)).'/';
        foreach (['Notes', 'ByHand'] as $folder) {
            mkdir($this->pluginFolder.$folder, 0777, true);
            file_put_contents($this->pluginFolder.$folder.'/composer.json', json_encode(['name' => 'acme/'.strtolower($folder), 'version' => '1.0.0']));
        }
        touch($this->pluginFolder.'Notes/Notes.phar');

        $this->database = new SqliteStandInForInstalledDatabase;
        $this->database->statement('CREATE TABLE zp_plugins (id INTEGER PRIMARY KEY, name TEXT, enabled INTEGER, description TEXT, version TEXT, installdate TEXT, foldername TEXT, homepage TEXT, authors TEXT, license TEXT, format TEXT, "activatedInstallId" TEXT)');
        $this->database->table('zp_plugins')->insert([
            'id' => 3, 'name' => 'acme/notes', 'enabled' => 0, 'description' => '', 'version' => '1.0.0', 'installdate' => '2026-12-01 00:00:00',
            'foldername' => 'Notes', 'homepage' => '', 'authors' => '[]', 'license' => 'OLD-MADE-UP-KEY', 'format' => 'phar', 'activatedInstallId' => null,
        ]);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->pluginFolder));
        parent::tearDown();
    }

    private function service(bool $readOnly = true): Plugins
    {
        $settings = new AppSettings;
        $settings->appVersion = '3.18.0';
        $config = new Environment;
        $config->set(['plugins' => '', 'pluginsReadOnly' => $readOnly]);

        return $this->make(Plugins::class, [
            'pluginDirectory' => $this->pluginFolder,
            'config' => $config,
            'appSettings' => $settings,
            'compatibility' => new PluginCompatibility($settings),
            'pluginRepository' => new PluginRepository($this->make(DbCore::class, ['getConnection' => fn (): SqliteStandInForInstalledDatabase => $this->database])),
            'settingsService' => $this->make(SettingsService::class, [
                'getCompanyId' => 'install-1',
                'getSetting' => fn (string $key, mixed $default = false) => $this->settings[$key] ?? $default,
                'saveSetting' => function (string $key, mixed $value): bool {
                    $this->settings[$key] = $value;

                    return true;
                },
            ]),
            'usersService' => $this->make(UsersService::class, ['getNumberOfUsers' => 4]),
            'pharSignature' => ['hash' => 'x', 'hash_type' => 'SHA-256'],
            'clearCache' => null,
            'marketplaceUrl' => 'https://marketplace.test',
        ]);
    }

    /** @return array<int, string> */
    private function files(): array
    {
        return array_values(array_diff(scandir($this->pluginFolder), ['.', '..']));
    }

    public function test_it_is_off_unless_the_config_turns_it_on(): void
    {
        $this->assertFalse((new Environment)->get('pluginsReadOnly'));

        $_ENV['LEAN_PLUGINS_READ_ONLY'] = 'true';
        try {
            $this->assertTrue((new Environment)->get('pluginsReadOnly'));
        } finally {
            unset($_ENV['LEAN_PLUGINS_READ_ONLY']);
        }
    }

    public function test_nothing_is_installed_updated_or_deleted_whichever_way_it_is_asked_for(): void
    {
        Http::fake();
        $row = $this->database->table('zp_plugins')->where('id', 3)->first();
        $fromStore = build(new MarketplacePlugin)->set('identifier', 'acme_week')->set('license', self::KEY)->get();

        foreach ([
            fn (Plugins $service): false|string => $service->installPlugin('ByHand'),
            fn (Plugins $service): int => $service->installWithKey('acme_week', self::KEY),
            fn (Plugins $service) => $service->installMarketplacePlugin($fromStore, '1.0.0'),
            fn (Plugins $service) => $service->installAgain(3),
            fn (Plugins $service): bool => $service->updatePlugin(3),
            fn (Plugins $service): bool => $service->removePlugin(3),
            fn (Plugins $service): array => $service->performPluginAction('install', 'ByHand'),
            fn (Plugins $service): array => $service->performPluginAction('update', 3),
            fn (Plugins $service): array => $service->performPluginAction('remove', 3),
        ] as $nr => $change) {
            try {
                $change($this->service());
                $this->fail('Way '.$nr.' was not refused');
            } catch (PluginChangeRefusedException $e) {
                $this->assertSame(__('notification.plugins_read_only'), $e->getMessage());
                $this->assertSame(409, $e->getStatusCode());
            }
        }

        Http::assertNothingSent();
        $this->assertSame(['ByHand', 'Notes'], $this->files());
        $this->assertEquals([$row], $this->database->table('zp_plugins')->get()->all());
    }

    public function test_a_new_key_cannot_put_missing_files_back(): void
    {
        Http::fake();
        unlink($this->pluginFolder.'Notes/Notes.phar');

        try {
            $this->service()->changeLicenseKey(3, self::KEY);
            $this->fail('It was installed again');
        } catch (PluginChangeRefusedException) {
            Http::assertNothingSent();
        }

        $this->assertSame('OLD-MADE-UP-KEY', $this->database->table('zp_plugins')->value('license'));
    }

    public function test_turning_on_and_off_and_changing_the_key_still_work(): void
    {
        Http::fake(['*' => Http::response(['valid' => true])]);
        $service = $this->service();

        $this->assertNull($service->changeLicenseKey(3, self::KEY));
        $this->assertSame(['notification.plugin_enable_success', 'success'], $service->performPluginAction('enable', 3));
        $this->assertSame(1, (int) $this->database->table('zp_plugins')->value('enabled'));
        $this->assertSame(['notification.plugin_disable_success', 'success'], $service->performPluginAction('disable', 3));
        $this->assertSame(0, (int) $this->database->table('zp_plugins')->value('enabled'));
    }

    public function test_the_daily_job_does_nothing_and_no_update_is_offered(): void
    {
        Http::fake();

        $this->assertSame([], array_filter($this->service()->runScheduledUpdates()));
        Http::assertNothingSent();

        // Both were found before the folder became read-only.
        $this->assertSame('1.1.0', $this->service(false)->getAllPlugins()['Notes']->availableUpdate);
        $plugin = $this->service()->getAllPlugins()['Notes'];
        $this->assertNull($plugin->availableUpdate);
        $this->assertNull($plugin->renewalUpdate);
    }

    public function test_saving_the_plugin_settings_keeps_the_automatic_updates_that_are_not_on_the_form(): void
    {
        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }

        foreach ([[true, '1'], [false, '0']] as [$readOnly, $autoUpdate]) {
            $service = $this->service($readOnly);
            $controller = (new \ReflectionClass(Myapps::class))->newInstanceWithoutConstructor();
            (new \ReflectionProperty($controller, 'tpl'))->setValue($controller, $this->make(Template::class, ['assign' => null, 'setNotification' => null]));
            (new \ReflectionProperty($controller, 'incomingRequest'))->setValue($controller, IncomingRequest::create('/plugins/myapps', 'POST', ['pluginSettingsShown' => '1']));
            $controller->init($service, $this->make(PluginList::class));

            $controller->post([]);

            $this->assertSame($autoUpdate, $this->settings['plugins.autoUpdate']);
            $this->assertSame('0', $this->settings['plugins.showStorePictures']);
        }
    }
}

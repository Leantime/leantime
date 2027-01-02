<?php

namespace Unit\app\Domain\Plugins\Services;

use Codeception\Test\Feature\Stub;
use Leantime\Core\Configuration\AppSettings;
use Leantime\Core\Configuration\Environment;
use Leantime\Core\Db\Db as DbCore;
use Leantime\Core\Plugins\PluginCompatibility;
use Leantime\Domain\Plugins\Models\InstalledPlugin;
use Leantime\Domain\Plugins\Repositories\Plugins as PluginRepository;
use Leantime\Domain\Plugins\Services\Plugins;
use Leantime\Domain\Setting\Repositories\Setting as SettingRepository;
use Leantime\Domain\Setting\Services\Setting as SettingsService;
use Leantime\Domain\Setting\Services\SettingCache;
use Unit\app\Domain\Install\SqliteStandInForInstalledDatabase;
use Unit\TestCase;

/**
 * "Turn on all" is about plugins that were installed and never turned on. That is in the database, so it is
 * the same for every owner, and still there after signing out.
 */
final class NeverTurnedOnTest extends TestCase
{
    use Stub;

    private SqliteStandInForInstalledDatabase $database;

    private string $pluginFolder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pluginFolder = sys_get_temp_dir().'/leantime-plugins-'.bin2hex(random_bytes(6)).'/';
        $this->database = new SqliteStandInForInstalledDatabase;
        $this->database->statement('CREATE TABLE zp_plugins (id INTEGER PRIMARY KEY, name TEXT, enabled INTEGER, description TEXT, version TEXT, installdate TEXT, foldername TEXT, homepage TEXT, authors TEXT, license TEXT, format TEXT, "activatedInstallId" TEXT)');
        $this->database->statement('CREATE TABLE IF NOT EXISTS zp_settings ("key" TEXT PRIMARY KEY, value TEXT)');
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->pluginFolder));
        parent::tearDown();
    }

    /** What one request has: nothing of it is left for the next one, whoever sends that. */
    private function request(): Plugins
    {
        session()->flush();
        $settings = new AppSettings;
        $settings->appVersion = '3.18.0';
        $db = $this->make(DbCore::class, ['getConnection' => fn (): SqliteStandInForInstalledDatabase => $this->database]);
        $repository = $this->construct(SettingRepository::class, [$db, new SettingCache], ['checkIfInstalled' => true]);

        return $this->make(Plugins::class, [
            'pluginDirectory' => $this->pluginFolder,
            'config' => $this->make(Environment::class, ['plugins' => '']),
            'appSettings' => $settings,
            'compatibility' => new PluginCompatibility($settings),
            'pluginRepository' => new PluginRepository($db),
            'settingsService' => $this->make(SettingsService::class, ['settingsRepo' => $repository]),
            'clearCache' => null,
            'marketplaceUrl' => 'https://marketplace.test',
        ]);
    }

    /** Saves a plugin as an install does, once its files are there. */
    private function install(string $folder, ?Plugins $request = null): int
    {
        @mkdir($this->pluginFolder.$folder, 0777, true);
        file_put_contents($this->pluginFolder.$folder.'/composer.json', json_encode(['name' => 'acme/'.strtolower($folder), 'version' => '1.0.0', 'description' => '', 'homepage' => '', 'authors' => []]));
        $request ??= $this->request();
        $plugin = $request->createPluginFromComposer($folder);

        return (new \ReflectionMethod(Plugins::class, 'recordInstalledPlugin'))->invoke($request, $plugin);
    }

    public function test_it_is_known_to_the_next_request_of_anyone(): void
    {
        $ids = [$this->install('Notes'), $this->install('Week')];

        $this->assertSame($ids, $this->request()->neverTurnedOn($ids));
        $this->assertSame($ids, $this->request()->neverTurnedOn($ids));
    }

    public function test_two_installs_at_the_same_time_are_both_known(): void
    {
        // Both read what there is before one of them saves.
        $first = $this->request();
        $second = $this->request();
        $first->neverTurnedOn([1, 2]);
        $second->neverTurnedOn([1, 2]);

        $ids = [$this->install('Notes', $first), $this->install('Week', $second)];

        $this->assertSame($ids, $this->request()->neverTurnedOn($ids));
    }

    public function test_turned_on_and_off_again_it_is_not_new(): void
    {
        $ids = [$this->install('Notes'), $this->install('Week')];

        $this->assertTrue($this->request()->enablePlugin($ids[0]));
        $this->assertSame([$ids[1]], $this->request()->neverTurnedOn($ids));

        $this->request()->disablePlugin($ids[0]);
        $this->assertSame([$ids[1]], $this->request()->neverTurnedOn($ids));

        // An update of a plugin that someone turned off doesn't make it new either.
        $this->install('Notes');
        $this->assertSame([$ids[1]], $this->request()->neverTurnedOn($ids));
    }

    public function test_a_deleted_plugin_leaves_nothing_behind(): void
    {
        $id = $this->install('Notes');
        $service = $this->request();
        $plugin = $this->make(InstalledPlugin::class, ['id' => $id, 'foldername' => 'Notes', 'name' => 'acme/notes', 'enabled' => false, 'format' => 'folder', 'compatible' => false, 'license' => '']);
        (new \ReflectionMethod(Plugins::class, 'removeInstalledPlugin'))->invoke($service, $id, $plugin);

        $this->assertSame(0, $this->database->table('zp_settings')->where('key', 'like', 'plugins.neverTurnedOn.%')->count());
    }

    public function test_plugins_from_before_this_was_noted_stay_out(): void
    {
        $this->database->table('zp_plugins')->insert(['id' => 5, 'name' => 'acme/old', 'enabled' => 0, 'foldername' => 'Old', 'format' => 'folder']);

        $this->assertSame([], $this->request()->neverTurnedOn([5]));
        $this->assertSame([], $this->request()->neverTurnedOn([]));
    }
}

<?php

namespace Unit\app\Domain\Plugins\Services;

use Codeception\Test\Feature\Stub;
use Illuminate\Database\Query\Expression;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Leantime\Core\Configuration\AppSettings;
use Leantime\Core\Configuration\Environment;
use Leantime\Core\Db\Db as DbCore;
use Leantime\Core\Http\Responses\JsonRpcErrorResponse;
use Leantime\Core\Plugins\PluginCompatibility;
use Leantime\Domain\Plugins\Exceptions\PluginChangeRefusedException;
use Leantime\Domain\Plugins\Repositories\Plugins as PluginRepository;
use Leantime\Domain\Plugins\Services\Plugins;
use Leantime\Domain\Setting\Services\Setting as SettingsService;
use Leantime\Domain\Users\Services\Users as UsersService;
use Unit\app\Domain\Install\SqliteStandInForInstalledDatabase;
use Unit\TestCase;

/**
 * Deleting a plugin runs its own clean-up, releases its license and removes its files. When the
 * clean-up fails, nothing is deleted. A plugin that is on has to be turned off first.
 */
final class DeletePluginTest extends TestCase
{
    use Stub;

    /** What the test plugin's clean-up does. */
    public static ?\Closure $cleanUp = null;

    /** @var array<int, string> */
    private array $calls = [];

    private string $pluginFolder;

    private SqliteStandInForInstalledDatabase $database;

    protected function setUp(): void
    {
        parent::setUp();
        $this->calls = [];
        self::$cleanUp = function (): bool {
            $this->calls[] = 'clean up';

            return true;
        };
        $this->pluginFolder = sys_get_temp_dir().'/leantime-plugins-'.bin2hex(random_bytes(6)).'/';
        mkdir($this->pluginFolder.'DeleteMe/Services', 0777, true);
        file_put_contents($this->pluginFolder.'DeleteMe/composer.json', json_encode(['name' => 'acme/delete-me', 'version' => '1.0.0']));

        $this->database = new SqliteStandInForInstalledDatabase;
        $this->database->statement('CREATE TABLE zp_plugins (id INTEGER PRIMARY KEY, name TEXT, enabled INTEGER, description TEXT, version TEXT, installdate TEXT, foldername TEXT, homepage TEXT, authors TEXT, license TEXT, format TEXT, "activatedInstallId" TEXT)');
        $this->row(3);
    }

    protected function tearDown(): void
    {
        chmod($this->pluginFolder, 0777);
        exec('rm -rf '.escapeshellarg($this->pluginFolder));
        self::$cleanUp = null;
        parent::tearDown();
    }

    private function row(int $id, array $values = []): void
    {
        $this->database->table('zp_plugins')->insert($values + [
            'id' => $id, 'name' => 'acme/delete-me', 'enabled' => 0, 'description' => '', 'version' => '1.0.0', 'installdate' => '2026-12-01 00:00:00',
            'foldername' => 'DeleteMe', 'homepage' => '', 'authors' => '[]', 'license' => '', 'format' => 'folder', 'activatedInstallId' => null,
        ]);
    }

    /** @param array<string, mixed> $overrides */
    private function service(array $overrides = []): Plugins
    {
        $settings = new AppSettings;
        $settings->appVersion = '3.18.0';

        return $this->make(Plugins::class, $overrides + [
            'pluginDirectory' => $this->pluginFolder,
            'config' => $this->make(Environment::class, ['plugins' => '']),
            'appSettings' => $settings,
            'compatibility' => new PluginCompatibility($settings),
            'pluginRepository' => new PluginRepository($this->make(DbCore::class, ['getConnection' => fn (): SqliteStandInForInstalledDatabase => $this->database])),
            'settingsService' => $this->make(SettingsService::class, ['getSetting' => '[]', 'saveSetting' => true, 'getCompanyId' => 'install-now']),
            'getPluginClassName' => DeleteMePluginStub::class,
            'clearCache' => null,
            'marketplaceUrl' => 'https://marketplace.test',
            'usersService' => $this->make(UsersService::class, ['getNumberOfUsers' => 4]),
            'pharSignature' => ['hash' => 'x', 'hash_type' => 'SHA-256'],
        ]);
    }

    private function rows(): int
    {
        return $this->database->table('zp_plugins')->count();
    }

    public function test_the_data_the_files_and_every_row_go(): void
    {
        $this->row(4, ['enabled' => 0]);
        Cache::put('isDeleteMeInstalled', true, 60);

        $this->assertSame(['notification.plugin_remove_success', 'success'], $this->service()->performPluginAction('remove', 3));

        $this->assertSame(['clean up'], $this->calls);
        $this->assertSame(0, $this->rows());
        $this->assertSame(['.', '..'], scandir($this->pluginFolder));
        $this->assertFalse(Cache::has('isDeleteMeInstalled'), 'added again, it has to make its tables again');
    }

    public function test_a_plugin_that_is_on_is_not_deleted_whoever_asks(): void
    {
        $this->database->table('zp_plugins')->where('id', 3)->update(['enabled' => 1]);

        foreach (['removePlugin' => [3], 'performPluginAction' => ['remove', 3]] as $action => $arguments) {
            try {
                $this->service()->{$action}(...$arguments);
                $this->fail('It was deleted while it was on');
            } catch (PluginChangeRefusedException $e) {
                $this->assertSame('Delete Me is still on, so it was not deleted. Turn it off first, then delete it.', $e->getMessage());
            }
        }

        $this->assertSame([], $this->calls, 'its data is still there');
        $this->assertSame(1, $this->rows());
        $this->assertDirectoryExists($this->pluginFolder.'DeleteMe');
    }

    public function test_the_api_says_why_a_plugin_was_not_deleted(): void
    {
        $answer = json_decode(JsonRpcErrorResponse::fromException(PluginChangeRefusedException::stillOn('Notes'), 1)->toResponse(new Request)->getContent(), true);

        $this->assertSame(-32005, $answer['error']['code']);
        $this->assertSame('Notes is still on, so it was not deleted. Turn it off first, then delete it.', $answer['error']['message']);
    }

    public function test_turning_a_plugin_off_keeps_its_data_and_then_it_can_be_deleted(): void
    {
        $this->database->table('zp_plugins')->where('id', 3)->update(['enabled' => 1]);
        $service = $this->service();

        $this->assertSame(['notification.plugin_disable_success', 'success'], $service->performPluginAction('disable', 3));

        $this->assertSame([], $this->calls);
        $this->assertSame(1, $this->rows());
        $this->assertDirectoryExists($this->pluginFolder.'DeleteMe');

        $this->assertTrue($service->removePlugin(3));
        $this->assertSame(['clean up'], $this->calls);
        $this->assertSame(0, $this->rows());
    }

    public function test_a_plugin_that_was_installed_twice_is_on_as_long_as_one_row_is(): void
    {
        $this->database->table('zp_plugins')->where('id', 3)->update(['enabled' => 1]);
        $this->row(4);
        $service = $this->service();

        $this->assertSame([3, true], [$service->getAllPlugins()['DeleteMe']->id, $service->getAllPlugins()['DeleteMe']->enabled]);
        // The other way round, the page knows the first row and still says that it is on.
        $this->database->table('zp_plugins')->update(['enabled' => new Expression('1 - enabled')]);
        $this->assertSame([3, true], [$service->getAllPlugins()['DeleteMe']->id, $service->getAllPlugins()['DeleteMe']->enabled]);
        $this->database->table('zp_plugins')->update(['enabled' => new Expression('1 - enabled')]);

        try {
            $service->removePlugin(4);
            $this->fail('The files of a plugin that is on were deleted');
        } catch (PluginChangeRefusedException) {
            $this->assertSame([[], 2], [$this->calls, $this->rows()]);
        }

        $this->assertSame(['notification.plugin_disable_success', 'success'], $service->performPluginAction('disable', 4), 'also with the row that is off');
        $this->assertFalse($service->getAllPlugins()['DeleteMe']->enabled);
        $this->assertTrue($service->removePlugin(4));
        $this->assertSame(0, $this->rows());
    }

    public function test_installing_an_installed_plugin_again_adds_no_second_row(): void
    {
        $this->assertSame('3', $this->service()->installPlugin('DeleteMe'));
        $this->assertSame(1, $this->rows());
    }

    public function test_a_failed_clean_up_deletes_nothing(): void
    {
        foreach ([fn (): false => false, fn (): never => throw new \Exception('table is locked'), fn (): never => throw new \TypeError('x')] as $cleanUp) {
            self::$cleanUp = $cleanUp;

            try {
                $this->service()->removePlugin(3);
                $this->fail('It was deleted anyway');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('was not deleted', $e->getMessage());
            }

            $this->assertSame(1, $this->rows());
            $this->assertDirectoryExists($this->pluginFolder.'DeleteMe');
        }
    }

    public function test_a_plugin_whose_clean_up_cannot_start_is_not_deleted_either(): void
    {
        self::$cleanUp = null;
        app()->bind(DeleteMePluginStub::class, fn (): never => throw new \Exception('no settings'));

        try {
            $this->service()->removePlugin(3);
            $this->fail('It was deleted anyway');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('was not deleted', $e->getMessage());
        }

        $this->assertSame(1, $this->rows());
        $this->assertDirectoryExists($this->pluginFolder.'DeleteMe');
    }

    public function test_a_plugin_without_a_clean_up_is_deleted_without_starting_it(): void
    {
        app()->bind(\stdClass::class, fn (): never => throw new \Exception('never made'));

        $this->assertTrue($this->service(['getPluginClassName' => \stdClass::class])->removePlugin(3));
        $this->assertDirectoryDoesNotExist($this->pluginFolder.'DeleteMe');
    }

    public function test_it_checks_that_it_may_delete_the_files_before_it_touches_the_data(): void
    {
        chmod($this->pluginFolder, 0555);
        if (is_writable($this->pluginFolder)) {
            $this->markTestSkipped('This user may write everywhere');
        }

        try {
            $this->service()->removePlugin(3);
            $this->fail('It was deleted anyway');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Nothing was changed', $e->getMessage());
        }

        $this->assertSame([], $this->calls);
        $this->assertSame(1, $this->rows());
    }

    public function test_a_plugin_that_does_not_fit_is_not_loaded_and_the_message_says_its_data_may_be_left(): void
    {
        file_put_contents($this->pluginFolder.'DeleteMe/composer.json', json_encode(['extra' => ['leantime' => ['requires' => '<3.0']]]));

        $this->assertSame(['notification.plugin_remove_data_left', 'success'], $this->service()->performPluginAction('remove', 3));
        $this->assertSame([], $this->calls);
        $this->assertDirectoryDoesNotExist($this->pluginFolder.'DeleteMe');
    }

    private function storePlugin(array $values = []): void
    {
        $this->row(9, $values + ['foldername' => 'Store', 'format' => 'phar', 'license' => 'MADE-UP-KEY-1234']);
        mkdir($this->pluginFolder.'Store');
        touch($this->pluginFolder.'Store/Store.phar');
    }

    private function licenseStillInUse(Plugins $service): bool
    {
        return (new \ReflectionProperty(Plugins::class, 'licenseStillInUse'))->getValue($service);
    }

    public function test_a_marketplace_license_is_released_when_it_is_in_use(): void
    {
        foreach ([['install-1', ['install-1']], [null, ['install-now']]] as [$activatedInstallId, $released]) {
            Http::swap(new Factory);
            Http::fake(['https://marketplace.test/ltmp-api/deactivate/*' => Http::response(['valid' => true])]);
            $this->storePlugin(['activatedInstallId' => $activatedInstallId]);

            $service = $this->service();
            $this->assertTrue($service->removePlugin(9));
            $this->assertFalse($this->licenseStillInUse($service));

            $this->assertSame($released, Http::recorded()->map(fn (array $pair) => $pair[0]->header('X-Instance-Id')[0])->all());
            $this->assertDirectoryDoesNotExist($this->pluginFolder.'Store');
        }
    }

    public function test_a_plugin_without_its_files_can_be_turned_off_and_deleted_and_releases_its_license(): void
    {
        Http::fake(['*' => Http::response(['valid' => true])]);
        $this->row(9, ['enabled' => 1, 'foldername' => 'Store', 'format' => 'phar', 'license' => 'MADE-UP-KEY-1234', 'activatedInstallId' => 'install-1']);

        // The real signature check throws without an archive, or makes an empty one.
        $service = $this->service(['pharSignature' => fn (): never => $this->fail('there is no archive to read')]);
        $this->assertTrue($service->disablePlugin(9));
        $this->assertNull($this->database->table('zp_plugins')->where('id', 9)->value('activatedInstallId'), 'released');

        $this->database->table('zp_plugins')->where('id', 9)->update(['activatedInstallId' => 'install-1']);
        $this->assertSame(['notification.plugin_remove_data_left', 'success'], $service->performPluginAction('remove', 9));

        $this->assertCount(2, Http::recorded());
        $this->assertFalse(Http::recorded()[1][0]->hasHeader('X-Phar-Hash'));
        $this->assertDirectoryDoesNotExist($this->pluginFolder.'Store');
    }

    public function test_turning_off_keeps_the_install_id_of_a_key_that_was_changed_in_the_meantime(): void
    {
        $this->storePlugin(['activatedInstallId' => 'install-1']);
        Http::fake(['*' => function () {
            $this->database->table('zp_plugins')->where('id', 9)->update(['license' => 'ANOTHER-MADE-UP-KEY', 'activatedInstallId' => 'install-2']);

            return Http::response(['valid' => true]);
        }]);

        $this->service()->disablePlugin(9);

        $this->assertSame('install-2', $this->database->table('zp_plugins')->where('id', 9)->value('activatedInstallId'));
    }

    public function test_it_says_when_the_license_may_still_count_as_used(): void
    {
        foreach ([Http::response('<h1>Down</h1>', 503), Http::response(['valid' => false, 'error' => 'Invalid license key']), fn (): never => throw new ConnectionException('no')] as $answer) {
            Http::swap(new Factory);
            Http::fake(['*' => $answer]);
            $this->storePlugin(['activatedInstallId' => 'install-1']);

            $service = $this->service();
            $this->assertTrue($service->removePlugin(9));
            $this->assertTrue($this->licenseStillInUse($service));
        }
        $this->assertDirectoryDoesNotExist($this->pluginFolder.'Store');
    }

    public function test_a_plugin_that_was_turned_off_before_gives_no_warning_about_its_license(): void
    {
        // Its license is released already, so the marketplace refuses to do it again.
        foreach ([[['valid' => false, 'error' => 'Invalid license key'], 200, false], ['<h1>Down</h1>', 503, true]] as [$answer, $status, $warns]) {
            Http::swap(new Factory);
            Http::fake(['*' => Http::response($answer, $status)]);
            $this->storePlugin(['activatedInstallId' => null]);

            $service = $this->service();
            $this->assertTrue($service->removePlugin(9));
            $this->assertSame($warns, $this->licenseStillInUse($service));
        }
    }

    public function test_a_plugin_that_is_being_updated_is_not_deleted(): void
    {
        $update = Cache::lock('plugins.install.acmedeleteme', 60);
        $this->assertTrue($update->get());

        try {
            $this->service()->removePlugin(3);
            $this->fail('It was deleted during an update');
        } catch (\RuntimeException $e) {
            $this->assertSame(__('notification.plugin_update_busy'), $e->getMessage());
        } finally {
            $update->release();
        }

        $this->assertSame([], $this->calls);
        $this->assertTrue($this->service()->removePlugin(3), 'and the lock is free again');
    }

    public function test_files_that_stay_are_named(): void
    {
        mkdir($this->pluginFolder.'DeleteMe/locked');
        touch($this->pluginFolder.'DeleteMe/locked/file');
        chmod($this->pluginFolder.'DeleteMe/locked', 0555);
        if (is_writable($this->pluginFolder.'DeleteMe/locked')) {
            $this->markTestSkipped('This user may write everywhere');
        }

        try {
            $this->service()->removePlugin(3);
            $this->fail('The files are still there');
        } catch (\RuntimeException $e) {
            $left = glob($this->pluginFolder.'.DeleteMe.deleted-*')[0];
            chmod($left.'/locked', 0777);
            $this->assertStringContainsString('app/Plugins/'.basename($left).' ', $e->getMessage());
        }

        $this->assertSame(0, $this->rows());
    }

    public function test_a_linked_plugin_folder_loses_only_the_link(): void
    {
        $work = sys_get_temp_dir().'/leantime-plugin-work-'.bin2hex(random_bytes(6));
        rename($this->pluginFolder.'DeleteMe', $work);
        symlink($work, $this->pluginFolder.'DeleteMe');

        $this->assertTrue($this->service()->removePlugin(3));

        $this->assertFalse(is_link($this->pluginFolder.'DeleteMe'));
        $this->assertFileExists($work.'/composer.json');
        exec('rm -rf '.escapeshellarg($work));
    }

    public function test_a_plugin_from_the_config_file_stays(): void
    {
        $this->assertFalse($this->service(['config' => $this->make(Environment::class, ['plugins' => 'Other,DeleteMe'])])->removePlugin(3));
        $this->assertSame(1, $this->rows());
        $this->assertDirectoryExists($this->pluginFolder.'DeleteMe');
    }
}

class DeleteMePluginStub
{
    public function uninstall(): mixed
    {
        return (DeletePluginTest::$cleanUp)();
    }
}

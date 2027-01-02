<?php

namespace Unit\app\Domain\Plugins\Services;

use Illuminate\Support\Facades\Http;
use Leantime\Core\Configuration\AppSettings;
use Leantime\Core\Configuration\Environment;
use Leantime\Core\Plugins\PluginCompatibility;
use Leantime\Domain\Plugins\Models\InstalledPlugin;
use Leantime\Domain\Plugins\Models\MarketplacePlugin;
use Leantime\Domain\Plugins\Repositories\Plugins as PluginRepository;
use Leantime\Domain\Plugins\Services\PluginArchive;
use Leantime\Domain\Plugins\Services\Plugins;
use Leantime\Domain\Setting\Services\Setting as SettingsService;
use Leantime\Domain\Users\Services\Users as UsersService;
use Symfony\Component\Process\Process;
use Unit\TestCase;

/**
 * The marketplace install/update path end to end, with the download faked, the archive and the
 * fresh-process load check stood in for: an update keeps the previous version, records the
 * new one only after it loaded, and goes back to the previous version when the check, reading
 * its composer.json, or saving it fails.
 */
final class PluginUpdateFlowTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private string $pluginDir;

    /** @var array<int, array<int, mixed>> */
    private array $archiveInstalls = [];

    private int $restores = 0;

    /** @var array<int, array{0: int, 1: string}> */
    private array $rowUpdates = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->pluginDir = sys_get_temp_dir().'/lt-update-flow-'.getmypid().'-'.uniqid().'/';
        mkdir($this->pluginDir.'Notes', 0777, true);

        Http::fake([
            'https://marketplace.test/ltmp-api/download/*' => Http::response('zip-bytes', 200, [
                'Content-Type' => 'application/zip',
                'Content-Disposition' => 'attachment; filename="Notes.zip"',
            ]),
            'https://marketplace.test/ltmp-api/install-result/*' => Http::response(null, 204),
        ]);
    }

    protected function tearDown(): void
    {
        @rmdir($this->pluginDir.'Notes');
        @rmdir($this->pluginDir);

        parent::tearDown();
    }

    /**
     * @param  array{0: array<string, mixed>, 1: string|null}  $verifyResult  What the fresh process reports.
     * @param  array<string, mixed>  $repositoryCalls  Overrides for the repository stub.
     */
    private function service(array $verifyResult, array $repositoryCalls = [], array $overrides = []): Plugins
    {
        $appSettings = new AppSettings;
        $appSettings->appVersion = '3.12.0';

        $plugins = $this->make(Plugins::class, $overrides + [
            'config' => $this->make(Environment::class, ['plugins' => '']),
            'marketplaceUrl' => 'https://marketplace.test',
            'appSettings' => $appSettings,
            'compatibility' => new PluginCompatibility($appSettings),
            'pluginArchive' => $this->makeEmpty(PluginArchive::class, [
                'install' => function (...$args): void {
                    $this->archiveInstalls[] = $args;
                },
                'restore' => function (): void {
                    $this->restores++;
                },
            ]),
            'pluginRepository' => $this->makeEmpty(PluginRepository::class, $repositoryCalls + [
                'getAllPlugins' => fn (): array => [$this->installedNotes()],
                'getPluginIdsByFolder' => fn (): array => [3],
                'replacePluginRows' => function (int $id, $plugin, array $duplicates): void {
                    $this->rowUpdates[] = [$id, $plugin->version];
                },
            ]),
            'settingsService' => $this->makeEmpty(SettingsService::class, ['getCompanyId' => 'instance-1']),
            'usersService' => $this->makeEmpty(UsersService::class, ['getNumberOfUsers' => 3]),
            'runPluginVerify' => fn (): array => $verifyResult,
            'clearCache' => null,
        ]);

        (new \ReflectionProperty(Plugins::class, 'pluginDirectory'))->setValue($plugins, $this->pluginDir);

        return $plugins;
    }

    /** The installed row the update replaces. */
    private function installedNotes(): InstalledPlugin
    {
        $installed = new InstalledPlugin;
        $installed->id = 3;
        $installed->name = 'leantime/notes';
        $installed->foldername = 'Notes';
        $installed->format = 'phar';
        $installed->version = '1.4.2';
        $installed->license = 'key-123';

        return $installed;
    }

    private function notes(): MarketplacePlugin
    {
        $plugin = new MarketplacePlugin;
        $plugin->identifier = 'leantime_notes';
        $plugin->license = 'key-123';

        return $plugin;
    }

    private function composer(string $version): array
    {
        return ['name' => 'leantime/notes', 'description' => 'Notes', 'version' => $version, 'homepage' => '', 'authors' => []];
    }

    public function test_a_verified_update_keeps_the_previous_version_and_rewrites_the_row(): void
    {
        $this->service([$this->composer('1.5.0'), null])->installMarketplacePlugin($this->notes(), '1.5.0');

        $this->assertCount(1, $this->archiveInstalls);
        $this->assertSame('Notes', $this->archiveInstalls[0][1]);
        $this->assertSame(storage_path('app/plugins-previous/Notes'), $this->archiveInstalls[0][3], 'The update keeps the version it replaces');
        $this->assertSame([[3, '1.5.0']], $this->rowUpdates);
        $this->assertSame(0, $this->restores);
        Http::assertSent(fn ($request) => $request->hasHeader('X-License-Key', 'key-123'));
    }

    public function test_missing_files_come_back_in_the_folder_the_plugin_has(): void
    {
        rmdir($this->pluginDir.'Notes');
        $installed = $this->installedNotes();
        $installed->name = 'leantime/teamNotes';
        $installed->foldername = 'TeamNotes';
        $folders = [];
        $service = $this->service([[], null], [
            'getAllPlugins' => [$installed],
            'getPlugin' => $installed,
            'getPluginIdsByFolder' => function (string $folder) use (&$folders): array {
                $folders[] = $folder;

                return [3];
            },
        ], ['createPluginFromComposer' => fn (): InstalledPlugin => $installed]);
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake([
            // The marketplace names the file after the lower-cased identifier it was asked for.
            'https://marketplace.test/ltmp-api/download/leantime_teamnotes/*' => Http::response('zip-bytes', 200, [
                'Content-Type' => 'application/zip', 'Content-Disposition' => 'attachment; filename="teamnotes.zip"',
            ]),
            'https://marketplace.test/ltmp-api/latest' => Http::response(['plugins' => ['leantime_teamnotes' => [['version_number' => '1.5.0', 'supported_version_from' => '3.0.0', 'supported_version_to' => 'latest']]]]),
            '*' => Http::response(null, 204),
        ]);

        $service->installAgain(3);

        $this->assertSame('TeamNotes', $this->archiveInstalls[0][1], 'the archive holds TeamNotes.phar');
        $this->assertSame($this->pluginDir.'TeamNotes', $this->archiveInstalls[0][2]);
        $this->assertSame(['TeamNotes'], $folders, 'and no second plugin is added');
    }

    public function test_missing_files_never_come_back_as_another_plugin(): void
    {
        rmdir($this->pluginDir.'Notes');
        $installed = $this->installedNotes();
        $service = $this->service([[], null], ['getPlugin' => $installed]);
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake([
            'https://marketplace.test/ltmp-api/download/*' => Http::response('zip-bytes', 200, [
                'Content-Type' => 'application/zip', 'Content-Disposition' => 'attachment; filename="pgmpro.zip"',
            ]),
            'https://marketplace.test/ltmp-api/latest' => Http::response(['plugins' => ['leantime_notes' => [['version_number' => '1.5.0', 'supported_version_from' => '3.0.0', 'supported_version_to' => 'latest']]]]),
            '*' => Http::response(null, 204),
        ]);

        try {
            $service->installAgain(3);
            $this->fail('A package for another plugin must be refused');
        } catch (\RuntimeException $e) {
            $this->assertSame(sprintf(__('notification.plugin_update_wrong_package'), 'Notes', 'Pgmpro'), $e->getMessage());
        }

        $this->assertSame([], $this->archiveInstalls);
        $this->assertSame([], $this->rowUpdates);
    }

    public function test_installing_over_a_plugin_with_another_key_releases_the_old_one(): void
    {
        Http::fake(['https://marketplace.test/ltmp-api/*' => Http::response(['valid' => true])]);
        $service = $this->service([$this->composer('1.5.0'), null], ['getActivatedInstallId' => 'install-1']);
        $typed = $this->notes();
        $typed->license = 'key-new';

        $service->installMarketplacePlugin($typed, '1.5.0');

        $calls = Http::recorded()->map(fn (array $pair): array => [explode('/', $pair[0]->url())[4], $pair[0]->header('X-License-Key')[0] ?? null])->reject(fn (array $call): bool => $call[0] === 'install-result')->values()->all();
        $this->assertSame([['download', 'key-new'], ['deactivate', 'key-123'], ['verify', 'key-new']], $calls);

        // An update keeps the key, so there is nothing to release.
        Http::swap(new \Illuminate\Http\Client\Factory);
        $this->setUp();
        $this->service([$this->composer('1.5.0'), null])->installMarketplacePlugin($this->notes(), '1.5.0', 'Notes');
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/deactivate/'));
    }

    public function test_a_new_plugin_that_cannot_be_saved_leaves_no_folder_behind(): void
    {
        rmdir($this->pluginDir.'Notes');
        $service = $this->service([[], null], ['getAllPlugins' => [], 'getPluginIdsByFolder' => fn (): never => throw new \RuntimeException('no database')], [
            'pluginArchive' => $this->makeEmpty(PluginArchive::class, ['install' => fn (string $zip, string $folder, string $directory) => mkdir($directory)]),
            'createPluginFromComposer' => fn (): InstalledPlugin => $this->installedNotes(),
        ]);

        try {
            $service->installMarketplacePlugin($this->notes(), '1.5.0');
            $this->fail('It was not saved');
        } catch (\RuntimeException $e) {
            $this->assertSame('no database', $e->getMessage());
        }

        $this->assertDirectoryDoesNotExist($this->pluginDir.'Notes');
    }

    public function test_a_folder_leantime_cannot_write_to_is_noticed_before_the_download(): void
    {
        foreach ([$this->pluginDir, $this->pluginDir.'Notes'] as $folder) {
            chmod($folder, 0555);
            if (is_writable($folder)) {
                $this->markTestSkipped('This user may write everywhere');
            }

            try {
                $this->service([$this->composer('1.5.0'), null])->installMarketplacePlugin($this->notes(), '1.5.0');
                $this->fail('It was installed anyway');
            } catch (\RuntimeException $e) {
                $this->assertSame(__('notification.plugin_folder_not_writable'), $e->getMessage());
            } finally {
                chmod($folder, 0777);
            }
        }

        Http::assertNothingSent();
    }

    public function test_a_broken_archive_is_explained_in_plain_words(): void
    {
        $service = $this->service([[], null], ['getAllPlugins' => []], ['pluginArchive' => $this->makeEmpty(PluginArchive::class, [
            'install' => fn (): never => throw new \RuntimeException('Plugin archive failed signature verification'),
        ])]);
        Http::fake(['https://marketplace.test/ltmp-api/latest' => Http::response(['plugins' => ['leantime_notes' => [['version_number' => '1.5.0', 'supported_version_from' => '3.0.0', 'supported_version_to' => 'latest']]]])]);

        try {
            $service->installWithKey('leantime_notes', 'key-123');
            $this->fail('It was installed anyway');
        } catch (\RuntimeException $e) {
            $this->assertSame(__('text.plugin_install_not_unpacked'), $e->getMessage());
        }

        // The marketplace still gets the real reason.
        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'install-result') && $request['error'] === 'Plugin archive failed signature verification');
    }

    public function test_an_update_uses_and_keeps_a_key_that_was_changed_in_the_meantime(): void
    {
        $saved = [];
        $service = $this->service([$this->composer('1.5.0'), null], [
            'getAllPlugins' => function (): array {
                $installed = $this->installedNotes();
                $installed->license = 'key-new';

                return [$installed];
            },
            'replacePluginRows' => function (int $id, $plugin) use (&$saved): void {
                $saved[] = $plugin->license;
            },
        ]);

        // The update started from the plugin as it was before, with key-123.
        $service->installMarketplacePlugin($this->notes(), '1.5.0', 'Notes');

        Http::assertSent(fn ($request) => $request->hasHeader('X-License-Key', 'key-new'));
        Http::assertNotSent(fn ($request) => $request->hasHeader('X-License-Key', 'key-123'));
        $this->assertSame(['key-new'], $saved);
    }

    public function test_an_update_does_not_bring_back_a_plugin_that_was_deleted_in_the_meantime(): void
    {
        $service = $this->service([$this->composer('1.5.0'), null], ['getAllPlugins' => []]);

        try {
            $service->installMarketplacePlugin($this->notes(), '1.5.0', 'Notes');
            $this->fail('The deleted plugin came back');
        } catch (\RuntimeException $e) {
            $this->assertSame(sprintf(__('notification.plugin_update_deleted'), 'Notes'), $e->getMessage());
        }

        Http::assertNothingSent();
        $this->assertSame([], $this->archiveInstalls);
        $this->assertSame([], $this->rowUpdates);
    }

    public function test_an_install_keeps_the_install_id_it_was_downloaded_with(): void
    {
        $recorded = [];

        $this->service([$this->composer('1.5.0'), null], [
            'recordActivatedInstallId' => function (int $id, string $installId) use (&$recorded): void {
                $recorded[] = [$id, $installId];
            },
        ])->installMarketplacePlugin($this->notes(), '1.5.0');

        $this->assertSame([[3, 'instance-1']], $recorded);
    }

    public function test_without_a_readable_install_id_nothing_is_downloaded_or_checked(): void
    {
        $plugins = $this->service([$this->composer('1.5.0'), null], overrides: [
            'settingsService' => $this->makeEmpty(SettingsService::class, ['getCompanyId' => null, 'getSetting' => '']),
        ]);

        try {
            $plugins->installMarketplacePlugin($this->notes(), '1.5.0');
            $this->fail('An install without an install ID must fail');
        } catch (\RuntimeException) {
        }

        $this->assertSame(['updates' => [], 'failed' => ['Notes']], $plugins->checkForUpdates(), 'not checked, never "up to date"');
        $this->assertSame([], $this->archiveInstalls);
        Http::assertNothingSent();
    }

    public function test_a_finished_update_is_reported_to_the_marketplace_with_the_server_details(): void
    {
        $this->service([$this->composer('1.5.0'), null])->installMarketplacePlugin($this->notes(), '1.5.0');

        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/ltmp-api/download/')
            && $request->hasHeader('X-PHP-Version', PHP_VERSION)
            && $request->hasHeader('X-OS')
            && $request->hasHeader('X-OpenSSL-Version'));
        Http::assertSent(fn ($request): bool => $request->url() === 'https://marketplace.test/ltmp-api/install-result/leantime_notes'
            && $request['outcome'] === 'updated'
            && $request['stage'] === 'done'
            && $request['version'] === '1.5.0'
            && $request->hasHeader('X-Instance-Id', 'instance-1')
            && $request->hasHeader('X-PHP-Version', PHP_VERSION));
    }

    /**
     * The `trigger` of every install result reported so far, in order.
     *
     * @return array<int, string>
     */
    private function reportedTriggers(): array
    {
        return Http::recorded(fn ($request): bool => str_contains($request->url(), '/ltmp-api/install-result/'))
            ->map(fn ($pair): string => $pair[0]['outcome'].':'.$pair[0]['trigger'])
            ->values()
            ->all();
    }

    /** With automatic updates on and Notes 1.5.0 found by the check. */
    private function serviceWithScheduledUpdate(array $verifyResult): Plugins
    {
        return $this->service($verifyResult, overrides: [
            'checkForUpdates' => fn (): array => ['updates' => ['Notes' => '1.5.0'], 'failed' => []],
            'settingsService' => $this->makeEmpty(SettingsService::class, [
                'getCompanyId' => 'instance-1',
                'getSetting' => fn ($key, $default = false) => $key === 'plugins.autoUpdate' ? '1' : $default,
            ]),
        ]);
    }

    public function test_an_administrators_update_is_reported_as_manual(): void
    {
        $this->service([$this->composer('1.5.0'), null])->installMarketplacePlugin($this->notes(), '1.5.0');

        $this->assertSame(['updated:manual'], $this->reportedTriggers());
    }

    /** The scheduled update reports "auto"; an administrator's install on the same service afterwards is "manual" again. */
    public function test_a_scheduled_update_is_reported_as_auto_and_the_next_install_as_manual(): void
    {
        $plugins = $this->serviceWithScheduledUpdate([$this->composer('1.5.0'), null]);

        $result = $plugins->runScheduledUpdates();
        $plugins->installMarketplacePlugin($this->notes(), '1.5.0');

        $this->assertSame(['Notes' => '1.5.0'], $result['updated']);
        $this->assertSame(['updated:auto', 'updated:manual'], $this->reportedTriggers());
    }

    public function test_a_failed_scheduled_update_is_reported_as_auto_and_does_not_stick(): void
    {
        $plugins = $this->serviceWithScheduledUpdate([[], 'broken release (register.php:57)']);

        $result = $plugins->runScheduledUpdates();
        try {
            $plugins->installMarketplacePlugin($this->notes(), '1.5.0');
        } catch (\RuntimeException) {
        }

        $this->assertArrayHasKey('Notes', $result['failed']);
        $this->assertSame(['failed:auto', 'failed:manual'], $this->reportedTriggers());
    }

    public function test_an_update_that_does_not_load_is_reported_as_failed_at_the_load_stage(): void
    {
        try {
            $this->service([[], 'broken release (register.php:57)'])->installMarketplacePlugin($this->notes(), '1.5.0');
        } catch (\RuntimeException) {
        }

        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/ltmp-api/install-result/leantime_notes')
            && $request['outcome'] === 'failed'
            && $request['stage'] === 'load'
            && str_contains($request['error'], 'broken release'));
    }

    /** An empty box, or only spaces: said right away, without asking the marketplace. */
    public function test_an_install_without_a_license_key_never_reaches_the_marketplace(): void
    {
        foreach (['', '  ', null] as $license) {
            $plugin = $this->notes();
            $plugin->license = $license;

            try {
                $this->service([[], null], ['getAllPlugins' => fn (): array => []])->installMarketplacePlugin($plugin, '1.5.0');
                $this->fail('An install without a key must fail');
            } catch (\RuntimeException $e) {
                $this->assertSame(__('notification.plugin_license_key_required'), $e->getMessage());
            }
        }

        Http::assertNothingSent();
    }

    public function test_an_update_uses_the_stored_license_key_when_the_box_is_empty(): void
    {
        $plugin = $this->notes();
        $plugin->license = '';

        $this->service([$this->composer('1.5.0'), null])->installMarketplacePlugin($plugin, '1.5.0');

        Http::assertSent(fn ($request) => $request->hasHeader('X-License-Key', 'key-123'));
    }

    /** The Update link has no key box, so the message says where to enter the key. */
    public function test_an_update_without_a_stored_key_says_where_to_enter_it(): void
    {
        $installed = $this->installedNotes();
        $installed->license = '';
        $plugin = $this->notes();
        $plugin->license = '';

        $service = $this->service([[], null], ['getAllPlugins' => fn (): array => [$installed], 'getPlugin' => fn (): InstalledPlugin => $installed]);

        foreach ([fn (): bool => $service->updatePlugin(3), fn () => $service->installMarketplacePlugin($plugin, '1.5.0', 'Notes')] as $update) {
            try {
                $update();
                $this->fail('An update without a key must fail');
            } catch (\RuntimeException $e) {
                $this->assertSame(__('notification.plugin_update_needs_license_key'), $e->getMessage());
            }
        }

        Http::assertNothingSent();
    }

    public function test_a_download_the_marketplace_refused_is_not_reported_again(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake([
            'https://marketplace.test/ltmp-api/download/*' => Http::response(['error' => 'We could not find this license key.'], 500),
            'https://marketplace.test/ltmp-api/install-result/*' => Http::response(null, 204),
        ]);

        try {
            $this->service([$this->composer('1.5.0'), null])->installMarketplacePlugin($this->notes(), '1.5.0');
            $this->fail('A refused download must fail the install');
        } catch (\Illuminate\Http\Client\RequestException) {
        }

        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/ltmp-api/install-result/'));
    }

    public function test_a_download_that_is_not_a_zip_is_reported(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake([
            'https://marketplace.test/ltmp-api/download/*' => Http::response('<html>maintenance</html>', 200, ['Content-Type' => 'text/html']),
            'https://marketplace.test/ltmp-api/install-result/*' => Http::response(null, 204),
        ]);

        try {
            $this->service([$this->composer('1.5.0'), null])->installMarketplacePlugin($this->notes(), '1.5.0');
            $this->fail('A download that is not a zip must fail the install');
        } catch (\Illuminate\Http\Client\RequestException) {
        }

        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/ltmp-api/install-result/leantime_notes')
            && $request['outcome'] === 'failed'
            && $request['stage'] === 'download');
    }

    public function test_an_update_that_does_not_load_is_rolled_back(): void
    {
        try {
            $this->service([[], 'broken release (register.php:57)'])->installMarketplacePlugin($this->notes(), '1.5.0');
            $this->fail('A failed load check must fail the update');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('broken release', $e->getMessage());
        }

        $this->assertSame(1, $this->restores);
        $this->assertSame([], $this->rowUpdates);
    }

    public function test_an_update_whose_composer_json_cannot_be_used_is_rolled_back(): void
    {
        // Loads, but its composer.json has no name: it can't become a plugin row.
        $this->expectException(\RuntimeException::class);

        try {
            $this->service([['version' => '1.5.0', 'description' => '', 'homepage' => '', 'authors' => []], null])
                ->installMarketplacePlugin($this->notes(), '1.5.0');
        } finally {
            $this->assertSame(1, $this->restores);
            $this->assertSame([], $this->rowUpdates);
        }
    }

    public function test_an_update_that_cannot_be_saved_is_rolled_back(): void
    {
        $this->expectException(\RuntimeException::class);

        try {
            $this->service([$this->composer('1.5.0'), null], [
                'replacePluginRows' => fn (): never => throw new \PDOException('database gone'),
            ])->installMarketplacePlugin($this->notes(), '1.5.0');
        } finally {
            $this->assertSame(1, $this->restores);
        }
    }

    public function test_a_new_install_that_cannot_be_saved_fails_without_a_restore(): void
    {
        rmdir($this->pluginDir.'Notes');
        $plugins = $this->service([[], 'not used for new installs'], [
            'getPluginIdsByFolder' => fn (): array => [],
            'addPlugin' => fn (): bool => false,
        ]);

        try {
            $plugins->installMarketplacePlugin($this->notes(), '1.5.0');
            $this->fail('A new install that cannot be saved must fail');
        } catch (\Throwable) {
            $this->assertSame(0, $this->restores, 'Nothing to restore for a new install');
            $this->assertNull($this->archiveInstalls[0][3] ?? null, 'A new install keeps no previous version');
        }
    }

    public function test_a_download_for_another_plugin_folder_is_refused_before_files_change(): void
    {
        try {
            $this->service([$this->composer('1.5.0'), null])->installMarketplacePlugin($this->notes(), '1.5.0', 'PgmPro');
            $this->fail('A package for another folder must be refused');
        } catch (\RuntimeException) {
            // Refused before the archive step (the message names both folders in the language file).
        }

        $this->assertSame([], $this->archiveInstalls, 'No files were touched');
        $this->assertSame([], $this->rowUpdates);
    }

    public function test_an_update_installs_into_the_installed_folder_when_the_download_name_differs_in_case(): void
    {
        // A lowercased identifier ("leantime_recurringtasks") comes back as "recurringtasks.zip" -> "Recurringtasks",
        // but the archive holds RecurringTasks.phar: unpacking into the download's name fails ("unexpected file").
        rename($this->pluginDir.'Notes', $this->pluginDir.'NoteS');
        Http::fake([
            'https://marketplace.test/ltmp-api/download/*' => Http::response('zip-bytes', 200, [
                'Content-Type' => 'application/zip',
                'Content-Disposition' => 'attachment; filename="notes"',
            ]),
            'https://marketplace.test/ltmp-api/install-result/*' => Http::response(null, 204),
        ]);

        try {
            $this->service([$this->composer('1.5.0'), null])->installMarketplacePlugin($this->notes(), '1.5.0', 'NoteS');
        } finally {
            rename($this->pluginDir.'NoteS', $this->pluginDir.'Notes');
        }

        $this->assertCount(1, $this->archiveInstalls);
        $this->assertSame('NoteS', $this->archiveInstalls[0][1], 'The archive must hold the installed folder\'s phar');
        $this->assertSame($this->pluginDir.'NoteS', $this->archiveInstalls[0][2]);
        $this->assertSame([[3, '1.5.0']], $this->rowUpdates);
    }

    public function test_a_different_version_than_requested_is_rolled_back(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('not 1.5.0');

        try {
            $this->service([$this->composer('1.4.9'), null])->installMarketplacePlugin($this->notes(), '1.5.0', 'Notes');
        } finally {
            $this->assertSame(1, $this->restores);
            $this->assertSame([], $this->rowUpdates);
        }
    }

    public function test_a_different_package_than_installed_is_rolled_back(): void
    {
        $composer = $this->composer('1.5.0');
        $composer['name'] = 'someone/else';
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('someone/else');

        try {
            $this->service([$composer, null])->installMarketplacePlugin($this->notes(), '1.5.0', 'Notes');
        } finally {
            $this->assertSame(1, $this->restores);
        }
    }

    public function test_a_second_concurrent_update_of_the_same_plugin_is_refused(): void
    {
        $lock = \Illuminate\Support\Facades\Cache::lock('plugins.install.leantimenotes', 900);
        $this->assertTrue($lock->get());

        try {
            $this->service([$this->composer('1.5.0'), null])->installMarketplacePlugin($this->notes(), '1.5.0', 'Notes');
            $this->fail('A concurrent update must be refused');
        } catch (\RuntimeException $e) {
            $this->assertSame(__('notification.plugin_update_busy'), $e->getMessage());
        } finally {
            $lock->release();
        }

        $this->assertSame([], $this->archiveInstalls);
    }

    /** The row exists but the folder doesn't: no fallback, so no update (never a silent fresh install). */
    public function test_an_update_without_its_installed_files_is_refused_before_download(): void
    {
        rmdir($this->pluginDir.'Notes');

        try {
            $this->service([$this->composer('1.5.0'), null])->installMarketplacePlugin($this->notes(), '1.5.0', 'Notes');
            $this->fail('An update without its installed files must be refused');
        } catch (\RuntimeException) {
            // Refused (the message is in the language file).
        }

        $this->assertSame([], $this->archiveInstalls);
        $this->assertSame([], $this->rowUpdates);
        Http::assertNothingSent();
    }

    /** Decided from an older snapshot: with the lock held, the target must still be newer. */
    public function test_a_target_that_is_no_longer_newer_is_not_installed(): void
    {
        $this->expectException(\RuntimeException::class);

        try {
            // Installed is 1.4.2; asking for 1.4.2 (or older) again is refused before download.
            $this->service([$this->composer('1.4.2'), null])->installMarketplacePlugin($this->notes(), '1.4.2', 'Notes');
        } finally {
            $this->assertSame([], $this->archiveInstalls);
            Http::assertNothingSent();
        }
    }

    public function test_without_a_way_to_test_it_an_update_is_not_even_downloaded(): void
    {
        $service = $this->service([$this->composer('1.5.0'), null], [], ['phpCommand' => null]);

        try {
            $service->installMarketplacePlugin($this->notes(), '1.5.0', 'Notes');
            $this->fail('It was updated without a test');
        } catch (\RuntimeException $e) {
            $this->assertSame(__('notification.plugin_update_cannot_test'), $e->getMessage());
        }

        Http::assertNothingSent();
        $this->assertSame([], $this->archiveInstalls);
    }

    public function test_installing_a_plugin_that_is_there_is_not_downloaded_either(): void
    {
        $service = $this->service([$this->composer('1.5.0'), null], [], ['phpCommand' => null]);

        try {
            $service->installMarketplacePlugin($this->notes(), '1.5.0');
            $this->fail('It was replaced without a test');
        } catch (\RuntimeException $e) {
            $this->assertSame(__('notification.plugin_update_cannot_test'), $e->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_files_that_are_there_are_never_replaced_without_a_test(): void
    {
        $service = $this->service([$this->composer('1.5.0'), null], ['getAllPlugins' => []], ['phpCommand' => null]);

        try {
            $service->installMarketplacePlugin($this->notes(), '1.5.0');
            $this->fail('It was replaced without a test');
        } catch (\RuntimeException $e) {
            $this->assertSame(__('notification.plugin_update_cannot_test'), $e->getMessage());
        }

        $this->assertSame([], $this->archiveInstalls);
    }

    public function test_it_finds_a_php_that_starts(): void
    {
        $service = $this->service([[], null]);
        $php = (new \ReflectionMethod(Plugins::class, 'phpCommand'))->invoke($service);

        $this->assertStringStartsWith('cli', (string) shell_exec(escapeshellarg((string) $php).' -r "echo PHP_SAPI;"'));
    }

    /** In a PHP of its own: open_basedir can't be taken back once it is set. */
    public function test_it_finds_a_php_when_looking_for_one_is_an_error(): void
    {
        $script = <<<'PHP'
            define('ROOT', __DIR__.'/public');
            define('APP_ROOT', getcwd());
            require 'vendor/autoload.php';
            set_error_handler(fn ($level, $message) => throw new ErrorException($message));
            putenv('PHP_BINARY=/outside/php');
            $app = new Illuminate\Container\Container;
            $app->instance('log', new Psr\Log\NullLogger);
            Illuminate\Support\Facades\Facade::setFacadeApplication($app);

            try {
                (new Symfony\Component\Process\PhpExecutableFinder)->find(false);
                echo 'no error; ';
            } catch (ErrorException) {
            }

            $class = new ReflectionClass(Leantime\Domain\Plugins\Services\Plugins::class);
            echo $class->getMethod('phpCommand')->invoke($class->newInstanceWithoutConstructor()) ?? 'none';
            PHP;

        $process = new Process([PHP_BINARY, '-d', 'open_basedir='.APP_ROOT.PATH_SEPARATOR.sys_get_temp_dir(), '-d', 'error_reporting=E_ALL&~E_DEPRECATED', '-r', $script], APP_ROOT);
        $process->run();

        // "none" where the folder this PHP was built for has no php.
        $this->assertMatchesRegularExpression('#^(none|'.preg_quote(PHP_BINDIR, '#').'\S+)$#', trim($process->getOutput()), $process->getErrorOutput());
    }
}

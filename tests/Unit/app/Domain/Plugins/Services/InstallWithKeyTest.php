<?php

namespace Unit\app\Domain\Plugins\Services;

use Codeception\Test\Feature\Stub;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Leantime\Core\Configuration\AppSettings;
use Leantime\Core\Configuration\Environment;
use Leantime\Core\Db\Db as DbCore;
use Leantime\Core\Plugins\PluginCompatibility;
use Leantime\Domain\Plugins\Models\InstalledPlugin;
use Leantime\Domain\Plugins\Models\MarketplacePlugin;
use Leantime\Domain\Plugins\Models\PluginProblem;
use Leantime\Domain\Plugins\Repositories\Plugins as PluginRepository;
use Leantime\Domain\Plugins\Services\Plugins;
use Leantime\Domain\Setting\Services\Setting as SettingsService;
use Leantime\Domain\Users\Services\Users as UsersService;
use Unit\app\Domain\Install\SqliteStandInForInstalledDatabase;
use Unit\TestCase;

/**
 * Installing with a license key takes the newest version that key gets, and the key only ever goes to
 * the marketplace: over https, in a request body or header, never in an address or an error.
 */
final class InstallWithKeyTest extends TestCase
{
    use Stub;

    private const KEY = 'MADE-UP-KEY-1234';

    /** @var array<int, array{0: string, 1: string, 2: string}> [identifier, version, license] of each install. */
    private array $installs = [];

    /** Runs while a plugin is being installed. */
    private ?\Closure $duringInstall = null;

    /** @var array<string, mixed> */
    private array $settings = [];

    private SqliteStandInForInstalledDatabase $database;

    private string $pluginFolder;

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->pluginFolder));
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->pluginFolder = sys_get_temp_dir().'/leantime-plugins-'.bin2hex(random_bytes(6)).'/';
        mkdir($this->pluginFolder.'Notes', 0777, true);
        touch($this->pluginFolder.'Notes/Notes.phar');
        $this->installs = [];
        $this->database = new SqliteStandInForInstalledDatabase;
        $this->database->statement('CREATE TABLE zp_plugins (id INTEGER PRIMARY KEY, name TEXT, enabled INTEGER, description TEXT, version TEXT, installdate TEXT, foldername TEXT, homepage TEXT, authors TEXT, license TEXT, format TEXT, "activatedInstallId" TEXT)');
    }

    private function service(string $marketplace = 'https://marketplace.test'): Plugins
    {
        $settings = new AppSettings;
        $settings->appVersion = '3.18.0';

        $service = $this->make(Plugins::class, [
            'marketplaceUrl' => $marketplace,
            'config' => $this->make(Environment::class, ['plugins' => '']),
            'appSettings' => $settings,
            'compatibility' => new PluginCompatibility($settings),
            'pluginRepository' => new PluginRepository($this->make(DbCore::class, ['getConnection' => fn (): SqliteStandInForInstalledDatabase => $this->database])),
            'settingsService' => $this->make(SettingsService::class, [
                'getCompanyId' => 'install-1',
                'getSetting' => fn (string $key) => $this->settings[$key] ?? false,
                'saveSetting' => function (string $key, mixed $value): bool {
                    $this->settings[$key] = $value;

                    return true;
                },
            ]),
            'usersService' => $this->make(UsersService::class, ['getNumberOfUsers' => 4]),
            'pluginDirectory' => $this->pluginFolder,
            'pharSignature' => ['hash' => 'x', 'hash_type' => 'SHA-256'],
            'clearCache' => null,
            'installMarketplacePlugin' => function (MarketplacePlugin $plugin, string $version) use (&$service): void {
                ($this->duringInstall ?? static fn (): null => null)();
                $this->installs[] = [$plugin->identifier, $version, $plugin->license];
                (new \ReflectionProperty(Plugins::class, 'installedPluginId'))->setValue($service, 7);
            },
        ]);

        return $service;
    }

    /** @param array<int, string> $versions The versions the marketplace offers this key. */
    private function offer(array $versions, ?array $withheld = null): void
    {
        Http::fake(['https://marketplace.test/ltmp-api/latest' => Http::response([
            'plugins' => ['acme_notes' => array_map(fn (string $version): array => ['version_number' => $version, 'supported_version_from' => 'v3.0.0', 'supported_version_to' => $version === '9.0.0' ? '3.1.0' : 'latest'], $versions)],
            'withheld' => $withheld === null ? [] : ['acme_notes' => $withheld],
        ])]);
    }

    private function messageOf(callable $work): string
    {
        try {
            $work();
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }

        $this->fail('Nothing was refused');
    }

    public function test_it_installs_the_newest_version_this_key_gets(): void
    {
        // 1.6.0 exists, but this key's updates ended before it: the marketplace leaves it out.
        $this->offer(['1.4.0', '1.5.2', '9.0.0'], ['version' => '1.6.0', 'updates_ended' => '2026-01-01']);

        $this->assertSame(7, $this->service()->installWithKey('acme_notes', self::KEY));
        $this->assertSame([['acme_notes', '1.5.2', self::KEY]], $this->installs);
    }

    public function test_the_key_goes_in_the_body_and_never_in_the_address(): void
    {
        $this->offer(['1.0.0']);
        $this->service()->installWithKey('acme_notes', self::KEY);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request['licenses'] === ['acme_notes' => self::KEY]
            && $request['lt-v'] === '3.18.0'
            && ! str_contains($request->url(), self::KEY));
    }

    public function test_spaces_and_line_breaks_from_an_email_are_dropped(): void
    {
        $this->offer(['1.0.0']);
        $this->service()->installWithKey('acme_notes', " MADE-UP-\r\nKEY-1234\u{00A0}\u{200B}\n");

        $this->assertSame(self::KEY, $this->installs[0][2]);
    }

    public function test_an_empty_box_or_a_key_with_other_characters_is_refused_without_asking_the_marketplace(): void
    {
        Http::fake();

        $this->assertSame(__('text.plugin_install_key_missing'), $this->messageOf(fn (): int => $this->service()->installWithKey('acme_notes', "  \n")));

        foreach (["schlüssel-1234\x00", 'ключ-1234', str_repeat('a', 300)] as $key) {
            $message = $this->messageOf(fn (): int => $this->service()->installWithKey('acme_notes', $key));
            $this->assertSame(__('text.plugin_install_key_unknown'), $message);
        }

        Http::assertNothingSent();
        $this->assertSame([], $this->installs);
    }

    public function test_without_a_version_that_fits_it_says_why(): void
    {
        $this->offer(['9.0.0']);
        $this->assertSame(sprintf(__('text.plugin_install_no_version'), '3.18.0'), $this->messageOf(fn (): int => $this->service()->installWithKey('acme_notes', self::KEY)));
    }

    public function test_a_key_whose_updates_ended_before_any_version_that_fits_says_to_renew(): void
    {
        $this->offer([], ['version' => '1.6.0', 'updates_ended' => '2024-01-01']);

        $this->assertSame(__('text.plugin_install_updates_ended'), $this->messageOf(fn (): int => $this->service()->installWithKey('acme_notes', self::KEY)));
        $this->assertSame([], $this->installs);
    }

    public function test_no_key_is_sent_to_a_marketplace_without_https(): void
    {
        Http::fake();
        $this->messageOf(fn (): int => $this->service('http://marketplace.test')->installWithKey('acme_notes', self::KEY));

        Http::assertNothingSent();
    }

    public function test_only_a_plain_identifier_is_asked_for(): void
    {
        Http::fake();
        $this->messageOf(fn (): int => $this->service()->installWithKey('../verify/acme_notes', self::KEY));

        Http::assertNothingSent();
    }

    /** @param array<string, mixed> $values */
    private function installedNotes(array $values = []): void
    {
        $this->database->table('zp_plugins')->insert($values + [
            'id' => 3, 'name' => 'acme/notes', 'enabled' => 0, 'description' => '', 'version' => '1.0.0', 'installdate' => '2026-12-01 00:00:00',
            'foldername' => 'Notes', 'homepage' => '', 'authors' => '[]', 'license' => 'OLD-MADE-UP-KEY', 'format' => 'phar', 'activatedInstallId' => 'install-0',
        ]);
    }

    public function test_another_key_is_saved_once_the_marketplace_accepts_it_and_the_old_one_is_released(): void
    {
        $this->installedNotes();
        $this->settings['plugins.renewalUpdates'] = json_encode(['Notes' => ['version' => '2.0', 'endedOn' => '2026-01-01'], 'Other' => ['version' => '3.0', 'endedOn' => '2026-01-01']]);
        Http::fake(['*' => Http::response(['valid' => true])]);

        $this->assertNull($this->service()->changeLicenseKey(3, self::KEY.' '));
        $this->assertSame(['Other'], array_keys(json_decode($this->settings['plugins.renewalUpdates'], true)), 'the old key\'s ended updates say nothing about the new one');

        $row = $this->database->table('zp_plugins')->where('id', 3)->first();
        $this->assertSame(self::KEY, $row->license);
        $this->assertSame('install-1', $row->activatedInstallId);
        $this->assertSame(0, (int) $row->enabled, 'a new key turns nothing on');

        $sent = Http::recorded()->map(fn (array $pair): array => [basename(dirname($pair[0]->url())), $pair[0]->header('X-License-Key')[0], $pair[0]->header('X-Instance-Id')[0]])->all();
        $this->assertSame([['verify', self::KEY, 'install-1'], ['deactivate', 'OLD-MADE-UP-KEY', 'install-0']], $sent);
    }

    /** @return array<int, array{0: string, 1: string, 2: string}> [call, license key, install ID] of each request. */
    private function calls(): array
    {
        return Http::recorded()->map(fn (array $pair): array => [basename(dirname($pair[0]->url())), $pair[0]->header('X-License-Key')[0], $pair[0]->header('X-Instance-Id')[0]])->all();
    }

    private function failToSave(): void
    {
        $this->database->statement('CREATE TRIGGER full_disk BEFORE UPDATE OF license ON zp_plugins BEGIN SELECT RAISE(ABORT, \'disk is full\'); END');
    }

    public function test_the_same_key_again_keeps_its_use(): void
    {
        $this->installedNotes(['license' => self::KEY, 'activatedInstallId' => 'install-1']);
        Http::fake(['*' => Http::response(['valid' => true])]);

        $this->assertNull($this->service()->changeLicenseKey(3, self::KEY));
        $this->assertSame([['verify', self::KEY, 'install-1']], $this->calls());

        // Also when it can't be saved: the plugin still has this key.
        $this->failToSave();
        $this->messageOf(fn (): ?PluginProblem => $this->service()->changeLicenseKey(3, self::KEY));
        $this->assertSame(['verify', 'verify'], array_column($this->calls(), 0));
    }

    public function test_the_same_key_with_another_install_id_releases_the_old_id(): void
    {
        $this->installedNotes(['license' => self::KEY, 'activatedInstallId' => 'install-0']);
        Http::fake(['*' => Http::response(['valid' => true])]);

        $this->assertNull($this->service()->changeLicenseKey(3, self::KEY));

        $this->assertSame([['verify', self::KEY, 'install-1'], ['deactivate', self::KEY, 'install-0']], $this->calls());
        $this->assertSame('install-1', $this->database->table('zp_plugins')->where('id', 3)->value('activatedInstallId'));
    }

    public function test_a_new_key_is_checked_again_after_the_old_one_is_released_from_the_same_install(): void
    {
        $this->installedNotes(['activatedInstallId' => 'install-1']);
        Http::fake(['*' => Http::response(['valid' => true])]);

        $this->assertNull($this->service()->changeLicenseKey(3, self::KEY));

        $this->assertSame([['verify', self::KEY, 'install-1'], ['deactivate', 'OLD-MADE-UP-KEY', 'install-1'], ['verify', self::KEY, 'install-1']], $this->calls());
    }

    public function test_it_says_so_when_the_new_key_is_refused_after_the_old_one_was_released(): void
    {
        $this->installedNotes(['activatedInstallId' => 'install-1']);
        $checks = 0;
        Http::fake(function (Request $request) use (&$checks) {
            // Another Leantime took the use that was free for a moment.
            $valid = ! str_contains($request->url(), '/verify/') || ++$checks === 1;

            return Http::response($valid ? ['valid' => true] : ['valid' => false, 'error' => 'Remaining activations is equal to zero']);
        });

        $problem = $this->service()->changeLicenseKey(3, self::KEY);

        $this->assertSame(__('text.plugin_install_no_activations_left'), $problem?->message);
        $row = $this->database->table('zp_plugins')->where('id', 3)->first();
        $this->assertSame(self::KEY, $row->license, 'the new key is saved');
        $this->assertNull($row->activatedInstallId, 'and known not to be in use');

        // Nothing of it is left for the next change.
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['*' => Http::response(['valid' => true])]);
        $this->assertNull($this->service()->changeLicenseKey(3, self::KEY));
    }

    public function test_the_old_key_is_released_too_when_no_use_of_it_was_recorded(): void
    {
        $this->installedNotes(['enabled' => 0, 'activatedInstallId' => null]);
        Http::fake(['https://marketplace.test/ltmp-api/deactivate/*' => Http::response(['valid' => false, 'error' => 'Invalid license key']), '*' => Http::response(['valid' => true])]);

        $this->assertNull($this->service()->changeLicenseKey(3, self::KEY));

        $this->assertContains(['deactivate', 'OLD-MADE-UP-KEY', 'install-1'], $this->calls());
        $this->assertSame(self::KEY, $this->database->table('zp_plugins')->where('id', 3)->value('license'));
    }

    public function test_a_package_name_the_store_spells_differently_uses_the_stores_name(): void
    {
        $this->installedNotes(['name' => 'acme/note-taker', 'foldername' => 'NoteTaker', 'activatedInstallId' => 'install-1']);
        mkdir($this->pluginFolder.'NoteTaker');
        file_put_contents($this->pluginFolder.'NoteTaker/composer.json', json_encode(['extra' => ['marketplace' => ['softwareProductId' => 'acme_noteTaker']]]));
        touch($this->pluginFolder.'NoteTaker/NoteTaker.phar');
        Http::fake(['*' => Http::response(['valid' => true])]);

        $this->assertNull($this->service()->changeLicenseKey(3, self::KEY));
        $this->assertSame(['acme_noteTaker'], array_values(array_unique(Http::recorded()->map(fn (array $pair): string => basename($pair[0]->url()))->all())));

        // An install of it, which only knows the store's name, holds the same lock.
        $install = (new \ReflectionMethod(Plugins::class, 'installLock'))->invoke($this->service(), 'acme_noteTaker');
        $this->assertTrue($install->get());
        try {
            $this->assertSame(__('notification.plugin_update_busy'), $this->messageOf(fn (): ?PluginProblem => $this->service()->changeLicenseKey(3, self::KEY)));
        } finally {
            $install->release();
        }
    }

    public function test_without_its_files_the_stores_list_knows_the_name(): void
    {
        $listing = new MarketplacePlugin;
        $listing->identifier = 'acme_noteTaker';
        Cache::store('installation')->set('plugins.marketplacePluginsFlat', ['acme_notetaker' => $listing]);

        $plugin = new InstalledPlugin;
        $plugin->name = 'acme/note-taker';
        $plugin->foldername = 'Gone';

        try {
            $this->assertSame('acme_noteTaker', $this->service()->marketplaceIdentifier($plugin));
        } finally {
            Cache::store('installation')->forget('plugins.marketplacePluginsFlat');
        }
    }

    public function test_a_plugin_installed_from_another_window_only_gets_the_new_key(): void
    {
        $this->installedNotes(['activatedInstallId' => 'install-0']);
        Http::fake(['*' => Http::response(['valid' => true])]);

        $this->assertSame(3, $this->service()->installWithKey('acme_notes', self::KEY));

        $this->assertSame([], $this->installs, 'its files are there');
        $this->assertSame([['verify', self::KEY, 'install-1'], ['deactivate', 'OLD-MADE-UP-KEY', 'install-0']], $this->calls());
    }

    public function test_files_that_someone_put_back_already_are_left_alone(): void
    {
        $this->installedNotes();
        Http::fake();

        $this->service()->installAgain(3);

        Http::assertNothingSent();
        $this->assertSame([], $this->installs);
    }

    public function test_install_again_uses_the_saved_key_and_changes_nothing_else(): void
    {
        $this->installedNotes(['enabled' => 1, 'activatedInstallId' => 'install-0']);
        unlink($this->pluginFolder.'Notes/Notes.phar');
        $this->offer(['1.0.0']);

        $this->service()->installAgain(3);

        $this->assertSame([['acme_notes', '1.0.0', 'OLD-MADE-UP-KEY']], $this->installs);
        Http::assertSentCount(1);
    }

    public function test_two_people_cannot_change_the_same_plugin_at_once(): void
    {
        $this->installedNotes();
        Http::fake();
        $other = Cache::lock('plugins.change.3', 60);
        $this->assertTrue($other->get());

        try {
            foreach (['changeLicenseKey' => [3, self::KEY], 'installAgain' => [3], 'enablePlugin' => [3], 'performPluginAction' => ['disable', 3], 'removePlugin' => [3]] as $action => $arguments) {
                $this->assertSame(__('notification.plugin_update_busy'), $this->messageOf(fn () => $this->service()->{$action}(...$arguments)));
            }
        } finally {
            $other->release();
        }

        Http::assertNothingSent();
    }

    public function test_a_store_that_does_not_confirm_the_release_does_not_undo_the_new_key(): void
    {
        $this->installedNotes();
        Http::fake([
            'https://marketplace.test/ltmp-api/verify/*' => Http::response(['valid' => true]),
            '*' => Http::response('<h1>Down</h1>', 503),
        ]);

        $this->assertNull($this->service()->changeLicenseKey(3, self::KEY));

        $row = $this->database->table('zp_plugins')->where('id', 3)->first();
        $this->assertSame([self::KEY, 'install-1'], [$row->license, $row->activatedInstallId]);
    }

    public function test_a_key_is_not_changed_while_the_plugin_is_being_updated(): void
    {
        $this->installedNotes();
        Http::fake(['*' => Http::response(['valid' => true])]);
        $update = Cache::lock('plugins.install.acmenotes', 60);
        $this->assertTrue($update->get());

        try {
            $this->assertSame(__('notification.plugin_update_busy'), $this->messageOf(fn (): ?PluginProblem => $this->service()->changeLicenseKey(3, self::KEY)));
        } finally {
            $update->release();
        }

        Http::assertNothingSent();
        $this->assertSame('OLD-MADE-UP-KEY', $this->database->table('zp_plugins')->where('id', 3)->value('license'));
        $this->assertNull($this->service()->changeLicenseKey(3, self::KEY), 'and the lock is free again');
    }

    public function test_missing_files_come_back_with_the_new_key(): void
    {
        $this->installedNotes();
        unlink($this->pluginFolder.'Notes/Notes.phar');
        $this->offer(['1.0.0']);

        $this->assertNull($this->service()->changeLicenseKey(3, self::KEY));

        $this->assertSame([['acme_notes', '1.0.0', self::KEY]], $this->installs);
    }

    public function test_a_second_window_waits_for_the_first_install(): void
    {
        Http::fake();
        $first = Cache::lock('plugins.add.acmenotes', 60);
        $this->assertTrue($first->get());

        try {
            $this->assertSame(__('notification.plugin_update_busy'), $this->messageOf(fn (): int => $this->service()->installWithKey('acme_notes', self::KEY)));
        } finally {
            $first->release();
        }

        Http::assertNothingSent();
    }

    public function test_a_key_the_marketplace_refuses_is_not_saved(): void
    {
        $this->installedNotes();
        Http::fake(['*' => Http::response(['valid' => false, 'error' => 'invalid_license'])]);

        $problem = $this->service()->changeLicenseKey(3, self::KEY);

        $this->assertSame(__('text.plugin_install_key_unknown'), $problem->message);
        $this->assertSame('OLD-MADE-UP-KEY', $this->database->table('zp_plugins')->where('id', 3)->value('license'));
    }

    public function test_without_an_answer_the_saved_key_stays(): void
    {
        $this->installedNotes();

        foreach ([Http::response('<h1>Down</h1>', 503, ['Content-Type' => 'text/html']), Http::response('<h1>Blocked</h1>', 200, ['Content-Type' => 'text/html']), fn (): never => throw new \Illuminate\Http\Client\ConnectionException('no')] as $answer) {
            Http::swap(new \Illuminate\Http\Client\Factory);
            Http::fake(['*' => $answer]);

            $this->assertSame(__('notification.marketplace_unreachable'), $this->messageOf(fn (): ?PluginProblem => $this->service()->changeLicenseKey(3, self::KEY)));
            $this->assertSame('OLD-MADE-UP-KEY', $this->database->table('zp_plugins')->where('id', 3)->value('license'));
        }
    }

    public function test_a_database_error_does_not_hold_the_key(): void
    {
        $this->installedNotes();
        Http::fake(['*' => Http::response(['valid' => true])]);
        $this->failToSave();

        try {
            $this->service()->changeLicenseKey(3, self::KEY);
            $this->fail('The database refused the query');
        } catch (\RuntimeException $e) {
            $row = $this->database->table('zp_plugins')->where('id', 3)->first();
            $this->assertSame(['OLD-MADE-UP-KEY', 'install-0'], [$row->license, $row->activatedInstallId], 'the old key stays, and stays activated');
            $this->assertSame(self::KEY, Http::recorded()->last()[0]->header('X-License-Key')[0], 'the use of the new key is given back');
            $this->assertStringContainsString('disk is full', $e->getMessage());
            for ($error = $e; $error !== null; $error = $error->getPrevious()) {
                $this->assertStringNotContainsString(self::KEY, (string) $error);
            }
        }
    }

    public function test_a_slow_install_gets_more_time_but_never_less_than_there_was(): void
    {
        $before = ini_get('max_execution_time');

        try {
            foreach (['30' => '300', '0' => '0', '600' => '600'] as $limit => $expected) {
                $this->offer(['1.0.0']);
                ini_set('max_execution_time', (string) $limit);
                $this->service()->installWithKey('acme_notes', self::KEY);

                $this->assertSame($expected, ini_get('max_execution_time'));
            }
        } finally {
            ini_set('max_execution_time', $before);
        }
    }

    public function test_only_one_request_installs_a_plugin_and_others_can_see_that_it_is_at_it(): void
    {
        $this->offer(['1.0.0']);
        $service = $this->service();
        $seen = [];
        $second = '';
        $this->duringInstall = function () use ($service, &$seen, &$second): void {
            $this->duringInstall = null;
            // However the identifier is spelled.
            $seen = [$service->isBeingInstalled('Acme-Notes'), $service->isBeingInstalled('acme_other')];
            $second = $this->messageOf(fn (): int => $service->installWithKey('acme_notes', self::KEY));
        };

        $this->assertFalse($service->isBeingInstalled('acme_notes'));
        $service->installWithKey('acme_notes', self::KEY);

        $this->assertSame([true, false], $seen);
        $this->assertSame(__('notification.plugin_update_busy'), $second);
        $this->assertCount(1, $this->installs);
        $this->assertFalse($service->isBeingInstalled('acme_notes'));
    }
}

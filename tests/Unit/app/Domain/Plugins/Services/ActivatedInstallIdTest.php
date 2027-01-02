<?php

namespace Unit\app\Domain\Plugins\Services;

use Illuminate\Support\Facades\Http;
use Leantime\Core\Configuration\AppSettings;
use Leantime\Core\Configuration\Environment;
use Leantime\Core\Db\Db as DbCore;
use Leantime\Core\Plugins\PluginCompatibility;
use Leantime\Domain\Notifications\Services\Notifications;
use Leantime\Domain\Plugins\Repositories\Plugins as PluginRepository;
use Leantime\Domain\Plugins\Services\Plugins;
use Leantime\Domain\Setting\Services\Setting as SettingsService;
use Leantime\Domain\Users\Services\Users as UsersService;
use Unit\app\Domain\Install\SqliteStandInForInstalledDatabase;
use Unit\TestCase;

/**
 * A plugin's license is checked with and released from the install ID it was activated with,
 * whatever the current one is; without a readable install ID the marketplace isn't called at all.
 *
 * Runs the real plugin repository on in-memory SQLite, with the marketplace faked.
 */
final class ActivatedInstallIdTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private SqliteStandInForInstalledDatabase $database;

    protected function setUp(): void
    {
        parent::setUp();

        $this->database = new class extends SqliteStandInForInstalledDatabase
        {
            /** Run instead of reading the recorded install ID, to make that read fail. */
            public ?\Closure $failingReads = null;

            public function select($query, $bindings = [], $useReadPdo = true)
            {
                if ($this->failingReads !== null && str_starts_with($query, 'select "activatedInstallId"')) {
                    ($this->failingReads)();
                }

                return parent::select($query, $bindings, $useReadPdo);
            }
        };
        $this->database->statement('CREATE TABLE zp_plugins (id INTEGER PRIMARY KEY, name TEXT, enabled INTEGER, description TEXT, version TEXT, installdate TEXT, foldername TEXT, homepage TEXT, authors TEXT, license TEXT, format TEXT, "activatedInstallId" TEXT)');
    }

    /** The Notes plugin (id 3), enabled, activated with the given install ID. */
    private function installNotes(?string $activatedInstallId): void
    {
        $this->database->table('zp_plugins')->insert([
            'id' => 3, 'name' => 'leantime/notes', 'enabled' => 1, 'description' => '', 'version' => '1.4.2',
            'installdate' => '2026-12-01 00:00:00', 'foldername' => 'Notes', 'homepage' => '', 'authors' => '[]',
            'license' => 'key-123', 'format' => 'phar', 'activatedInstallId' => $activatedInstallId,
        ]);
    }

    private function repository(): PluginRepository
    {
        return new PluginRepository($this->make(DbCore::class, ['getConnection' => fn (): SqliteStandInForInstalledDatabase => $this->database]));
    }

    private function recordedId(): ?string
    {
        return $this->database->table('zp_plugins')->where('id', 3)->value('activatedInstallId');
    }

    /** @param array<string, mixed> $answers What the marketplace answers to verify and deactivate. */
    private function plugins(?string $currentInstallId, array $answers = [], ?PluginRepository $repository = null): Plugins
    {
        Http::fake([
            'https://marketplace.test/ltmp-api/verify/*' => $answers['verify'] ?? Http::response(['valid' => true]),
            'https://marketplace.test/ltmp-api/deactivate/*' => $answers['deactivate'] ?? Http::response(['valid' => true]),
        ]);

        $appSettings = new AppSettings;
        $users = $this->makeEmpty(UsersService::class, ['getNumberOfUsers' => 3, 'getAll' => []]);
        app()->instance(UsersService::class, $users);
        app()->instance(Notifications::class, $this->makeEmpty(Notifications::class));

        return $this->make(Plugins::class, [
            'config' => $this->make(Environment::class, ['plugins' => '']),
            'marketplaceUrl' => 'https://marketplace.test',
            'appSettings' => $appSettings,
            'compatibility' => $this->makeEmpty(PluginCompatibility::class, ['isCompatible' => true, 'rangeFor' => '*']),
            'pluginRepository' => $repository ?? $this->repository(),
            'settingsService' => $this->makeEmpty(SettingsService::class, ['getCompanyId' => $currentInstallId]),
            'usersService' => $users,
            'pharSignature' => ['hash' => 'abc', 'hash_type' => 'SHA-1'],
            'clearCache' => null,
        ]);
    }

    /** @return array<int, string> "verify:<install ID>" / "deactivate:<install ID>" per marketplace call */
    private function marketplaceCalls(): array
    {
        return Http::recorded()
            ->map(fn ($pair): string => explode('/', (string) parse_url($pair[0]->url(), PHP_URL_PATH))[2].':'.$pair[0]->header('X-Instance-Id')[0])
            ->values()
            ->all();
    }

    public function test_disabling_releases_the_install_id_the_plugin_was_activated_with(): void
    {
        $this->installNotes('id-at-activation');

        $this->assertTrue($this->plugins('current-id')->disablePlugin(3));

        $this->assertSame(['deactivate:id-at-activation'], $this->marketplaceCalls());
        $this->assertNull($this->recordedId(), 'released: nothing is left to release');
    }

    public function test_a_failed_license_check_releases_the_install_id_the_plugin_was_activated_with(): void
    {
        $this->installNotes('id-at-activation');
        $plugins = $this->plugins('current-id', ['verify' => Http::response(['valid' => false])]);

        $this->assertFalse($plugins->validLicense($this->repository()->getPlugin(3)));

        $this->assertSame(['verify:id-at-activation', 'deactivate:id-at-activation'], $this->marketplaceCalls());
        $this->assertSame(0, (int) $this->database->table('zp_plugins')->where('id', 3)->value('enabled'));
    }

    public function test_a_plugin_without_a_recorded_id_releases_the_current_one(): void
    {
        $this->installNotes(null);

        $this->plugins('current-id')->disablePlugin(3);

        $this->assertSame(['deactivate:current-id'], $this->marketplaceCalls());
    }

    /** After a core update, until the database is migrated. */
    public function test_disabling_works_before_the_column_exists(): void
    {
        $this->installNotes(null);
        $missingColumn = fn (): never => throw new \PDOException("Unknown column 'activatedInstallId'");
        // SQLite reads an unknown quoted column as text, so the read is made to fail like MySQL's.
        $this->database->statement('ALTER TABLE zp_plugins DROP COLUMN "activatedInstallId"');
        $this->database->failingReads = $missingColumn;
        $repository = $this->construct(
            PluginRepository::class,
            [$this->make(DbCore::class, ['getConnection' => fn (): SqliteStandInForInstalledDatabase => $this->database])],
            ['recordActivatedInstallId' => $missingColumn, 'clearActivatedInstallId' => $missingColumn],
        );
        $plugins = $this->plugins('current-id', repository: $repository);

        $this->assertTrue($plugins->disablePlugin(3));
        $this->assertTrue($plugins->enablePlugin(3));

        $this->assertSame(['deactivate:current-id', 'verify:current-id'], $this->marketplaceCalls());
    }

    public function test_a_license_check_does_not_bring_back_an_id_released_while_it_ran(): void
    {
        $this->installNotes('id-at-activation');
        // An administrator disables the plugin while the marketplace answers the daily check.
        $plugins = $this->plugins('current-id', ['verify' => function () {
            $this->repository()->clearActivatedInstallId(3, 'key-123', 'id-at-activation');

            return Http::response(['valid' => true]);
        }]);

        $plugins->validLicense($this->repository()->getPlugin(3));

        $this->assertNull($this->recordedId());
    }

    public function test_only_what_was_released_is_forgotten(): void
    {
        $this->installNotes('install-b');

        // Another key, or another install ID, by the time the marketplace has answered.
        $this->repository()->clearActivatedInstallId(3, 'another-key', 'install-b');
        $this->repository()->clearActivatedInstallId(3, 'key-123', 'install-a');
        $this->assertSame('install-b', $this->recordedId());

        $this->repository()->clearActivatedInstallId(3, 'key-123', 'install-b');
        $this->assertNull($this->recordedId());
    }

    public function test_a_failed_read_of_the_recorded_id_calls_nobody_instead_of_using_the_current_one(): void
    {
        $this->installNotes('id-at-activation');
        $this->database->failingReads = fn (): never => throw new \PDOException('Lost connection');

        $this->assertTrue($this->plugins('current-id')->disablePlugin(3));

        $this->assertSame([], $this->marketplaceCalls());
    }

    /**
     * An outage, or an answer that isn't the marketplace's (a maintenance page). Enabling the
     * plugin again then continues with the same activation.
     *
     * @dataProvider unclearAnswers
     */
    public function test_a_release_the_marketplace_did_not_confirm_keeps_the_recorded_id(string $body, int $status): void
    {
        $this->installNotes('id-at-activation');
        $plugins = $this->plugins('current-id', ['deactivate' => Http::response($body, $status)]);

        $plugins->disablePlugin(3);
        $this->assertSame('id-at-activation', $this->recordedId());

        $plugins->enablePlugin(3);
        $this->assertSame(['deactivate:id-at-activation', 'verify:id-at-activation'], $this->marketplaceCalls());
    }

    /** @return array<string, array{0: string, 1: int}> */
    public static function unclearAnswers(): array
    {
        return ['outage' => ['', 503], 'maintenance page' => ['<html>maintenance</html>', 200]];
    }

    public function test_enabling_again_records_the_id_the_license_is_activated_with_now(): void
    {
        $this->installNotes('id-at-activation');
        $plugins = $this->plugins('current-id');

        $plugins->disablePlugin(3);
        $this->assertTrue($plugins->enablePlugin(3));

        $this->assertSame('current-id', $this->recordedId());
    }

    public function test_a_license_check_uses_the_recorded_id_and_keeps_it(): void
    {
        $this->installNotes('id-at-activation');
        $plugins = $this->plugins('current-id');

        $this->assertTrue($plugins->validLicense($this->repository()->getPlugin(3)));

        $this->assertSame(['verify:id-at-activation'], $this->marketplaceCalls());
        $this->assertSame('id-at-activation', $this->recordedId());
    }

    public function test_without_a_readable_install_id_the_marketplace_is_not_called(): void
    {
        $this->installNotes(null);
        $plugins = $this->plugins(null);

        $this->assertTrue($plugins->validLicense($this->repository()->getPlugin(3)), 'the plugin keeps running');
        $this->assertTrue($plugins->disablePlugin(3), 'disabling still works');

        $this->assertSame([], $this->marketplaceCalls());
        $this->assertNull($this->recordedId());
    }
}

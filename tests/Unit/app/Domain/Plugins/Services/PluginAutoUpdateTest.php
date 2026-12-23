<?php

namespace Unit\app\Domain\Plugins\Services;

use Illuminate\Support\Facades\Http;
use Leantime\Core\Configuration\AppSettings;
use Leantime\Core\Configuration\Environment;
use Leantime\Core\Plugins\PluginCompatibility;
use Leantime\Domain\Plugins\Models\InstalledPlugin;
use Leantime\Domain\Plugins\Repositories\Plugins as PluginRepository;
use Leantime\Domain\Plugins\Services\Plugins;
use Leantime\Domain\Setting\Services\Setting as SettingsService;
use Unit\TestCase;

/**
 * Automatic plugin updates are off by default; when on, the daily job installs minor and patch
 * releases only. The update check asks the marketplace in one batch request when it can.
 */
final class PluginAutoUpdateTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /** @var array<int, array{0: int, 1: string}> plugin id and the exact version asked for */
    private array $updatedIds = [];

    private function plugin(int $id, string $folder, string $version): InstalledPlugin
    {
        $plugin = new InstalledPlugin;
        $plugin->id = $id;
        $plugin->name = 'leantime/'.strtolower($folder);
        $plugin->foldername = $folder;
        $plugin->format = 'phar';
        $plugin->version = $version;
        $plugin->enabled = true;
        $plugin->license = 'key';

        return $plugin;
    }

    /**
     * @param  array<string, string>  $available  What checkForUpdates() finds.
     */
    private function service(array $available, bool $autoUpdate, ?callable $updatePlugin = null, ?string $php = 'php'): Plugins
    {
        return $this->make(Plugins::class, [
            'config' => $this->make(Environment::class, ['plugins' => '']),
            'phpCommand' => $php,
            'pluginRepository' => $this->makeEmpty(PluginRepository::class, [
                'getAllPlugins' => fn (): array => [$this->plugin(1, 'Notes', '1.4.2'), $this->plugin(2, 'PgmPro', '1.3.1')],
            ]),
            'settingsService' => $this->makeEmpty(SettingsService::class, [
                'getCompanyId' => 'instance-1',
                'getSetting' => fn ($key, $default = false) => $key === 'plugins.autoUpdate' ? ($autoUpdate ? '1' : '0') : $default,
            ]),
            'checkForUpdates' => fn (): array => ['updates' => $available, 'failed' => []],
            'updatePluginTo' => $updatePlugin ?? function (InstalledPlugin $plugin, string $version): void {
                $this->updatedIds[] = [$plugin->id, $version];
            },
        ]);
    }

    public function test_a_server_that_cannot_test_an_update_gets_no_automatic_ones(): void
    {
        $result = $this->service(['Notes' => '1.5.0'], true, php: null)->runScheduledUpdates();

        $this->assertSame([], $this->updatedIds);
        $this->assertSame(['Notes' => '1.5.0'], $result['available'], 'the page still offers it');
        $this->assertSame([], $result['failed']);
    }

    public function test_minor_and_patch_versions_are_recognised(): void
    {
        $this->assertTrue(Plugins::isMinorOrPatchUpdate('1.4.2', '1.5.0'));
        $this->assertTrue(Plugins::isMinorOrPatchUpdate('v1.4.2', '1.4.3'));
        $this->assertFalse(Plugins::isMinorOrPatchUpdate('1.4.2', '2.0.0'));
        $this->assertFalse(Plugins::isMinorOrPatchUpdate('1.4.2', '1.4.2'));
    }

    public function test_nothing_is_installed_while_automatic_updates_are_off(): void
    {
        $result = $this->service(['Notes' => '1.5.0'], autoUpdate: false)->runScheduledUpdates();

        $this->assertSame(['Notes' => '1.5.0'], $result['available']);
        $this->assertSame([], $result['updated']);
        $this->assertSame([], $this->updatedIds);
    }

    public function test_minor_updates_install_and_major_ones_wait(): void
    {
        $result = $this->service(['Notes' => '1.5.0', 'PgmPro' => '2.0.0'], autoUpdate: true)->runScheduledUpdates();

        $this->assertSame(['Notes' => '1.5.0'], $result['updated']);
        $this->assertSame(['PgmPro' => '2.0.0'], $result['waiting']);
        // Pinned to the version that passed the check.
        $this->assertSame([[1, '1.5.0']], $this->updatedIds);
    }

    public function test_a_failed_automatic_update_is_reported_not_thrown(): void
    {
        $result = $this->service(['Notes' => '1.5.0'], autoUpdate: true, updatePlugin: fn (): never => throw new \RuntimeException('rolled back: broken release'))
            ->runScheduledUpdates();

        $this->assertSame([], $result['updated']);
        $this->assertSame(['Notes' => 'rolled back: broken release'], $result['failed']);
    }

    /**
     * @param  array<string, mixed>  $savedSettings  Receives every saved setting.
     */
    private function serviceForRenewalCheck(array &$savedSettings, ?InstalledPlugin $installed = null): Plugins
    {
        $appSettings = new AppSettings;
        $appSettings->appVersion = '3.12.0';

        return $this->make(Plugins::class, [
            'config' => $this->make(Environment::class, ['plugins' => '']),
            'marketplaceUrl' => 'https://marketplace.test',
            'pluginRepository' => $this->makeEmpty(PluginRepository::class, ['getAllPlugins' => fn (): array => [$installed ?? $this->plugin(1, 'Notes', '1.4.2')]]),
            'appSettings' => $appSettings,
            'compatibility' => new PluginCompatibility($appSettings),
            'settingsService' => $this->makeEmpty(SettingsService::class, [
                'getCompanyId' => 'instance-1',
                // Already notified, so no notification queries run.
                'getSetting' => fn ($key, $default = false) => match (true) {
                    str_starts_with($key, 'plugins.renewalNotified.') => '1.6.0',
                    str_starts_with($key, 'plugins.updateNotified.') => '1.5.0',
                    default => $default,
                },
                'saveSetting' => function ($key, $value) use (&$savedSettings): bool {
                    $savedSettings[$key] = $value;

                    return true;
                },
            ]),
            'clearCache' => null,
        ]);
    }

    /** The key's updates plan ended: the newer release is kept for "renew to update", never as an installable update. */
    public function test_a_release_the_license_key_does_not_get_is_kept_as_a_renewal_hint(): void
    {
        Http::fake([
            '*/ltmp-api/latest*' => Http::response([
                'plugins' => ['leantime_notes' => [['version_number' => '1.4.2', 'supported_version_from' => '3.0', 'supported_version_to' => 'latest']]],
                'withheld' => ['leantime_notes' => ['version' => '1.6.0', 'updates_ended' => '2026-03-01']],
            ]),
        ]);

        $saved = [];
        $result = $this->serviceForRenewalCheck($saved)->checkForUpdates();

        $this->assertSame(['updates' => [], 'failed' => []], $result);
        $this->assertSame(json_encode(['Notes' => ['version' => '1.6.0', 'endedOn' => '2026-03-01']]), $saved['plugins.renewalUpdates']);
    }

    /** The marketplace filters by key and records a held-back update on the instance: both must reach it on either path. */
    public function test_the_batch_check_identifies_the_instance(): void
    {
        Http::fake(['*/ltmp-api/latest*' => Http::response(['plugins' => ['leantime_notes' => []]])]);

        $saved = [];
        $this->serviceForRenewalCheck($saved)->checkForUpdates();

        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/ltmp-api/latest')
            && $request->hasHeader('X-Instance-Id', 'instance-1')
            && $request->hasHeader('X-Leantime-Version', '3.12.0'));
    }

    public function test_the_per_plugin_check_sends_the_license_key_and_identifies_the_instance(): void
    {
        Http::fake([
            '*/ltmp-api/latest*' => Http::response('Not found', 404),
            '*/ltmp-api/details/*' => Http::response([
                'compatibility' => [],
                'withheld_update' => ['version' => '1.6.0', 'updates_ended' => '2026-03-01'],
            ]),
        ]);

        $saved = [];
        $this->serviceForRenewalCheck($saved)->checkForUpdates();

        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/ltmp-api/details/leantime_notes')
            && $request->hasHeader('X-License-Key', 'key')
            && $request->hasHeader('X-Instance-Id', 'instance-1')
            && $request->hasHeader('X-Leantime-Version', '3.12.0')
            && ! str_contains($request->url(), 'key'));
        // The per-plugin answer carries the held-back version too.
        $this->assertSame(json_encode(['Notes' => ['version' => '1.6.0', 'endedOn' => '2026-03-01']]), $saved['plugins.renewalUpdates']);
    }

    public function test_the_per_plugin_check_of_a_plugin_without_a_key_sends_no_license_header(): void
    {
        Http::fake([
            '*/ltmp-api/latest*' => Http::response('Not found', 404),
            '*/ltmp-api/details/*' => Http::response(['compatibility' => []]),
        ]);

        $keyless = $this->plugin(1, 'Notes', '1.4.2');
        $keyless->license = '';

        $saved = [];
        $this->serviceForRenewalCheck($saved, $keyless)->checkForUpdates();

        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/ltmp-api/details/leantime_notes')
            && ! $request->hasHeader('X-License-Key')
            && $request->hasHeader('X-Instance-Id', 'instance-1'));
    }

    /**
     * Stored license keys must not follow a redirect to another host. (The faked HTTP layer never
     * follows redirects, so the setting of the client itself is what can be checked.)
     */
    public function test_the_update_check_client_follows_no_redirects(): void
    {
        $saved = [];
        $client = (new \ReflectionMethod(Plugins::class, 'verifiedHttpClient'))->invoke($this->serviceForRenewalCheck($saved));

        $this->assertFalse($client->getOptions()['allow_redirects']);
    }

    /** A redirect answer is an unanswered check: the plugin is reported as failed, not as up to date. */
    public function test_a_redirected_update_check_counts_as_failed(): void
    {
        Http::fake(['https://marketplace.test/*' => Http::response('', 307, ['Location' => 'https://elsewhere.test/collect'])]);

        $saved = [];
        $result = $this->serviceForRenewalCheck($saved)->checkForUpdates();

        $this->assertSame(['Notes'], $result['failed']);
    }

    /** An update the key does get is offered, and the newer one it doesn't get is still shown for renewal. */
    public function test_an_included_update_and_a_withheld_one_are_both_reported(): void
    {
        Http::fake([
            '*/ltmp-api/latest*' => Http::response([
                'plugins' => ['leantime_notes' => [['version_number' => '1.5.0', 'supported_version_from' => '3.0', 'supported_version_to' => 'latest']]],
                'withheld' => ['leantime_notes' => ['version' => '1.6.0', 'updates_ended' => '2026-03-01']],
            ]),
        ]);

        $saved = [];
        $result = $this->serviceForRenewalCheck($saved)->checkForUpdates();

        $this->assertSame(['Notes' => '1.5.0'], $result['updates']);
        $this->assertSame(json_encode(['Notes' => ['version' => '1.6.0', 'endedOn' => '2026-03-01']]), $saved['plugins.renewalUpdates']);
    }

    /** Only a plain version and date are kept; the hint is rendered in My Apps and sent in a notification. */
    public function test_a_malformed_withheld_answer_is_ignored(): void
    {
        Http::fake([
            '*/ltmp-api/latest*' => Http::response([
                'plugins' => ['leantime_notes' => []],
                'withheld' => ['leantime_notes' => ['version' => '<b>1.6.0</b>', 'updates_ended' => 'soon']],
            ]),
        ]);

        $saved = [];
        $this->serviceForRenewalCheck($saved)->checkForUpdates();

        $this->assertSame('[]', $saved['plugins.renewalUpdates']);
    }

    /** Over plain http the check still runs, but no stored license key is sent on either path. */
    public function test_license_keys_are_not_sent_to_a_plain_http_marketplace(): void
    {
        Http::fake([
            '*/ltmp-api/latest*' => Http::response('Not found', 404),
            '*/ltmp-api/details/*' => Http::response(['compatibility' => []]),
        ]);

        $saved = [];
        $plugins = $this->serviceForRenewalCheck($saved);
        $plugins->marketplaceUrl = 'http://marketplace.test';

        $this->assertSame(['updates' => [], 'failed' => []], $plugins->checkForUpdates());
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/ltmp-api/latest') && $request->method() === 'GET');
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/ltmp-api/details/'));
        Http::assertNotSent(fn ($request): bool => $request->hasHeader('X-License-Key') || str_contains($request->body(), 'key') || str_contains($request->url(), 'licenses'));
    }

    public function test_an_impossible_plan_end_date_is_ignored(): void
    {
        Http::fake([
            '*/ltmp-api/latest*' => Http::response([
                'plugins' => ['leantime_notes' => []],
                'withheld' => ['leantime_notes' => ['version' => '1.6.0', 'updates_ended' => '2026-02-30']],
            ]),
        ]);

        $saved = [];
        $this->serviceForRenewalCheck($saved)->checkForUpdates();

        $this->assertSame('[]', $saved['plugins.renewalUpdates']);
    }

    public function test_update_check_without_license_keys_asks_with_a_plain_get(): void
    {
        Http::fake(['*/ltmp-api/latest*' => Http::response(['plugins' => ['leantime_notes' => []]])]);

        $keyless = $this->plugin(1, 'Notes', '1.4.2');
        $keyless->license = '';

        $appSettings = new AppSettings;
        $appSettings->appVersion = '3.12.0';
        $plugins = $this->make(Plugins::class, [
            'config' => $this->make(Environment::class, ['plugins' => '']),
            'marketplaceUrl' => 'https://marketplace.test',
            'pluginRepository' => $this->makeEmpty(PluginRepository::class, ['getAllPlugins' => fn (): array => [$keyless]]),
            'appSettings' => $appSettings,
            'compatibility' => new PluginCompatibility($appSettings),
            'settingsService' => $this->makeEmpty(SettingsService::class, ['getCompanyId' => 'instance-1', 'getSetting' => fn ($key, $default = false) => $default]),
            'clearCache' => null,
        ]);

        $this->assertSame(['updates' => [], 'failed' => []], $plugins->checkForUpdates());
        Http::assertSent(fn ($request): bool => $request->method() === 'GET' && str_contains($request->url(), 'identifiers=leantime_notes'));
    }

    public function test_update_check_uses_the_batch_endpoint_when_the_marketplace_has_it(): void
    {
        Http::fake([
            '*/ltmp-api/latest*' => Http::response(['plugins' => [
                'leantime_notes' => [['version_number' => '1.5.0', 'supported_version_from' => '3.0', 'supported_version_to' => 'latest']],
            ]]),
            '*/ltmp-api/details/*' => Http::response([], 500),
        ]);

        $appSettings = new AppSettings;
        $appSettings->appVersion = '3.12.0';
        $plugins = $this->make(Plugins::class, [
            'config' => $this->make(Environment::class, ['plugins' => '']),
            'marketplaceUrl' => 'https://marketplace.test',
            'pluginRepository' => $this->makeEmpty(PluginRepository::class, ['getAllPlugins' => fn (): array => [$this->plugin(1, 'Notes', '1.4.2')]]),
            'appSettings' => $appSettings,
            'compatibility' => new PluginCompatibility($appSettings),
            'settingsService' => $this->makeEmpty(SettingsService::class, ['getCompanyId' => 'instance-1', 'getSetting' => fn ($key, $default = false) => str_starts_with($key, 'plugins.updateNotified.') ? '1.5.0' : $default]),
            'clearCache' => null,
        ]);

        $this->assertSame(['updates' => ['Notes' => '1.5.0'], 'failed' => []], $plugins->checkForUpdates());
        // The license key goes along (so the marketplace lists only what the key gets), in the body: never in the URL.
        Http::assertSent(fn ($request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/ltmp-api/latest')
            && $request['identifiers'] === 'leantime_notes'
            && $request['licenses'] === ['leantime_notes' => 'key']);
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/ltmp-api/details/'));
    }

    public function test_update_check_falls_back_to_per_plugin_details_without_the_batch_endpoint(): void
    {
        Http::fake([
            '*/ltmp-api/latest*' => Http::response('Not found', 404),
            '*/ltmp-api/details/*' => Http::response(['name' => 'Notes', 'compatibility' => [
                ['version_number' => '1.5.0', 'supported_version_from' => '3.0', 'supported_version_to' => 'latest'],
            ]]),
        ]);

        $appSettings = new AppSettings;
        $appSettings->appVersion = '3.12.0';
        $plugins = $this->make(Plugins::class, [
            'config' => $this->make(Environment::class, ['plugins' => '']),
            'marketplaceUrl' => 'https://marketplace.test',
            'pluginRepository' => $this->makeEmpty(PluginRepository::class, ['getAllPlugins' => fn (): array => [$this->plugin(1, 'Notes', '1.4.2')]]),
            'appSettings' => $appSettings,
            'compatibility' => new PluginCompatibility($appSettings),
            'settingsService' => $this->makeEmpty(SettingsService::class, ['getCompanyId' => 'instance-1', 'getSetting' => fn ($key, $default = false) => str_starts_with($key, 'plugins.updateNotified.') ? '1.5.0' : $default]),
            'clearCache' => null,
        ]);

        $this->assertSame(['updates' => ['Notes' => '1.5.0'], 'failed' => []], $plugins->checkForUpdates());
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/ltmp-api/details/leantime_notes'));
    }

    public function test_a_plugin_left_out_of_the_batch_answer_is_asked_about_on_its_own(): void
    {
        Http::fake([
            '*/ltmp-api/latest*' => Http::response(['plugins' => ['leantime_other' => []]]),
            '*/ltmp-api/details/leantime_notes*' => Http::response(['name' => 'Notes', 'compatibility' => [
                ['version_number' => '1.5.0', 'supported_version_from' => '3.0', 'supported_version_to' => 'latest'],
            ]]),
        ]);

        $appSettings = new AppSettings;
        $appSettings->appVersion = '3.12.0';
        $plugins = $this->make(Plugins::class, [
            'config' => $this->make(Environment::class, ['plugins' => '']),
            'marketplaceUrl' => 'https://marketplace.test',
            'pluginRepository' => $this->makeEmpty(PluginRepository::class, ['getAllPlugins' => fn (): array => [$this->plugin(1, 'Notes', '1.4.2')]]),
            'appSettings' => $appSettings,
            'compatibility' => new PluginCompatibility($appSettings),
            'settingsService' => $this->makeEmpty(SettingsService::class, ['getCompanyId' => 'instance-1', 'getSetting' => fn ($key, $default = false) => str_starts_with($key, 'plugins.updateNotified.') ? '1.5.0' : $default]),
            'clearCache' => null,
        ]);

        $this->assertSame(['updates' => ['Notes' => '1.5.0'], 'failed' => []], $plugins->checkForUpdates());
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/ltmp-api/details/leantime_notes'));
    }
}

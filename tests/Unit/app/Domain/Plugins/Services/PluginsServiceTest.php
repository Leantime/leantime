<?php

namespace Unit\app\Domain\Plugins\Services;

use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response as HttpResponse;
use Leantime\Domain\Plugins\Models\InstalledPlugin;
use Leantime\Domain\Plugins\Models\MarketplacePlugin;
use Leantime\Domain\Plugins\Services\Plugins as PluginService;
use Unit\TestCase;

/**
 * Unit tests for the Plugins service helpers extracted during the
 * thin-controller refactor (buildMarketplacePluginFromRequest, isBundle,
 * parseMarketplaceError, performPluginAction).
 */
final class PluginsServiceTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    public function test_build_marketplace_plugin_from_request_decodes_json_fields(): void
    {
        /** @var PluginService $service */
        $service = $this->make(PluginService::class);

        $plugin = $service->buildMarketplacePluginFromRequest([
            'identifier' => 'acme-plugin',
            'name' => 'Acme Plugin',
            'categories' => json_encode([['slug' => 'reporting', 'name' => 'Reporting']]),
        ]);

        $this->assertInstanceOf(MarketplacePlugin::class, $plugin);
        $this->assertSame('acme-plugin', $plugin->identifier);
        $this->assertSame('Acme Plugin', $plugin->name);
        $this->assertSame([['slug' => 'reporting', 'name' => 'Reporting']], $plugin->categories);
    }

    public function test_build_marketplace_plugin_from_request_keeps_non_json_strings(): void
    {
        /** @var PluginService $service */
        $service = $this->make(PluginService::class);

        $plugin = $service->buildMarketplacePluginFromRequest([
            'name' => 'Just a string',
            'excerpt' => 'Not json',
        ]);

        $this->assertSame('Just a string', $plugin->name);
        $this->assertSame('Not json', $plugin->excerpt);
    }

    public function test_build_marketplace_plugin_from_request_ignores_disallowed_control_fields(): void
    {
        /** @var PluginService $service */
        $service = $this->make(PluginService::class);

        $plugin = $service->buildMarketplacePluginFromRequest([
            'identifier' => 'acme-plugin',
            'type' => 'system',
            'marketplaceUrl' => 'https://attacker.example.com',
        ]);

        // Allowlisted field is set; sensitive control fields are ignored and keep their defaults.
        $this->assertSame('acme-plugin', $plugin->identifier);
        $this->assertSame('marketplace', $plugin->type);
        $this->assertSame('', $plugin->marketplaceUrl);
    }

    /** @param  array<int, string>  $identifiers */
    private function category(string $name, array $identifiers): array
    {
        return ['name' => $name, 'description' => '', 'plugins' => array_fill_keys($identifiers, new MarketplacePlugin)];
    }

    public function test_each_plugin_is_listed_once_in_its_first_section(): void
    {
        /** @var PluginService $service */
        $service = $this->make(PluginService::class);

        $sections = $service->listEachPluginOnce([
            'plugins' => $this->category('Plugins', ['notes', 'fields', 'planner']),
            'favorites' => $this->category('Favorites', ['fields', 'notes']),
            'focus' => $this->category('Focus', ['planner', 'notes']),
            'teams' => $this->category('Teams', ['fields']),
            'empty' => $this->category('Empty', []),
        ]);

        // Section order kept, "teams" and "empty" have nothing left to show, "plugins" holds everything.
        $this->assertSame([
            'plugins' => ['notes', 'fields', 'planner'],
            'favorites' => ['fields', 'notes'],
            'focus' => ['planner'],
        ], array_map(fn (array $section): array => array_keys($section['plugins']), $sections));
        $this->assertSame('Focus', $sections['focus']['name']);
    }

    public function test_is_bundle_true_when_bundles_category_present(): void
    {
        /** @var PluginService $service */
        $service = $this->make(PluginService::class);

        $plugin = new MarketplacePlugin;
        $plugin->categories = [
            ['slug' => 'reporting'],
            ['slug' => 'bundles'],
        ];

        $this->assertTrue($service->isBundle($plugin));
    }

    public function test_is_bundle_false_when_no_bundles_category(): void
    {
        /** @var PluginService $service */
        $service = $this->make(PluginService::class);

        $plugin = new MarketplacePlugin;
        $plugin->categories = [
            ['slug' => 'reporting'],
        ];

        $this->assertFalse($service->isBundle($plugin));
    }

    public function test_parse_marketplace_error_extracts_clean_message(): void
    {
        /** @var PluginService $service */
        $service = $this->make(PluginService::class);

        $exception = new RequestException(
            new HttpResponse(new PsrResponse(500, [], '{"error":"License invalid"}'))
        );

        $this->assertSame('License invalid', $service->parseMarketplaceError($exception));
    }

    /** The marketplace refuses a release that doesn't support this Leantime version with a 409. */
    public function test_parse_marketplace_error_reads_a_409_refusal(): void
    {
        /** @var PluginService $service */
        $service = $this->make(PluginService::class);

        $exception = new RequestException(
            new HttpResponse(new PsrResponse(409, [], '{"error":"Version 1.4.5 of this plugin does not support Leantime 2.0.0","activated":false}'))
        );

        $this->assertSame('Version 1.4.5 of this plugin does not support Leantime 2.0.0', $service->parseMarketplaceError($exception));
    }

    /**
     * Laravel cuts the response body in the exception message to 120 characters, so a longer
     * marketplace message must be read from the response itself, not from the message.
     */
    public function test_parse_marketplace_error_reads_messages_longer_than_the_exception_summary(): void
    {
        /** @var PluginService $service */
        $service = $this->make(PluginService::class);

        $licenseNotFound = 'We could not find this license key. Please copy the key shown next to this plugin in My Account > License Keys on marketplace.leantime.io, or contact us at support@leantime.io';
        $exception = new RequestException(
            new HttpResponse(new PsrResponse(500, ['Content-Type' => 'application/json'], json_encode(['error' => $licenseNotFound, 'activated' => false])))
        );

        $this->assertSame($licenseNotFound, $service->parseMarketplaceError($exception));
    }

    public function test_parse_marketplace_error_without_a_reason_says_the_store_is_unreachable(): void
    {
        /** @var PluginService $service */
        $service = $this->make(PluginService::class);

        $exception = new RequestException(
            new HttpResponse(new PsrResponse(200, [], 'not-json'))
        );

        $this->assertSame(__('notification.marketplace_unreachable'), $service->parseMarketplaceError($exception));
    }

    public function test_perform_plugin_action_returns_success_descriptor(): void
    {
        /** @var PluginService $service */
        $service = $this->make(PluginService::class, [
            'enablePlugin' => fn (): bool => true,
        ]);

        $this->assertSame(
            ['notification.plugin_enable_success', 'success'],
            $service->performPluginAction('enable', 5)
        );
    }

    public function test_perform_plugin_action_returns_error_descriptor_on_failure(): void
    {
        /** @var PluginService $service */
        $service = $this->make(PluginService::class, [
            'disablePlugin' => fn (): false => false,
            'pluginRepository' => $this->makeEmpty(\Leantime\Domain\Plugins\Repositories\Plugins::class, ['getPlugin' => function (int $id): InstalledPlugin {
                $plugin = new \Leantime\Domain\Plugins\Models\InstalledPlugin;
                $plugin->id = $id;

                return $plugin;
            }]),
        ]);

        $this->assertSame(
            ['notification.plugin_disable_error', 'error'],
            $service->performPluginAction('disable', 5)
        );
    }

    public function test_perform_plugin_action_rejects_unknown_action(): void
    {
        /** @var PluginService $service */
        $service = $this->make(PluginService::class);

        $this->expectException(\InvalidArgumentException::class);

        $service->performPluginAction('explode', 5);
    }

    /**
     * #3594: compiled Blade views are keyed on the source mtime, which a phar plugin does not
     * change across releases, so an upgraded plugin kept running its old templates. Any plugin
     * change must drop the compiled views (and only the compiled .php files).
     */
    public function test_clear_cache_removes_compiled_views(): void
    {
        $compiledDir = sys_get_temp_dir().'/lt-compiled-views-'.uniqid();
        mkdir($compiledDir);
        file_put_contents($compiledDir.'/abc123.php', '<?php // compiled');
        file_put_contents($compiledDir.'/.gitignore', '*');
        config(['view.compiled' => $compiledDir]);
        $this->app->instance(\Leantime\Core\Auth\Permissions\PermissionService::class, $this->make(\Leantime\Core\Auth\Permissions\PermissionService::class, ['flushCache' => null]));

        $this->make(\Leantime\Domain\Plugins\Services\Plugins::class, ['appSettings' => app(\Leantime\Core\Configuration\AppSettings::class)])->clearCache();

        $this->assertFileDoesNotExist($compiledDir.'/abc123.php');
        $this->assertFileExists($compiledDir.'/.gitignore');

        @unlink($compiledDir.'/.gitignore');
        @rmdir($compiledDir);
    }

    /**
     * The role->permission grant map lives on the instance cache store (it comes from the
     * instance's own database), so a plugin change must flush it through the permission engine
     * rather than forgetting keys on the shared installation store.
     */
    public function test_clear_cache_flushes_the_permission_engine_cache(): void
    {
        $flushed = 0;
        $this->app->instance(\Leantime\Core\Auth\Permissions\PermissionService::class, $this->make(\Leantime\Core\Auth\Permissions\PermissionService::class, [
            'flushCache' => function () use (&$flushed): void {
                $flushed++;
            },
        ]));

        $this->make(\Leantime\Domain\Plugins\Services\Plugins::class, ['appSettings' => app(\Leantime\Core\Configuration\AppSettings::class)])->clearCache();

        $this->assertSame(1, $flushed);
    }

    /**
     * PostgreSQL refused installs at the "record" step: the install date was written as
     * date('y-m-d') ("26-12-15"), which MySQL accepts and PostgreSQL rejects for a DATETIME.
     */
    public function test_installed_plugin_gets_a_full_utc_install_timestamp(): void
    {
        $service = $this->make(PluginService::class, [
            'compatibility' => app(\Leantime\Core\Plugins\PluginCompatibility::class),
        ]);

        $before = \Carbon\CarbonImmutable::now('UTC')->subSecond();
        $plugin = (new \ReflectionMethod($service, 'pluginFromComposer'))->invoke($service, [
            'name' => 'leantime/acme',
            'description' => 'Acme',
            'version' => '1.0.0',
            'homepage' => 'https://example.com',
            'authors' => [],
        ], 'Acme', '', 'phar');
        $after = \Carbon\CarbonImmutable::now('UTC')->addSecond();

        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $plugin->installdate);

        $installed = \Carbon\CarbonImmutable::createFromFormat('Y-m-d H:i:s', $plugin->installdate, 'UTC');
        $this->assertTrue($installed->between($before, $after), 'installdate is the current time in UTC');
    }
}

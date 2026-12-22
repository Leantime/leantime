<?php

namespace Unit\app\Domain\Plugins\Services;

use Codeception\Test\Feature\Stub;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Configuration\AppSettings;
use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\Plugins\PluginCompatibility;
use Leantime\Core\Plugins\Plugins as CorePlugins;
use Leantime\Core\UI\Template;
use Leantime\Domain\Plugins\Exceptions\MarketplaceUnreachableException;
use Leantime\Domain\Plugins\Hxcontrollers\Marketplaceplugins;
use Leantime\Domain\Plugins\Models\InstalledPlugin;
use Leantime\Domain\Plugins\Models\MarketplacePlugin;
use Leantime\Domain\Plugins\Repositories\Plugins as PluginRepository;
use Leantime\Domain\Plugins\Services\Plugins;
use Leantime\Domain\Setting\Services\Setting as SettingsService;
use Leantime\Domain\Users\Services\Users as UsersService;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * "The marketplace doesn't answer" is told apart from "it has no plugins" and from a refusal, and
 * is said in plain words wherever someone waits for the marketplace.
 */
class MarketplaceUnreachableTest extends TestCase
{
    use Stub;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::store('installation')->forget('plugins.marketplacePluginsFlat');
    }

    protected function tearDown(): void
    {
        Cache::store('installation')->forget('plugins.marketplacePluginsFlat');
        parent::tearDown();
    }

    private function service(array $overrides = []): Plugins
    {
        $appSettings = new AppSettings;
        $appSettings->appVersion = '3.12.0';

        return $this->make(Plugins::class, $overrides + [
            'marketplaceUrl' => 'https://marketplace.test',
            'appSettings' => $appSettings,
            'compatibility' => new PluginCompatibility($appSettings),
            'settingsService' => $this->makeEmpty(SettingsService::class, ['getCompanyId' => 'instance-1']),
            'usersService' => $this->makeEmpty(UsersService::class, ['getNumberOfUsers' => 3]),
            'clearCache' => null,
        ]);
    }

    /** @return array<string, array{0: \Closure}> */
    public static function noAnswer(): array
    {
        return [
            'no connection' => [fn () => throw new ConnectionException('cURL error 7: Failed to connect')],
            'server error' => [fn () => Http::response('<h1>Error</h1>', 502)],
            'too busy' => [fn () => Http::response(['error' => 'slow down'], 429)],
            'a page instead of data' => [fn () => Http::response('<html>Sign in to this network</html>')],
        ];
    }

    /** @dataProvider noAnswer */
    public function test_no_answer_is_never_an_empty_list(\Closure $answer): void
    {
        Http::fake(['*' => $answer]);
        $known = ['acme_notes' => new MarketplacePlugin];
        Cache::store('installation')->set('plugins.marketplacePluginsFlat', $known);

        foreach ([
            fn () => $this->service()->getMarketplacePlugins(1),
            fn () => $this->service()->getLatestPluginUpdates(1),
            fn () => $this->service()->getMarketplacePlugin('acme_notes'),
        ] as $ask) {
            try {
                $ask();
                $this->fail('No answer must not look like an answer');
            } catch (MarketplaceUnreachableException $e) {
                $this->assertSame(__('notification.marketplace_unreachable'), $e->getMessage());
            }
        }

        // The names of installed plugins come from this list: an outage must not empty it.
        $this->assertEquals($known, Cache::store('installation')->get('plugins.marketplacePluginsFlat'));
    }

    public function test_an_answer_without_plugins_is_an_empty_list(): void
    {
        Http::fake(['*' => Http::response(['categories' => []])]);

        $this->assertSame([], $this->service()->getMarketplacePlugins(1));
        $this->assertSame([], $this->service()->getLatestPluginUpdates(1));
    }

    public function test_the_latest_plugins_are_also_read_from_a_plain_list(): void
    {
        Http::fake(['*' => Http::response(['data' => [['identifier' => 'acme_Notes', 'post_title' => 'Notes']], 'pagination' => []])]);

        $this->assertSame('Notes', $this->service()->getLatestPluginUpdates(1)['acme_notes']->name);
    }

    public function test_a_plugin_the_marketplace_does_not_know_is_not_an_outage(): void
    {
        Http::fake(['*' => Http::response(['error' => 'unknown'], 400)]);

        $this->assertFalse($this->service()->getMarketplacePlugin('acme_nothing'));
    }

    public function test_installing_and_updating_say_it_without_technical_text(): void
    {
        Http::fake(['*' => fn () => throw new ConnectionException('cURL error 7: Failed to connect')]);

        $installed = new InstalledPlugin;
        $installed->id = 3;
        $installed->name = 'acme/notes';
        $installed->foldername = 'Notes';
        $installed->format = 'phar';
        $installed->version = '1.0.0';
        $installed->license = 'key-123';
        $service = $this->service(['pluginRepository' => $this->makeEmpty(PluginRepository::class, ['getAllPlugins' => fn () => [$installed], 'getPlugin' => fn () => $installed])]);

        $plugin = new MarketplacePlugin;
        $plugin->identifier = 'acme_planner';
        $plugin->license = 'key-123';

        foreach ([fn () => $service->installMarketplacePlugin($plugin, '1.0.0'), fn () => $service->updatePlugin(3)] as $action) {
            try {
                $action();
                $this->fail('Must fail without the marketplace');
            } catch (\Exception $e) {
                $this->assertSame(__('notification.marketplace_unreachable'), $e->getMessage());
            }
        }
    }

    public function test_the_page_gets_the_message_in_place_of_the_loading_boxes(): void
    {
        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }
        $plugins = $this->createMock(CorePlugins::class);
        $plugins->method('getEnabledPluginPaths')->willReturn([]);
        app()->instance(CorePlugins::class, $plugins);
        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('currentUserCan')->willReturn(true);
        app()->instance(PermissionService::class, $permissions);

        $controller = (new \ReflectionClass(Marketplaceplugins::class))->newInstanceWithoutConstructor();
        $controller->tpl = $this->make(Template::class, ['displayPartial' => fn (string $view) => new Response(view($view)->render())]);
        (new \ReflectionProperty($controller, 'incomingRequest'))->setValue($controller, IncomingRequest::create('/hx/plugins/marketplaceplugins/getlist'));
        $controller->init($this->make(Plugins::class, [
            'getMarketplacePlugins' => fn () => throw new MarketplaceUnreachableException,
            'getLatestPluginUpdates' => fn () => throw new MarketplaceUnreachableException,
        ]));

        foreach (['getlist', 'getLatest'] as $action) {
            $response = $controller->callAction($action, []);

            $this->assertSame(200, $response->getStatusCode());
            $this->assertStringContainsString(e(__('notification.marketplace_unreachable')), $response->getContent());
        }
    }
}

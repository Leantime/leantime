<?php

namespace Unit\app\Domain\Plugins\Services;

use Codeception\Test\Feature\Stub;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Configuration\AppSettings;
use Leantime\Core\Configuration\Environment;
use Leantime\Core\Events\EventDispatcher;
use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\Plugins\PluginCompatibility;
use Leantime\Core\Plugins\Plugins as CorePlugins;
use Leantime\Core\UI\Template;
use Leantime\Domain\Notifications\Services\Notifications;
use Leantime\Domain\Plugins\Exceptions\MarketplaceUnreachableException;
use Leantime\Domain\Plugins\Hxcontrollers\Details;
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
final class MarketplaceUnreachableTest extends TestCase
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
            'config' => $this->make(Environment::class, ['plugins' => '']),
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
            'no connection' => [fn (): never => throw new ConnectionException('cURL error 7: Failed to connect')],
            'server error' => [fn () => Http::response('<h1>Error</h1>', 502)],
            'too busy' => [fn () => Http::response(['error' => 'slow down'], 429)],
            'a company firewall that blocks it' => [fn () => Http::response('<html>Blocked by your organization</html>', 403, ['Content-Type' => 'text/html'])],
            'a proxy that answers in its own JSON' => [fn () => Http::response(['message' => 'Forbidden'], 403)],
            'somebody else\'s JSON' => [fn () => Http::response(['status' => 'blocked'])],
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
            fn (): array => $this->service()->getMarketplacePlugins(1),
            fn (): array => $this->service()->getLatestPluginUpdates(1),
            fn (): MarketplacePlugin|false => $this->service()->getMarketplacePlugin('acme_notes'),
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
        foreach ([['categories' => []], ['data' => []]] as $answer) {
            Http::swap(new Factory);
            Http::fake(['*' => Http::response($answer)]);

            $this->assertSame([], $this->service()->getMarketplacePlugins(1));
            $this->assertSame([], $this->service()->getLatestPluginUpdates(1));
        }
    }

    public function test_plugins_are_also_read_from_a_plain_list(): void
    {
        Http::fake(['*' => Http::response(['data' => [['identifier' => 'acme_Notes', 'post_title' => 'Notes']], 'pagination' => []])]);

        $this->assertSame('Notes', $this->service()->getLatestPluginUpdates(1)['acme_notes']->name);

        // Not under "plugins": the page doesn't show that category.
        $this->assertSame(['all'], array_keys($this->service()->getMarketplacePlugins(1)));
    }

    public function test_a_plugin_the_marketplace_does_not_know_is_not_an_outage(): void
    {
        Http::fake(['*' => Http::response(['error' => 'unknown'], 400)]);

        $this->assertFalse($this->service()->getMarketplacePlugin('acme_nothing'));
    }

    public function test_installing_and_updating_say_it_without_technical_text(): void
    {
        Http::fake(['*' => fn (): never => throw new ConnectionException('cURL error 7: Failed to connect')]);

        $service = $this->serviceWithNotesInstalled();

        $plugin = new MarketplacePlugin;
        $plugin->identifier = 'acme_planner';
        $plugin->license = 'key-123';

        foreach ([fn () => $service->installMarketplacePlugin($plugin, '1.0.0'), fn (): bool => $service->updatePlugin(3)] as $action) {
            try {
                $action();
                $this->fail('Must fail without the marketplace');
            } catch (\Exception $e) {
                $this->assertSame(__('notification.marketplace_unreachable'), $e->getMessage());
            }
        }
    }

    /** The marketplace lists an update, but the download of it answers something else. */
    public function test_an_update_says_what_the_download_answered(): void
    {
        foreach ([
            [Http::response('<h1>Bad gateway</h1>', 502), __('notification.marketplace_unreachable')],
            [Http::response('{}', 503), __('notification.marketplace_unreachable')],
            [Http::response('<html>Blocked by your organization</html>', 403), __('notification.marketplace_unreachable')],
            [Http::response(['message' => 'Forbidden'], 403), __('notification.marketplace_unreachable')],
            [Http::response(['status' => 'blocked']), __('notification.marketplace_unreachable')],
            [Http::response('Blocked by your organization', 200, ['Content-Type' => 'text/plain']), __('notification.marketplace_unreachable')],
            [Http::response(['error' => 'This bundle license does not include this plugin.'], 403), 'This bundle license does not include this plugin.'],
            [Http::response(['error' => 'Too many download requests from this server.'], 429), 'Too many download requests from this server.'],
            [Http::response('<h1>Down for maintenance</h1>', 200, ['Content-Type' => 'text/html']), __('notification.marketplace_unreachable')],
            [Http::response(['error' => 'Your updates plan has ended.'], 500), 'Your updates plan has ended.'],
        ] as [$download, $message]) {
            Http::swap(new Factory);
            Http::fake([
                '*/ltmp-api/details/*' => Http::response(['compatibility' => [['version_number' => '1.1.0', 'supported_version_from' => '3.0', 'supported_version_to' => 'latest']]]),
                '*/ltmp-api/download/*' => $download,
                '*' => Http::response(null, 204),
            ]);

            try {
                $this->serviceWithNotesInstalled()->updatePlugin(3);
                $this->fail('Must fail without a package');
            } catch (\RuntimeException $e) {
                $this->assertSame($message, $e->getMessage());
            }
        }
    }

    /** The daily automatic update tells the administrators why it failed, not the raw response. */
    public function test_the_daily_update_notification_says_why_in_plain_words(): void
    {
        Http::fake([
            '*/ltmp-api/latest*' => Http::response(['plugins' => ['acme_notes' => [['version_number' => '1.1.0', 'supported_version_from' => '3.0', 'supported_version_to' => 'latest']]]]),
            '*/ltmp-api/download/*' => Http::response('<html>Blocked by your organization</html>', 403, ['Content-Type' => 'text/html']),
            '*' => Http::response(null, 204),
        ]);

        $notified = [];
        app()->instance(UsersService::class, $this->makeEmpty(UsersService::class, ['getNumberOfUsers' => 3, 'getAll' => [['id' => 1, 'role' => '50']]]));
        app()->instance(Notifications::class, $this->makeEmpty(Notifications::class, ['addNotifications' => function (array $notifications) use (&$notified): void {
            $notified = [...$notified, ...array_column($notifications, 'message')];
        }]));

        $result = $this->serviceWithNotesInstalled([
            'settingsService' => $this->makeEmpty(SettingsService::class, [
                'getCompanyId' => 'instance-1',
                // Automatic updates are on, and the new version was announced before.
                'getSetting' => fn (string $key, mixed $default = false) => match ($key) {
                    'plugins.autoUpdate' => '1',
                    'plugins.updateNotified.Notes' => '1.1.0',
                    default => $default,
                },
            ]),
        ])->runScheduledUpdates();

        $this->assertSame(['Notes' => __('notification.marketplace_unreachable')], $result['failed']);
        $this->assertSame([sprintf(__('notification.plugin_auto_update_failed'), 'acme/notes', '1.1.0', __('notification.marketplace_unreachable'))], $notified);
    }

    /** @param  array<string, mixed>  $overrides */
    private function serviceWithNotesInstalled(array $overrides = []): Plugins
    {
        $directory = sys_get_temp_dir().'/leantime-unreachable/';
        @mkdir($directory.'Notes', 0777, true);
        $this->beforeApplicationDestroyed(function () use ($directory): void {
            @rmdir($directory.'Notes');
            @rmdir($directory);
        });

        $installed = new InstalledPlugin;
        $installed->id = 3;
        $installed->name = 'acme/notes';
        $installed->foldername = 'Notes';
        $installed->format = 'phar';
        $installed->version = '1.0.0';
        $installed->license = 'key-123';

        return $this->service($overrides + [
            'pluginDirectory' => $directory,
            'pluginRepository' => $this->makeEmpty(PluginRepository::class, ['getAllPlugins' => fn (): array => [$installed], 'getPlugin' => fn (): InstalledPlugin => $installed]),
        ]);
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
        $assigned = [];
        $controller->tpl = $this->make(Template::class, [
            'assign' => function (string $name, mixed $value) use (&$assigned): void {
                $assigned[$name] = $value;
            },
            'displayPartial' => function (string $view) use (&$assigned) {
                return new Response(view($view, $assigned)->render());
            },
            // What the help link listener answers for this problem.
            'dispatchTplFilter' => fn (string $hook, mixed $payload, array $params = []) => $hook === 'problemHelp' ? '<a href="#help">'.$params['problem'].'</a>' : $payload,
        ]);
        view()->share('tpl', $controller->tpl);
        (new \ReflectionProperty($controller, 'incomingRequest'))->setValue($controller, IncomingRequest::create('/hx/plugins/marketplaceplugins/getlist'));
        $controller->init($this->make(Plugins::class, [
            'config' => $this->make(Environment::class, ['plugins' => '']),
            'getMarketplacePlugins' => fn (): never => throw new MarketplaceUnreachableException,
            'getLatestPluginUpdates' => fn (): never => throw new MarketplaceUnreachableException,
        ]));

        foreach (['getlist', 'getLatest'] as $action) {
            $response = $controller->callAction($action, []);

            $this->assertSame(200, $response->getStatusCode());
            $this->assertStringContainsString(e(__('notification.marketplace_unreachable')), $response->getContent());
            $this->assertStringContainsString('hx-get="'.BASE_URL.'/hx/plugins/marketplaceplugins/'.$action.'"', $response->getContent());
            $this->assertSame(1, substr_count($response->getContent(), '<a href="#help">marketplace-unreachable</a>'));
        }
    }

    public function test_an_install_error_gets_the_help_link_only_when_the_marketplace_is_unreachable(): void
    {
        EventDispatcher::add_filter_listener(
            'leantime.domain.plugins.hxcontrollers.details.withHelp.problemHelp',
            fn (string $help, array $params): string => $help.'[help: '.$params['problem'].']'
        );

        foreach ([
            [new MarketplaceUnreachableException, true],
            [new \RuntimeException('This plugin is already being installed.'), false],
        ] as [$exception, $getsHelp]) {
            $assigned = [];
            $controller = (new \ReflectionClass(Details::class))->newInstanceWithoutConstructor();
            $controller->tpl = $this->make(Template::class, ['assign' => function (string $name, mixed $value) use (&$assigned): void {
                $assigned[$name] = $value;
            }]);
            (new \ReflectionProperty($controller, 'incomingRequest'))->setValue($controller, IncomingRequest::create('/hx/plugins/details/install', 'POST', [
                'plugin' => ['identifier' => 'acme_notes', 'version' => '1.0.0', 'license' => 'typed-key'],
            ]));
            // The repository and address are for what other changes to this dialog read.
            $controller->init($this->service([
                'installMarketplacePlugin' => fn (): never => throw $exception,
                'pluginRepository' => $this->makeEmpty(PluginRepository::class, ['getAllPlugins' => []]),
            ]));

            $controller->install();

            // Other listeners can add to it as well.
            $this->assertStringStartsWith($exception->getMessage(), $assigned['formError']);
            $getsHelp
                ? $this->assertStringContainsString('[help: marketplace-unreachable]', $assigned['formError'])
                : $this->assertSame($exception->getMessage(), $assigned['formError']);
        }
    }
}

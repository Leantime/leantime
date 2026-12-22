<?php

namespace Unit\app\Domain\Plugins\Hxcontrollers;

use Codeception\Test\Feature\Stub;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\Plugins\Plugins as CorePlugins;
use Leantime\Core\UI\Template;
use Leantime\Domain\Plugins\Hxcontrollers\Details;
use Leantime\Domain\Plugins\Models\InstalledPlugin;
use Leantime\Domain\Plugins\Models\MarketplacePlugin;
use Leantime\Domain\Plugins\Repositories\Plugins as PluginRepository;
use Leantime\Domain\Plugins\Services\Plugins;
use Unit\TestCase;

/**
 * Installing from the plugin details dialog: an empty license key is refused before the marketplace
 * is asked, unless the plugin is already installed with a key.
 */
class DetailsTest extends TestCase
{
    use Stub;

    /** @var array<string, mixed> what the controller handed the template */
    private array $assigned = [];

    /** @var array<int, string|null> the license key of each install that went ahead */
    private array $installs = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assigned = [];
        $this->installs = [];

        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }

        // The view factory discovers plugin composer paths and can() checks the permission
        // engine; both hit the database, which unit tests do not have.
        $plugins = $this->createMock(CorePlugins::class);
        $plugins->method('getEnabledPluginPaths')->willReturn([]);
        app()->instance(CorePlugins::class, $plugins);

        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('currentUserCan')->willReturn(true);
        app()->instance(PermissionService::class, $permissions);
    }

    private function service(?string $storedLicense): Plugins
    {
        $installed = [];
        if ($storedLicense !== null) {
            $plugin = new InstalledPlugin;
            $plugin->id = 3;
            $plugin->name = 'leantime/notes';
            $plugin->foldername = 'Notes';
            $plugin->format = 'phar';
            $plugin->license = $storedLicense;
            $installed[] = $plugin;
        }

        return $this->make(Plugins::class, [
            'pluginRepository' => $this->makeEmpty(PluginRepository::class, ['getAllPlugins' => fn () => $installed]),
            'installMarketplacePlugin' => function (MarketplacePlugin $plugin) {
                $this->installs[] = $plugin->license;
            },
            'isEnabled' => false,
            'marketplaceUrl' => 'https://store.example',
        ]);
    }

    private function install(string $license, ?string $storedLicense = null): void
    {
        $controller = (new \ReflectionClass(Details::class))->newInstanceWithoutConstructor();
        $controller->tpl = $this->make(Template::class, ['assign' => function ($name, $value) {
            $this->assigned[$name] = $value;
        }]);
        (new \ReflectionProperty($controller, 'incomingRequest'))->setValue($controller, IncomingRequest::create('/hx/plugins/details/install', 'POST', [
            'plugin' => ['identifier' => 'leantime_notes', 'version' => '1.5.2', 'license' => $license],
        ]));
        $controller->init($this->service($storedLicense));

        $this->assertSame('plugin-installation', $controller->install());
    }

    public function test_an_empty_key_is_refused_without_asking_the_marketplace(): void
    {
        foreach (['', '   '] as $license) {
            $this->install($license);

            $this->assertSame([], $this->installs);
            $this->assertSame(__('notification.plugin_license_key_required'), $this->assigned['formError']);
        }
    }

    public function test_an_installed_plugin_with_a_stored_key_can_be_updated_with_an_empty_box(): void
    {
        $this->install('', storedLicense: 'stored-key');

        $this->assertCount(1, $this->installs);
        $this->assertArrayNotHasKey('formError', $this->assigned);
    }

    public function test_an_installed_plugin_without_a_stored_key_still_needs_one(): void
    {
        $this->install('', storedLicense: '');

        $this->assertSame([], $this->installs);
        $this->assertArrayHasKey('formError', $this->assigned);
    }

    public function test_a_typed_key_goes_to_the_marketplace(): void
    {
        $this->install('typed-key');

        $this->assertSame(['typed-key'], $this->installs);
        $this->assertArrayNotHasKey('formError', $this->assigned);
    }

    public function test_the_key_box_is_required_only_when_no_key_is_stored(): void
    {
        $this->assertTrue($this->keyBox(licenseKeyStored: false)->hasAttribute('required'));
        $this->assertSame(__('notification.plugin_license_key_required'), $this->keyBox(licenseKeyStored: false)->getAttribute('data-required-text'));
        $this->assertFalse($this->keyBox(licenseKeyStored: true)->hasAttribute('required'));
    }

    public function test_it_says_where_to_find_the_key_with_a_link_to_the_configured_marketplace(): void
    {
        $this->install('');
        $url = $this->assigned['licenseKeysUrl'];
        $this->assertSame('https://store.example/my-account/my-license-keys/', $url);

        $link = $this->dialog(licenseKeyStored: false)->query('//a[@href="'.$url.'"]')->item(0);
        $this->assertNotNull($link);
        $this->assertSame('_blank', $link->getAttribute('target'));

        $this->assertNull($this->dialog(licenseKeyStored: true)->query('//a[@href="'.$url.'"]')->item(0));
    }

    private function keyBox(bool $licenseKeyStored): \DOMElement
    {
        return $this->dialog($licenseKeyStored)->query('//input[@type="text" and @name="plugin[license]"]')->item(0);
    }

    private function dialog(bool $licenseKeyStored): \DOMXPath
    {
        $plugin = new MarketplacePlugin;
        $plugin->identifier = 'leantime_notes';
        $plugin->marketplaceId = '12';

        $html = view('plugins::plugindetails', [
            'layout' => 'global::layouts.blank', 'plugin' => $plugin, 'isBundle' => false, 'licenseKeyStored' => $licenseKeyStored,
            'licenseKeysUrl' => 'https://store.example/my-account/my-license-keys/',
        ])->fragment('plugin-installation');

        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html);

        return new \DOMXPath($dom);
    }
}

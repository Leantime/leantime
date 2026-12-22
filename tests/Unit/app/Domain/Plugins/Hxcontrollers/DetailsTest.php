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
 * The license key in the plugin details dialog: required unless one is stored, with a line about
 * where to find it, kept in the browser after an error and never sent back by the server.
 */
class DetailsTest extends TestCase
{
    use Stub;

    /** @var array<string, mixed> what the controller handed the template */
    private array $assigned = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assigned = [];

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

    /** Runs the install with a marketplace that refuses it; returns what the dialog then shows. */
    private function refusedInstall(string $license, string $message, ?string $storedLicense = null): \DOMXPath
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

        $controller = (new \ReflectionClass(Details::class))->newInstanceWithoutConstructor();
        $controller->tpl = $this->make(Template::class, ['assign' => function ($name, $value) {
            $this->assigned[$name] = $value;
        }]);
        (new \ReflectionProperty($controller, 'incomingRequest'))->setValue($controller, IncomingRequest::create('/hx/plugins/details/install', 'POST', [
            'plugin' => ['identifier' => 'leantime_notes', 'marketplaceId' => '12', 'version' => '1.5.2', 'license' => $license],
        ]));
        $controller->init($this->make(Plugins::class, [
            'pluginRepository' => $this->makeEmpty(PluginRepository::class, ['getAllPlugins' => fn () => $installed]),
            'installMarketplacePlugin' => fn () => throw new \RuntimeException($message),
            'marketplaceUrl' => 'https://store.example',
        ]));

        $this->assertSame('plugin-installation', $controller->install());

        return $this->dialog($this->assigned);
    }

    public function test_after_an_error_the_message_shows_and_the_typed_key_is_not_sent_back(): void
    {
        $dialog = $this->refusedInstall('typed-key', 'We could not find this license key.');

        $this->assertSame('We could not find this license key.', $this->assigned['formError']);
        $this->assertStringContainsString('We could not find this license key.', $dialog->document->textContent);
        $this->assertStringNotContainsString('typed-key', $dialog->document->saveHTML());

        // One box for the key, which htmx keeps as it is in the page.
        $boxes = $dialog->query('//input[@name="plugin[license]"]');
        $this->assertSame(1, $boxes->length);
        $this->assertTrue($boxes->item(0)->hasAttribute('hx-preserve'));
        $this->assertNotSame('', $boxes->item(0)->getAttribute('id'));
    }

    public function test_a_stored_key_makes_the_box_optional_after_an_error_too(): void
    {
        $this->refusedInstall('', 'Busy', storedLicense: 'stored-key');
        $this->assertTrue($this->assigned['licenseKeyStored']);

        $this->refusedInstall('', 'Busy', storedLicense: '');
        $this->assertFalse($this->assigned['licenseKeyStored']);
    }

    public function test_the_key_box_is_required_only_when_no_key_is_stored(): void
    {
        $this->assertTrue($this->keyBox(licenseKeyStored: false)->hasAttribute('required'));
        $this->assertSame(__('notification.plugin_license_key_required'), $this->keyBox(licenseKeyStored: false)->getAttribute('data-required-text'));
        $this->assertFalse($this->keyBox(licenseKeyStored: true)->hasAttribute('required'));
    }

    public function test_it_says_where_to_find_the_key_with_a_link_to_the_configured_marketplace(): void
    {
        $this->refusedInstall('', 'Enter the key');
        $url = $this->assigned['licenseKeysUrl'];
        $this->assertSame('https://store.example/my-account/my-license-keys/', $url);

        $link = $this->dialog(['licenseKeyStored' => false])->query('//a[@href="'.$url.'"]')->item(0);
        $this->assertNotNull($link);
        $this->assertSame('_blank', $link->getAttribute('target'));

        $this->assertNull($this->dialog(['licenseKeyStored' => true])->query('//a[@href="'.$url.'"]')->item(0));
    }

    private function keyBox(bool $licenseKeyStored): \DOMElement
    {
        return $this->dialog(['licenseKeyStored' => $licenseKeyStored])->query('//input[@name="plugin[license]"]')->item(0);
    }

    /** @param  array<string, mixed>  $data  What the controller hands the template. */
    private function dialog(array $data): \DOMXPath
    {
        $plugin = new MarketplacePlugin;
        $plugin->identifier = 'leantime_notes';
        $plugin->marketplaceId = '12';

        $html = view('plugins::plugindetails', $data + [
            'layout' => 'global::layouts.blank', 'plugin' => $plugin, 'isBundle' => false,
            'licenseKeysUrl' => 'https://store.example/my-account/my-license-keys/',
        ])->fragment('plugin-installation');

        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html);

        return new \DOMXPath($dom);
    }
}

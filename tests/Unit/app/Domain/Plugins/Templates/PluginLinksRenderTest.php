<?php

namespace Unit\app\Domain\Plugins\Templates;

use Codeception\Test\Feature\Stub;
use Illuminate\Support\Facades\Http;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Configuration\AppSettings;
use Leantime\Core\Plugins\Plugins as CorePlugins;
use Leantime\Domain\Plugins\Models\InstalledPlugin;
use Leantime\Domain\Plugins\Models\MarketplacePlugin;
use Leantime\Domain\Plugins\Services\Plugins;
use Unit\TestCase;

/**
 * The details window opens whatever form the marketplace sends the tags in, and the vendor and tag
 * links start with the base URL, so they work when Leantime runs in a subfolder.
 */
class PluginLinksRenderTest extends TestCase
{
    use Stub;

    protected function setUp(): void
    {
        parent::setUp();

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

    public function test_the_details_window_opens_with_either_form_of_tags(): void
    {
        Http::fake(['*' => Http::response([
            'name' => 'Notes',
            'vendor' => ['id' => 1, 'name' => 'Acme'],
            'tags' => ['new', ['name' => 'Office', 'slug' => 'office'], ['slug' => 'no-name'], 5],
        ])]);
        $plugin = $this->make(Plugins::class, ['marketplaceUrl' => 'https://marketplace.test', 'appSettings' => new AppSettings])->getMarketplacePlugin('acme_notes');

        $this->assertSame([['name' => 'New', 'slug' => 'new'], ['name' => 'Office', 'slug' => 'office']], $plugin->tags);

        $html = view('plugins::plugindetails', ['layout' => 'global::layouts.blank', 'plugin' => $plugin, 'isBundle' => false])->render();

        foreach (['vendor_id=1', 'tag=new', 'tag=office'] as $query) {
            $this->assertStringContainsString('href="'.BASE_URL.'/plugins/marketplace?'.$query.'"', $html);
        }
    }

    public function test_the_vendor_link_on_a_card_starts_with_the_base_url(): void
    {
        foreach ([new InstalledPlugin, new MarketplacePlugin] as $plugin) {
            $plugin->vendorId = 1;
            $plugin->vendorDisplayName = 'Acme';

            $this->assertSame(BASE_URL.'/plugins/marketplace?vendor_id=1', $plugin->getMetadataLinks()[0]['link']);
        }
    }
}

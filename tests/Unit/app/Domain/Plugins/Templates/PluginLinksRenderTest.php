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
 * The marketplace sends tags in two forms, and the vendor link on a card starts with the base URL, so
 * it works when Leantime runs in a subfolder.
 */
final class PluginLinksRenderTest extends TestCase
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

    public function test_either_form_of_tags_is_understood(): void
    {
        Http::fake(['*' => Http::response([
            'name' => 'Notes',
            'vendor' => ['id' => 1, 'name' => 'Acme'],
            'tags' => ['new', ['name' => 'Office', 'slug' => 'office'], ['slug' => 'no-name'], 5],
        ])]);
        $plugin = $this->make(Plugins::class, ['marketplaceUrl' => 'https://marketplace.test', 'appSettings' => new AppSettings])->getMarketplacePlugin('acme_notes');

        $this->assertSame([['name' => 'New', 'slug' => 'new'], ['name' => 'Office', 'slug' => 'office']], $plugin->tags);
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

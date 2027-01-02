<?php

namespace Unit\app\Domain\Plugins\Services;

use Codeception\Test\Feature\Stub;
use Illuminate\Support\Facades\Cache;
use Leantime\Domain\Plugins\Models\InstalledPlugin;
use Leantime\Domain\Plugins\Models\MarketplacePlugin;
use Leantime\Domain\Plugins\Services\Plugins;
use Unit\TestCase;

/**
 * The plugin page shows the names people know plugins by, not package names, and gives the
 * "unzip it" tip only when something in the plugin folder can't be read.
 */
final class PluginDisplayNamesTest extends TestCase
{
    use Stub;

    private string $pluginFolder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pluginFolder = sys_get_temp_dir().'/leantime-plugins-'.bin2hex(random_bytes(6)).'/';
        mkdir($this->pluginFolder);
        Cache::store('installation')->forget('plugins.marketplacePluginsFlat');
    }

    protected function tearDown(): void
    {
        Cache::store('installation')->forget('plugins.marketplacePluginsFlat');
        exec('rm -rf '.escapeshellarg($this->pluginFolder));
        parent::tearDown();
    }

    private function service(): Plugins
    {
        return $this->make(Plugins::class, ['pluginDirectory' => $this->pluginFolder]);
    }

    private function plugin(string $name, string $folder): InstalledPlugin
    {
        $plugin = new InstalledPlugin;
        $plugin->name = $name;
        $plugin->foldername = $folder;

        return $plugin;
    }

    private function listing(string $identifier, string $name): void
    {
        $listing = new MarketplacePlugin;
        $listing->identifier = $identifier;
        $listing->name = $name;
        $listing->excerpt = 'About '.$name;

        Cache::store('installation')->set('plugins.marketplacePluginsFlat', [strtolower($identifier) => $listing]);
    }

    private function composer(string $folder, array $composer): void
    {
        mkdir($this->pluginFolder.$folder);
        file_put_contents($this->pluginFolder.$folder.'/composer.json', json_encode($composer));
    }

    private function shownName(string $name, string $folder): string
    {
        return $this->service()->withDisplayNames([$this->plugin($name, $folder)])[0]->name;
    }

    public function test_the_marketplace_name_is_found_by_the_package_name(): void
    {
        $this->listing('acme_noteTaker', 'Note Taker Pro');

        $this->assertSame('Note Taker Pro', $this->shownName('acme/noteTaker', 'NoteTaker'));
    }

    public function test_the_marketplace_name_is_found_by_the_product_id_when_the_package_is_spelled_differently(): void
    {
        $this->listing('acme_noteTaker', 'Note Taker Pro');
        $this->composer('NoteTaker', ['extra' => ['marketplace' => ['softwareProductId' => 'acme_noteTaker']]]);

        $plugin = $this->service()->withDisplayNames([$this->plugin('acme/note-taker', 'NoteTaker')])[0];

        $this->assertSame('Note Taker Pro', $plugin->name);
        $this->assertSame('About Note Taker Pro', $plugin->description);
    }

    public function test_an_installed_plugin_is_found_with_and_without_a_listing(): void
    {
        $folderOf = fn (string $identifier): ?string => $this->make(Plugins::class, [
            'pluginDirectory' => $this->pluginFolder,
            'getAllPlugins' => fn (): array => [$this->plugin('acme/note-taker', 'NoteTaker')],
        ])->installedFolder($identifier);

        $this->assertSame('NoteTaker', $folderOf('acme_note-taker'));
        $this->assertNull($folderOf('acme_noteTaker'));
        $this->assertNull($folderOf('leantime_noteTaker'));

        $this->composer('NoteTaker', ['extra' => ['marketplace' => ['softwareProductId' => 'acme_noteTaker']]]);
        $this->assertSame('NoteTaker', $folderOf('acme_noteTaker'), 'also when the marketplace list is not there');
        $this->listing('acme_noteTaker', 'Note Taker Pro');
        $this->assertSame('NoteTaker', $folderOf('acme_noteTaker'));
    }

    public function test_a_plugin_without_a_listing_gets_a_readable_name(): void
    {
        $this->assertSame('Note Taker', $this->shownName('acme/note-taker', 'NoteTaker'));
        $this->assertSame('Note Taker', $this->shownName('acme/noteTaker', 'NoteTaker'));
        $this->assertSame('Notes', $this->shownName('acme/notes', 'Notes'));
    }

    public function test_a_name_that_is_already_readable_stays(): void
    {
        $this->assertSame('Note Taker 2-in-1', $this->shownName('Note Taker 2-in-1', 'NoteTaker'));
    }

    public function test_only_what_is_not_a_readable_plugin_gets_the_tip(): void
    {
        foreach (['Notes', 'Notes.v2', 'Broken', '.git', '__MACOSX'] as $folder) {
            mkdir($this->pluginFolder.$folder);
        }
        foreach (['Notes.zip', 'Planner.zip', 'readme.txt', '.gitkeep'] as $file) {
            touch($this->pluginFolder.$file);
        }

        $this->assertSame(['Broken', 'Notes.v2', 'Planner.zip'], $this->service()->unreadablePluginFolders([$this->plugin('acme/notes', 'Notes')]));
    }
}

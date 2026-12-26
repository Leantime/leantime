<?php

namespace Unit\app\Domain\Plugins\Models;

use Leantime\Domain\Plugins\Models\InstalledPlugin;
use Symfony\Component\Process\Process;
use Unit\TestCase;

/**
 * The Settings link shows for every plugin with a settings page, also when its files are inside
 * the .phar archive a marketplace plugin comes as.
 */
final class InstalledPluginSettingsPageTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/leantime-settings-'.bin2hex(random_bytes(6));
        mkdir($this->directory.'/Notes', 0777, true);
    }

    protected function tearDown(): void
    {
        foreach ([$this->directory.'/Notes/Notes.phar', $this->directory.'/Notes/Controllers/Settings.php'] as $file) {
            @unlink($file);
        }
        @rmdir($this->directory.'/Notes/Controllers');
        rmdir($this->directory.'/Notes');
        rmdir($this->directory);
        parent::tearDown();
    }

    private function hasSettingsPage(string $folder = 'Notes'): bool
    {
        $plugin = new InstalledPlugin;
        $plugin->foldername = $folder;

        return $plugin->hasSettingsPage($this->directory);
    }

    private function archive(string $file): void
    {
        // phar.readonly forbids building an archive in this process.
        (new Process([PHP_BINARY, '-d', 'phar.readonly=0', '-r', '(new Phar($argv[1]))->addFromString($argv[2], "<?php");', $this->directory.'/Notes/Notes.phar', $file]))->mustRun();
    }

    public function test_a_marketplace_plugin_with_a_settings_page(): void
    {
        $this->archive('Controllers/Settings.php');

        $this->assertTrue($this->hasSettingsPage());
    }

    public function test_a_marketplace_plugin_without_one(): void
    {
        $this->archive('Hxcontrollers/Settings.php');

        $this->assertFalse($this->hasSettingsPage());
    }

    public function test_a_plugin_added_by_hand(): void
    {
        $this->assertFalse($this->hasSettingsPage());

        mkdir($this->directory.'/Notes/Controllers');
        touch($this->directory.'/Notes/Controllers/Settings.php');

        $this->assertTrue($this->hasSettingsPage());
    }

    public function test_a_broken_archive_or_folder_name_has_no_settings_page(): void
    {
        file_put_contents($this->directory.'/Notes/Notes.phar', 'not an archive');

        $this->assertFalse($this->hasSettingsPage());
        $this->assertFalse($this->hasSettingsPage('../Notes'));
    }
}

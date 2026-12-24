<?php

namespace Unit\app\Domain\Plugins\Templates;

use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Plugins\Plugins;
use Leantime\Domain\Plugins\Models\InstalledPlugin;
use Unit\TestCase;

/**
 * Remove asks first. It can delete the plugin's data, and a marketplace plugin also loses its saved
 * license key, so each kind gets its own question. Neither may promise that the data stays.
 */
class PluginControlsRenderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }

        // The view factory discovers plugin composer paths and can() checks the permission
        // engine; both hit the database, which unit tests do not have.
        $plugins = $this->createMock(Plugins::class);
        $plugins->method('getEnabledPluginPaths')->willReturn([]);
        app()->instance(Plugins::class, $plugins);

        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('currentUserCan')->willReturn(true);
        app()->instance(PermissionService::class, $permissions);
    }

    private function link(string $action, bool $enabled, string $name = 'Notes', string $type = 'custom'): ?\DOMElement
    {
        $plugin = new InstalledPlugin;
        $plugin->id = 7;
        $plugin->name = $name;
        $plugin->enabled = $enabled;
        $plugin->type = $type;
        $plugin->foldername = 'Notes';

        $html = view('plugins::partials.installed.plugincontrols', ['plugin' => $plugin])->render();

        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html);

        return (new \DOMXPath($dom))->query('//a[@data-post-field="'.$action.'"]')->item(0);
    }

    public function test_remove_asks_first_and_names_the_plugin(): void
    {
        $question = $this->link('remove', enabled: false)->getAttribute('data-post-confirm');

        $this->assertSame(sprintf(__('text.plugin_remove_confirm'), 'Notes'), $question);
        $this->assertStringContainsString('Remove Notes?', $question);
        $this->assertStringContainsString('delete the data', $question);
        $this->assertStringNotContainsString('license key', $question);
    }

    public function test_a_marketplace_plugin_needs_its_license_key_again_and_is_not_promised_its_data(): void
    {
        $question = $this->link('remove', enabled: false, type: 'marketplace')->getAttribute('data-post-confirm');

        $this->assertStringContainsString('If you might want its data later, leave it off instead.', $question);
        $this->assertStringNotContainsString('data stays', $question);
        $this->assertStringContainsString('license key', $question);
    }

    public function test_a_plugin_name_cannot_break_out_of_the_question(): void
    {
        $link = $this->link('remove', enabled: false, name: '"onclick="alert(1)" 100% Notes &amp; <b>More</b>');
        $this->assertInstanceOf(\DOMElement::class, $link);

        $this->assertFalse($link->hasAttribute('onclick'));
        $this->assertStringContainsString('"onclick="alert(1)" 100% Notes & <b>More</b>?', $link->getAttribute('data-post-confirm'));
    }

    public function test_the_other_actions_still_run_right_away(): void
    {
        $this->assertFalse($this->link('enable', enabled: false)->hasAttribute('data-post-confirm'));
        $this->assertFalse($this->link('disable', enabled: true)->hasAttribute('data-post-confirm'));
        $this->assertNull($this->link('remove', enabled: true));
    }
}

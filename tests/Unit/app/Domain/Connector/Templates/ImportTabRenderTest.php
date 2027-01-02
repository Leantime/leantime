<?php

namespace Unit\app\Domain\Connector\Templates;

use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Plugins\Plugins;
use Leantime\Domain\Connector\Models\Provider;
use Unit\TestCase;

/**
 * The cards that plugins add to the Import tab.
 */
final class ImportTabRenderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Rendering a view asks both, and unit tests have no database.
        $plugins = $this->createMock(Plugins::class);
        $plugins->method('getEnabledPluginPaths')->willReturn([]);
        app()->instance(Plugins::class, $plugins);
        app()->instance(PermissionService::class, $this->createMock(PermissionService::class));
    }

    /** @param  array{url: string, text: string}|null  $button */
    private function tab(?array $button): string
    {
        $provider = new Provider;
        $provider->id = 'some_tool';
        $provider->name = 'Some <tool>';
        $provider->image = 'dist/images/logo.svg';
        $provider->description = 'Text';
        if ($button !== null) {
            $provider->button = $button;
        }

        return view('connector::partials.import', ['tools' => [], 'providers' => ['some_tool' => $provider], 'showFullImport' => false])->render();
    }

    public function test_a_plugin_without_a_button_gets_the_usual_one(): void
    {
        $html = $this->tab(null);

        $this->assertStringContainsString(e('Some <tool>'), $html);
        $this->assertStringContainsString('/connector/integration?provider=some_tool', $html);
    }

    public function test_a_plugin_can_bring_its_own_button(): void
    {
        $html = $this->tab(['url' => 'https://example.test/start', 'text' => 'Connect']);

        $this->assertStringContainsString('https://example.test/start', $html);
        $this->assertStringNotContainsString('/connector/integration?provider=some_tool', $html);
    }

    public function test_each_tool_opens_the_upload_page_with_its_steps(): void
    {
        $html = view('connector::partials.import', ['tools' => ['jira' => ['name' => 'Jira', 'steps' => ['Export.'], 'along' => '']], 'providers' => [], 'showFullImport' => false])->render();

        $this->assertMatchesRegularExpression('~<a[^>]+/csvImport/upload\?from=jira"[^>]*>\s*Jira~', $html);
    }
}

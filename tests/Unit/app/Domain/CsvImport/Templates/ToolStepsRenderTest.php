<?php

namespace Unit\app\Domain\CsvImport\Templates;

use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Language;
use Leantime\Core\Plugins\Plugins;
use Leantime\Domain\CsvImport\Services\Presets;
use Unit\TestCase;

/**
 * The steps to export from a tool, next to the upload.
 */
final class ToolStepsRenderTest extends TestCase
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

    public function test_every_tool_has_numbered_steps_and_a_link_to_its_guide(): void
    {
        $tools = (new Presets)->tools(app()->make(Language::class));
        $this->assertArrayHasKey('jira', $tools);

        foreach ($tools as $slug => $tool) {
            $html = view('csvimport::partials.toolSteps', ['tool' => $tool, 'slug' => $slug])->render();

            $this->assertGreaterThan(1, substr_count($html, '<li>'), $tool['name'].' has more than one step');
            $this->assertStringNotContainsString('|', strip_tags($html), $tool['name']);
            $this->assertStringContainsString('#from-'.$slug.'"', $html);
        }
    }

    public function test_what_comes_along_is_left_out_when_there_is_no_text_for_it(): void
    {
        $html = view('csvimport::partials.toolSteps', ['tool' => ['name' => 'Acme', 'steps' => ['Export.'], 'along' => ''], 'slug' => 'acme'])->render();

        $this->assertStringNotContainsString('lt-import-hint', $html);
    }
}

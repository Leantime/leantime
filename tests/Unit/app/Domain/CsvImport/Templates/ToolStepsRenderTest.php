<?php

namespace Unit\app\Domain\CsvImport\Templates;

use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Language;
use Leantime\Core\Plugins\Plugins;
use Leantime\Core\UI\Template;
use Leantime\Domain\CsvImport\Services\CsvImport;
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

    /** The upload page without the menus around it, opened with ?from= as the controller reads it. */
    private function upload(string $fromTool): string
    {
        $layouts = sys_get_temp_dir().'/leantime-test-layout';
        @mkdir($layouts);
        file_put_contents($layouts.'/only.blade.php', "@yield('content')");
        view()->addNamespace('testlayout', $layouts);
        view()->share('tpl', $this->createMock(Template::class));

        return view('csvimport::upload', [
            'layout' => 'testlayout::only',
            'provider' => app()->make(CsvImport::class),
            'tools' => (new Presets)->tools(app()->make(Language::class)),
            'fromTool' => $fromTool,
        ])->render();
    }

    public function test_the_page_names_the_picked_tool_and_shows_only_its_steps(): void
    {
        $html = $this->upload('jira');

        $this->assertStringContainsString(sprintf(__('headlines.import_upload_add_from'), 'Jira'), $html);
        $this->assertStringContainsString('#from-jira"', $html);
        $this->assertStringNotContainsString('#from-asana"', $html);
        $this->assertStringContainsString(__('links.import_other_tools'), $html);
        $this->assertStringNotContainsString('.json)', $html);
    }

    public function test_trello_also_takes_its_board_file(): void
    {
        $this->assertStringContainsString(__('text.import_file_types'), $this->upload('trello'));
    }

    public function test_without_a_picked_tool_the_page_lists_them_all(): void
    {
        $html = $this->upload('');

        $this->assertStringContainsString(__('headlines.import_where_file'), $html);
        $this->assertStringContainsString('#from-jira"', $html);
        $this->assertStringContainsString('#from-asana"', $html);
    }
}

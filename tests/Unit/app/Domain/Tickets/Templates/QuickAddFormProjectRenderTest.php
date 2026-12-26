<?php

namespace Unit\app\Domain\Tickets\Templates;

use Illuminate\Contracts\Auth\Access\Gate;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Plugins\Plugins;
use Unit\TestCase;

/**
 * The board's quick add form carries the board's project, so the save goes to that project even
 * when another tab switches projects before the form is sent.
 */
final class QuickAddFormProjectRenderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }
        $plugins = $this->createMock(Plugins::class);
        $plugins->method('getEnabledPluginPaths')->willReturn([]);
        app()->instance(Plugins::class, $plugins);
        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('currentUserCan')->willReturn(false);
        app()->instance(PermissionService::class, $permissions);
        session(['userdata.id' => 7, 'currentProject' => 4]);
        app()->instance(Gate::class, app(Gate::class)->forUser((object) ['id' => 7]));
        app('view')->share(['tpl' => new class
        {
            public function __call(string $name, array $arguments): string
            {
                return '';
            }
        }]);
    }

    public function test_the_form_sends_the_boards_project(): void
    {
        $html = $this->renderForm(['kanbanViewProjectId' => 5]);

        $this->assertStringContainsString('<input type="hidden" name="projectId" value="5" />', $html);
    }

    public function test_without_a_board_project_the_form_sends_the_current_project(): void
    {
        $html = $this->renderForm([]);

        $this->assertStringContainsString('<input type="hidden" name="projectId" value="4" />', $html);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function renderForm(array $data): string
    {
        return view('tickets::partials.quickadd-form', $data + [
            'statusId' => 3,
            'swimlaneKey' => null,
            'withToggle' => false,
            'currentGroupBy' => null,
            'programBoard' => false,
            'availableProjects' => null,
            'searchCriteria' => [],
        ])->render();
    }
}

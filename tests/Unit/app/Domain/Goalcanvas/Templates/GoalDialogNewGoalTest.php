<?php

namespace Unit\app\Domain\Goalcanvas\Templates;

use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Support\Facades\Gate;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Plugins\Plugins;
use Leantime\Core\UI\Template;
use Unit\TestCase;

/**
 * The progress readout is drawn from stored values, so a goal that isn't saved yet must not show one:
 * it contradicted the Start and Goal being typed. The new goal gets a plain Now field instead.
 */
class GoalDialogNewGoalTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }

        session([
            'usersettings.timezone' => 'UTC',
            'usersettings.language' => 'en-US',
            'usersettings.date_format' => 'm/d/Y',
            'usersettings.time_format' => 'h:i A',
        ]);

        $plugins = $this->createMock(Plugins::class);
        $plugins->method('getEnabledPluginPaths')->willReturn([]);
        app()->instance(Plugins::class, $plugins);

        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('currentUserCan')->willReturn(true);
        app()->instance(PermissionService::class, $permissions);

        // The real gate looks up the signed-in user in the database.
        $gate = $this->createMock(GateContract::class);
        $gate->method('allows')->willReturn(true);
        $gate->method('check')->willReturn(true);
        $gate->method('denies')->willReturn(false);
        Gate::swap($gate);
    }

    private function dialog(string|int $id): string
    {
        return view('goalcanvas::canvasDialog', [
            'layout' => 'global::layouts.blank',
            'tpl' => $this->createMock(Template::class),
            'id' => $id,
            'currentCanvas' => 9,
            'comments' => [],
            'numComments' => 0,
            'milestones' => [],
            'goalMilestones' => [],
            'canAddMilestones' => true,
            'statusLabels' => [],
            'relatesLabels' => [],
            'canvasTypes' => ['goal' => ['title' => 'Goal', 'icon' => 'fa-bullseye']],
            'users' => [],
            'canvasItem' => [
                'id' => $id, 'box' => 'goal', 'title' => '', 'description' => '', 'status' => '', 'relates' => '',
                'startValue' => '40', 'currentValue' => '', 'endValue' => '100', 'canvasId' => 9, 'kpi' => '',
                'startDate' => '', 'endDate' => '', 'setting' => '', 'metricType' => 'number', 'assignedTo' => '', 'parent' => '',
            ],
        ])->render();
    }

    public function test_a_new_goal_has_a_now_field_and_no_readout(): void
    {
        $html = $this->dialog('');

        $this->assertStringNotContainsString('id="gvReadout"', $html);
        $this->assertSame(1, substr_count($html, 'name="currentValue"'));
        $this->assertStringContainsString('id="goalCurrentValue"', $html);
    }

    public function test_a_saved_goal_has_the_readout_and_no_now_field(): void
    {
        $html = $this->dialog(5);

        $this->assertStringContainsString('id="gvReadout"', $html);
        $this->assertSame(1, substr_count($html, 'name="currentValue"'));
        $this->assertStringNotContainsString('id="goalCurrentValue"', $html);
    }
}

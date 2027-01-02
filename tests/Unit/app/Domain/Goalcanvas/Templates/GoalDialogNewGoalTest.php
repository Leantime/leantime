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
final class GoalDialogNewGoalTest extends TestCase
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
        $gate->method('allows')->willReturnCallback(fn () => $this->canEdit);
        $gate->method('check')->willReturnCallback(fn () => $this->canEdit);
        $gate->method('denies')->willReturnCallback(fn () => ! $this->canEdit);
        Gate::swap($gate);
    }

    private bool $canEdit = true;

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
                'id' => $id, 'box' => 'goal', 'title' => $id === '' ? '' : 'Children read <at> grade level', 'description' => '', 'status' => '', 'relates' => '',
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

    /**
     * The name and Save stand outside the goal's form on the page. Without its id they would save nothing, and the
     * comments need a form of their own, which can't sit inside this one.
     */
    public function test_the_name_and_save_belong_to_the_goals_form(): void
    {
        $html = $this->dialog(5);

        $this->assertMatchesRegularExpression('/<input(?=[^>]*name="title")(?=[^>]*form="goalForm")/', $html);
        $this->assertMatchesRegularExpression('/<input(?=[^>]*id="primaryCanvasSubmitButton")(?=[^>]*form="goalForm")/', $html);
        $this->assertMatchesRegularExpression('/<button(?=[^>]*id="saveAndClose")(?=[^>]*form="goalForm")/', $html);

        $start = strpos($html, 'id="goalForm"');
        $form = substr($html, $start, strpos($html, '</form>', $start) - $start);
        $this->assertStringNotContainsString('<form', $form);
        foreach (['description', 'metricType', 'startValue', 'endValue', 'currentValue', 'startDate', 'endDate', 'changeItem'] as $name) {
            $this->assertStringContainsString('name="'.$name.'"', $form);
        }
    }

    public function test_someone_who_can_only_read_gets_the_name_as_text(): void
    {
        $this->canEdit = false;
        $html = $this->dialog(5);

        $this->assertStringNotContainsString('name="title"', $html);
        $this->assertStringContainsString('Children read &lt;at&gt; grade level', $html);
        $this->assertStringNotContainsString('id="primaryCanvasSubmitButton"', $html);
    }
}

<?php

namespace Unit\app\Domain\Tickets\Templates;

use Illuminate\Contracts\Auth\Access\Gate;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Plugins\Plugins;
use Leantime\Domain\Comments\Repositories\Comments as CommentRepository;
use Leantime\Domain\Tickets\Models\Tickets as TicketModel;
use Unit\TestCase;

/**
 * Where plugins add to an open goal or milestone: the hooks fire once for a saved item, with that
 * item, in the right place, and not on the form for a new one.
 */
final class PluginHooksRenderTest extends TestCase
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
        $permissions->method('currentUserCan')->willReturn(true);
        app()->instance(PermissionService::class, $permissions);

        $gate = $this->createStub(Gate::class);
        $gate->method('check')->willReturn(true);
        $gate->method('any')->willReturn(true);
        $gate->method('denies')->willReturn(false);
        app()->instance(Gate::class, $gate);

        // The comment list under the form reads the comments repository (the database).
        app()->instance(CommentRepository::class, $this->createMock(CommentRepository::class));

        session(['currentProject' => 5, 'userdata.id' => 2]);
    }

    /** Stands in for the template helper: prints a marker where a hook fires and keeps its payload. */
    private function tpl(): object
    {
        return new class
        {
            /** @var array<string, list<mixed>> */
            public array $hooks = [];

            public function dispatchTplEvent(string $hook, mixed $payload = null): void
            {
                $this->hooks[$hook][] = $payload;
                echo '[hook:'.$hook.']';
            }

            public function __call(string $name, array $arguments): string
            {
                return '';
            }
        };
    }

    private function renderMilestone(object $tpl, ?int $id): string
    {
        $milestone = new TicketModel;
        $milestone->id = $id;
        $milestone->projectId = 4;
        $milestone->type = 'milestone';
        $milestone->headline = 'Launch new homepage';
        $milestone->status = 3;

        return view('tickets::milestoneDialog', [
            'tpl' => $tpl,
            'milestone' => $milestone,
            'allAssignedprojects' => [['id' => 4, 'name' => 'Website refresh', 'type' => 'project']],
            'statusLabels' => [],
            'milestones' => [],
            'users' => [],
            'comments' => [],
        ])->render();
    }

    private function renderReadout(object $tpl, int|string $id, ?int $projectId = 4): string
    {
        return view('goalcanvas::partials.progressReadout', [
            'tpl' => $tpl,
            'canvasItem' => ['id' => $id, 'projectId' => $projectId, 'metricType' => 'number', 'startValue' => 0, 'currentValue' => 3, 'endValue' => 10, 'setting' => '', 'description' => 'Workshops held'],
        ])->render();
    }

    /** The name and Save stand outside the milestone's form on the page: without its id they would save nothing. */
    public function test_a_milestones_name_and_save_belong_to_its_form(): void
    {
        $html = $this->renderMilestone($this->tpl(), 135);

        $this->assertMatchesRegularExpression('/<input(?=[^>]*name="headline")(?=[^>]*form="milestoneForm")/', $html);
        $this->assertMatchesRegularExpression('/<input(?=[^>]*type="submit")(?=[^>]*form="milestoneForm")/', $html);

        $start = strpos($html, 'id="milestoneForm"');
        $form = substr($html, $start, strpos($html, '</form>', $start) - $start);
        $this->assertStringNotContainsString('<form', $form);
        foreach (['outcomeImpact', 'status', 'editorId', 'editFrom', 'editTo', 'projectId', 'dependentMilestone', 'tags'] as $name) {
            $this->assertStringContainsString('name="'.$name.'"', $form);
        }
    }

    public function test_a_saved_milestone_has_one_place_between_its_form_and_its_comments(): void
    {
        $tpl = $this->tpl();
        $html = $this->renderMilestone($tpl, 135);

        $this->assertCount(1, $tpl->hooks['afterMilestoneForm']);
        $this->assertSame(135, $tpl->hooks['afterMilestoneForm'][0]['milestone']->id);
        $hook = strpos($html, '[hook:afterMilestoneForm]');
        $this->assertGreaterThan(strpos($html, '</form>'), $hook, 'outside the form, so a plugin can add its own');
        $this->assertLessThan(strpos($html, 'name="comment"'), $hook);
    }

    public function test_a_new_milestone_has_no_hook(): void
    {
        $tpl = $this->tpl();
        $this->renderMilestone($tpl, null);

        $this->assertArrayNotHasKey('afterMilestoneForm', $tpl->hooks);
    }

    public function test_a_saved_goal_has_one_place_inside_the_part_a_new_value_redraws(): void
    {
        $tpl = $this->tpl();
        $html = trim($this->renderReadout($tpl, 12));

        $this->assertCount(1, $tpl->hooks['afterGoalReadout']);
        $this->assertSame(12, $tpl->hooks['afterGoalReadout'][0]['goal']['id']);
        $this->assertStringStartsWith('<div class="gv-metric-bar" id="gvReadout">', $html);
        $this->assertMatchesRegularExpression('/\[hook:afterGoalReadout\]\s*<\/div>$/', $html);
    }

    /** GoalProgress answers for a goal the person may not see with the posted id and no project. */
    public function test_a_goal_the_person_may_not_see_has_no_hook(): void
    {
        $tpl = $this->tpl();
        $this->renderReadout($tpl, 12, null);

        $this->assertArrayNotHasKey('afterGoalReadout', $tpl->hooks);
    }

    public function test_a_new_goal_has_no_hook(): void
    {
        $tpl = $this->tpl();
        $this->renderReadout($tpl, '');

        $this->assertArrayNotHasKey('afterGoalReadout', $tpl->hooks);
    }
}

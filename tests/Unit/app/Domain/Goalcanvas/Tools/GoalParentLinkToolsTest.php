<?php

namespace Unit\app\Domain\Goalcanvas\Tools;

use Laravel\Mcp\Request;
use Leantime\Domain\Goalcanvas\Services\Goalcanvas;
use Leantime\Domain\Goalcanvas\Tools\CreateGoalTool;
use Leantime\Domain\Goalcanvas\Tools\EditGoalTool;
use Leantime\Domain\Goalcanvas\Tools\GetGoalTool;
use Unit\TestCase;

/**
 * createGoal and editGoal can link a goal to a parent goal in its program (the `kpi` column)
 * and set whether child goals can link to it (the `setting` column). Only parent goals that
 * getParentKPIs offers for the goal's project are accepted.
 */
final class GoalParentLinkToolsTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private const NEW_GOAL = [
        'title' => 'Know everything that lives in both tenants',
        'description' => 'Workloads inventoried',
        'startValue' => 0,
        'currentValue' => 0,
        'endValue' => 100,
        'canvasId' => 5,
    ];

    /** Project 3's parent program offers goal 10 as a parent. */
    private function parentKPIs(): \Closure
    {
        return fn ($projectId): array => (int) $projectId === 3
            ? [10 => ['id' => 10, 'description' => 'Staff in the target tenant', 'project' => 'Technology', 'board' => 'Goals']]
            : [];
    }

    public function test_create_links_the_goal_to_a_parent_the_project_offers(): void
    {
        $written = null;
        $goals = $this->make(Goalcanvas::class, [
            'getSingleCanvas' => fn (): array => ['id' => 5, 'projectId' => 3],
            'getParentKPIs' => $this->parentKPIs(),
            'createGoal' => function ($values) use (&$written): string {
                $written = $values;

                return '42';
            },
        ]);

        $result = (new CreateGoalTool($goals))->handle(new Request(self::NEW_GOAL + ['parentGoalId' => 10, 'childLinking' => 'linkonly']));

        $this->assertFalse($result->isError(), (string) $result->content());
        $this->assertSame(10, $written['kpi']);
        $this->assertSame('linkonly', $written['setting']);
    }

    public function test_create_refuses_a_parent_the_project_does_not_offer(): void
    {
        $goals = $this->make(Goalcanvas::class, [
            'getSingleCanvas' => fn (): array => ['id' => 5, 'projectId' => 3],
            'getParentKPIs' => $this->parentKPIs(),
            'createGoal' => function (): never {
                throw new \RuntimeException('must not create a goal with a parent the project does not offer');
            },
        ]);

        $result = (new CreateGoalTool($goals))->handle(new Request(self::NEW_GOAL + ['parentGoalId' => 99]));

        $this->assertTrue($result->isError());
        $this->assertStringContainsString('Call getParentKPIs with projectId 3', (string) $result->content());
    }

    public function test_create_on_an_unknown_board_reports_the_board_not_found(): void
    {
        $goals = $this->make(Goalcanvas::class, [
            'getSingleCanvas' => fn (): bool => false,
            'getParentKPIs' => function (): never {
                throw new \RuntimeException('must not look up parent goals for an unknown board');
            },
        ]);

        $result = (new CreateGoalTool($goals))->handle(new Request(self::NEW_GOAL + ['parentGoalId' => 10]));

        $this->assertTrue($result->isError());
        $this->assertStringContainsString('Goal board with ID 5 not found.', (string) $result->content());
    }

    public function test_create_without_link_arguments_writes_no_link_columns(): void
    {
        $written = null;
        $goals = $this->make(Goalcanvas::class, [
            'getSingleCanvas' => function (): never {
                throw new \RuntimeException('no board lookup is needed without a parent goal');
            },
            'createGoal' => function ($values) use (&$written): string {
                $written = $values;

                return '42';
            },
        ]);

        $result = (new CreateGoalTool($goals))->handle(new Request(self::NEW_GOAL));

        $this->assertFalse($result->isError(), (string) $result->content());
        $this->assertArrayNotHasKey('kpi', $written);
        $this->assertArrayNotHasKey('setting', $written);
    }

    public function test_edit_links_the_goal_and_sets_child_linking(): void
    {
        $patched = null;
        $goals = $this->make(Goalcanvas::class, [
            'getGoalItem' => fn (): array => ['id' => 1, 'projectId' => 3],
            'getParentKPIs' => $this->parentKPIs(),
            'patchGoalItem' => function ($id, $params) use (&$patched): bool {
                $patched = [$id, $params];

                return true;
            },
        ]);

        $result = (new EditGoalTool($goals))->handle(new Request(['id' => 1, 'parentGoalId' => 10, 'childLinking' => 'linkAndReport']));

        $this->assertFalse($result->isError(), (string) $result->content());
        $this->assertSame([1, ['setting' => 'linkAndReport', 'kpi' => 10]], $patched);
    }

    public function test_edit_with_parent_zero_removes_the_link(): void
    {
        $patched = null;
        $goals = $this->make(Goalcanvas::class, [
            'getGoalItem' => function (): never {
                throw new \RuntimeException('removing a link needs no parent lookup');
            },
            'patchGoalItem' => function ($id, $params) use (&$patched): bool {
                $patched = $params;

                return true;
            },
        ]);

        $result = (new EditGoalTool($goals))->handle(new Request(['id' => 1, 'parentGoalId' => 0]));

        $this->assertFalse($result->isError(), (string) $result->content());
        $this->assertSame(['kpi' => null], $patched);
    }

    public function test_edit_refuses_a_parent_the_project_does_not_offer(): void
    {
        $goals = $this->make(Goalcanvas::class, [
            'getGoalItem' => fn (): array => ['id' => 1, 'projectId' => 3],
            'getParentKPIs' => $this->parentKPIs(),
            'patchGoalItem' => function (): never {
                throw new \RuntimeException('must not link to a parent the project does not offer');
            },
        ]);

        $result = (new EditGoalTool($goals))->handle(new Request(['id' => 1, 'title' => 'Renamed', 'parentGoalId' => 99]));

        $this->assertTrue($result->isError());
        $this->assertStringContainsString("Goal 99 can't be this goal's parent.", (string) $result->content());
    }

    public function test_edit_refuses_a_goal_whose_project_has_no_parent_program(): void
    {
        $goals = $this->make(Goalcanvas::class, [
            'getGoalItem' => fn (): array => ['id' => 1, 'projectId' => 8],
            'getParentKPIs' => $this->parentKPIs(),
            'patchGoalItem' => function (): never {
                throw new \RuntimeException('must not link a goal outside a program');
            },
        ]);

        $result = (new EditGoalTool($goals))->handle(new Request(['id' => 1, 'parentGoalId' => 10]));

        $this->assertTrue($result->isError());
    }

    public function test_edit_with_a_parent_on_an_unknown_goal_reports_the_goal_not_found(): void
    {
        $goals = $this->make(Goalcanvas::class, [
            'getGoalItem' => fn (): bool => false,
        ]);

        $result = (new EditGoalTool($goals))->handle(new Request(['id' => 7, 'parentGoalId' => 10]));

        $this->assertTrue($result->isError());
        $this->assertStringContainsString('Goal with ID 7 not found.', (string) $result->content());
    }

    public function test_edit_refuses_an_unknown_child_linking_value(): void
    {
        $goals = $this->make(Goalcanvas::class, [
            'patchGoalItem' => function (): never {
                throw new \RuntimeException('must not write an unknown setting');
            },
        ]);

        $result = (new EditGoalTool($goals))->handle(new Request(['id' => 1, 'childLinking' => 'sum']));

        $this->assertTrue($result->isError());
        $this->assertStringContainsString('childLinking must be one of: linkonly, linkAndReport, nolink.', (string) $result->content());
    }

    public function test_get_goal_shows_the_parent_goal_and_child_linking(): void
    {
        $goals = $this->make(Goalcanvas::class, [
            'getGoalItem' => fn (): array => [
                'id' => 12, 'title' => 'Make the big decisions early', 'description' => 'Open decisions closed',
                'boardTitle' => 'Goals', 'startValue' => 0, 'currentValue' => 0, 'endValue' => 2,
                'metricType' => 'number', 'status' => 'status_ontrack', 'startDate' => '', 'endDate' => '',
                'authorFirstname' => 'A', 'authorLastname' => 'B', 'created' => '',
                'kpi' => 10, 'setting' => 'linkAndReport',
            ],
            'getGoalMilestones' => fn (): array => ['milestones' => []],
        ]);

        $content = (string) (new GetGoalTool($goals))->handle(new Request(['goalId' => 12]))->content();

        $this->assertStringContainsString('**Parent Goal Id:**10', $content);
        $this->assertStringContainsString('**Child Linking:**linkAndReport', $content);
    }
}

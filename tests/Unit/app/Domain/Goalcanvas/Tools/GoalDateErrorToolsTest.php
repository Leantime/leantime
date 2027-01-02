<?php

namespace Unit\app\Domain\Goalcanvas\Tools;

use Laravel\Mcp\Request;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Domain\Goalcanvas\Services\Goalcanvas;
use Leantime\Domain\Goalcanvas\Tools\CreateGoalTool;
use Leantime\Domain\Goalcanvas\Tools\EditGoalTool;
use Unit\TestCase;

/**
 * createGoal and editGoal report a date the service can't read as an error that names the field.
 */
final class GoalDateErrorToolsTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private function goalsRefusingTheDate(): Goalcanvas
    {
        $refuse = function (): never {
            throw new ValidationException(['endDate' => ['endDate is not a date. Use YYYY-MM-DD or ISO 8601.']], 'endDate is not a date. Use YYYY-MM-DD or ISO 8601.');
        };

        return $this->make(Goalcanvas::class, [
            'getSingleCanvas' => fn (): array => ['id' => 5, 'projectId' => 3],
            'getGoalItem' => fn (): array => ['id' => 7, 'projectId' => 3],
            'createGoal' => $refuse,
            'patchGoalItem' => $refuse,
        ]);
    }

    public function test_create_goal_reports_a_bad_date(): void
    {
        $result = (new CreateGoalTool($this->goalsRefusingTheDate()))->handle(new Request([
            'title' => 'Grow', 'description' => 'Members', 'startValue' => 0, 'currentValue' => 0,
            'endValue' => 100, 'canvasId' => 5, 'endDate' => 'next quarter',
        ]));

        $this->assertTrue($result->isError());
        $this->assertStringContainsString('endDate is not a date.', (string) $result->content());
    }

    public function test_edit_goal_reports_a_bad_date(): void
    {
        $result = (new EditGoalTool($this->goalsRefusingTheDate()))->handle(new Request(['id' => 7, 'endDate' => 'next quarter']));

        $this->assertTrue($result->isError());
        $this->assertStringContainsString('endDate is not a date.', (string) $result->content());
    }
}

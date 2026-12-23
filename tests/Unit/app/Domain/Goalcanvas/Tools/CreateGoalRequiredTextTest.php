<?php

namespace Unit\app\Domain\Goalcanvas\Tools;

use Laravel\Mcp\Request;
use Leantime\Domain\Goalcanvas\Services\Goalcanvas;
use Leantime\Domain\Goalcanvas\Tools\CreateGoalTool;
use Unit\TestCase;

/**
 * createGoal needs a title (the goal) and a description (what it tracks). Leaving either out,
 * or sending only spaces, is refused with a message that names the field, before anything is
 * written.
 */
final class CreateGoalRequiredTextTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private const NEW_GOAL = [
        'title' => 'Increase early-detection screenings',
        'description' => 'Screenings at clinic walk-ins',
        'startValue' => 0,
        'currentValue' => 0,
        'endValue' => 100,
        'canvasId' => 5,
    ];

    private function goalsThatMustNotWrite(): Goalcanvas
    {
        return $this->make(Goalcanvas::class, [
            'getSingleCanvas' => fn (): array => ['id' => 5, 'projectId' => 3],
            'createGoal' => function (): never {
                throw new \RuntimeException('must not create a goal without its title and description');
            },
        ]);
    }

    public function test_a_missing_description_is_refused_by_name(): void
    {
        $arguments = self::NEW_GOAL;
        unset($arguments['description']);

        $result = (new CreateGoalTool($this->goalsThatMustNotWrite()))->handle(new Request($arguments));

        $this->assertTrue($result->isError());
        $this->assertStringContainsString("Give description: what you're tracking", (string) $result->content());
    }

    public function test_a_blank_description_is_refused_by_name(): void
    {
        $result = (new CreateGoalTool($this->goalsThatMustNotWrite()))->handle(new Request(['description' => '   '] + self::NEW_GOAL));

        $this->assertTrue($result->isError());
        $this->assertStringContainsString('Give description:', (string) $result->content());
    }

    public function test_a_missing_title_is_refused_by_name(): void
    {
        $arguments = self::NEW_GOAL;
        unset($arguments['title']);

        $result = (new CreateGoalTool($this->goalsThatMustNotWrite()))->handle(new Request($arguments));

        $this->assertTrue($result->isError());
        $this->assertStringContainsString('Give title: the goal as an outcome', (string) $result->content());
    }

    public function test_title_and_description_given_creates_the_goal(): void
    {
        $written = null;
        $goals = $this->make(Goalcanvas::class, [
            'getSingleCanvas' => fn (): array => ['id' => 5, 'projectId' => 3],
            'createGoal' => function ($values) use (&$written): string {
                $written = $values;

                return '42';
            },
        ]);

        $result = (new CreateGoalTool($goals))->handle(new Request(self::NEW_GOAL));

        $this->assertFalse($result->isError(), (string) $result->content());
        $this->assertSame('Screenings at clinic walk-ins', $written['description']);
    }
}

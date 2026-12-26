<?php

declare(strict_types=1);

namespace Unit\app\Domain\Goalcanvas\Support;

use Leantime\Domain\Goalcanvas\Support\GoalMath;
use Unit\TestCase;

/**
 * Progress is the way from the start value to the target, as on the goal board.
 */
final class GoalMathTest extends TestCase
{
    /**
     * @dataProvider goals
     */
    public function test_progress_and_reaching_the_target(float $start, ?float $value, ?float $target, ?float $percent, bool $reached): void
    {
        $this->assertSame($percent, GoalMath::percent($start, $value, $target));
        $this->assertSame($reached, GoalMath::reached($start, $value, $target));
    }

    public function test_progress_to_compare_with_is_not_rounded(): void
    {
        $this->assertEqualsWithDelta(23.6, GoalMath::exactPercent(0, 236, 1000), 0.0001);
        $this->assertSame(24.0, GoalMath::percent(0, 236, 1000));
        $this->assertNull(GoalMath::exactPercent(10, 5, null));
    }

    public static function goals(): array
    {
        return [
            'a clean whole number' => [0, 29, 100, 29.0, false],
            'nobody set a target' => [10, 5, null, null, false],
            'from zero' => [0, 240, 300, 80.0, false],
            'counted from the start value' => [41, 58, 70, 59.0, false],
            'at the target' => [0, 300, 300, 100.0, true],
            'already over the target' => [0, 47, 40, 100.0, true],
            'below the start value' => [41, 30, 70, 0.0, false],
            'going down' => [50, 20, 10, 75.0, false],
            'going down to zero' => [8, 2, 0, 75.0, false],
            'going down, there' => [8, 0, 0, 100.0, true],
            'going down, past it' => [50, 5, 10, 100.0, true],
            'going the wrong way' => [50, 60, 10, 0.0, false],
            'no target' => [0, 12, 0, null, false],
            'start and target the same' => [5, 5, 5, null, false],
            'no value' => [0, null, 300, null, false],
        ];
    }
}

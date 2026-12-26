<?php

declare(strict_types=1);

namespace Leantime\Domain\Goalcanvas\Support;

/**
 * How far a goal is: the way from its start value to its target, as the goal board shows it.
 * Works for goals that count down (a start value above the target) too.
 */
final class GoalMath
{
    /**
     * Progress in percent, 0 to 100. Null when there is nothing to measure: no value, or a start
     * value and a target that are the same.
     */
    public static function percent(float $start, ?float $value, float $target): ?float
    {
        if ($value === null || $target === $start) {
            return null;
        }

        return max(0, min(100, round(($value - $start) / ($target - $start), 2) * 100));
    }

    /**
     * Whether the value is at the target or past it. Never without a value or a way to go.
     */
    public static function reached(float $start, ?float $value, float $target): bool
    {
        if ($value === null || $target === $start) {
            return false;
        }

        return $target > $start ? $value >= $target : $value <= $target;
    }
}

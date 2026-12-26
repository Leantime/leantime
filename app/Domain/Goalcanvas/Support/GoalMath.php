<?php

declare(strict_types=1);

namespace Leantime\Domain\Goalcanvas\Support;

/**
 * How far a goal is: the way from its start value to its target, as the goal board shows it.
 * Works for goals that count down (a start value above the target) too. A goal without a value or
 * a target, or with a target that is its start value, has nothing to measure. A target of 0 counts.
 */
final class GoalMath
{
    /**
     * Progress to show: a whole number from 0 to 100, or null when there is nothing to measure.
     */
    public static function percent(float $start, ?float $value, ?float $target): ?float
    {
        $exact = self::exactPercent($start, $value, $target);

        // Rounded twice as on the goal board; the second one removes 28.999999999999996.
        return $exact === null ? null : round(round($exact / 100, 2) * 100);
    }

    /**
     * Progress to compare with: the same, not rounded.
     */
    public static function exactPercent(float $start, ?float $value, ?float $target): ?float
    {
        if ($value === null || $target === null || $target === $start) {
            return null;
        }

        return max(0.0, min(100.0, ($value - $start) / ($target - $start) * 100));
    }

    /**
     * Whether the value is at the target or past it. Never when there is nothing to measure.
     */
    public static function reached(float $start, ?float $value, ?float $target): bool
    {
        if ($value === null || $target === null || $target === $start) {
            return false;
        }

        return $target > $start ? $value >= $target : $value <= $target;
    }
}

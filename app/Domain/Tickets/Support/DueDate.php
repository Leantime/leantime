<?php

declare(strict_types=1);

namespace Leantime\Domain\Tickets\Support;

use Carbon\CarbonImmutable;

/**
 * Reads a to-do's due date (dateToFinish) as a day in the person's timezone.
 *
 * Due dates are stored in UTC and shown in the person's timezone, so "overdue" is decided on
 * the person's calendar: a to-do is overdue once its due day is over where they are, not once
 * the day is over in UTC. A done to-do is never overdue.
 *
 * The one shared rule for My To-Dos, the board's due-date groups and the swimlane alerts.
 */
final class DueDate
{
    /**
     * The day the to-do is due, at midnight in the given timezone; null when it has no due date.
     *
     * @param  string|null  $dateToFinish  The due date as stored (UTC). Empty and the legacy
     *                                     "no date" values ('0000-00-00 …', '1969-12-31 00:00:00') mean none.
     * @param  \DateTimeZone|string  $timezone  The person's timezone, e.g. "America/Los_Angeles".
     */
    public static function day(?string $dateToFinish, \DateTimeZone|string $timezone): ?CarbonImmutable
    {
        if ($dateToFinish === null
            || trim($dateToFinish) === ''
            || str_starts_with($dateToFinish, '0000-00-00')
            || $dateToFinish === '1969-12-31 00:00:00') {
            return null;
        }

        try {
            return CarbonImmutable::parse($dateToFinish, 'UTC')->setTimezone($timezone)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Whether the to-do is overdue: not done, and its due day is before today where the person is.
     * A to-do due today is not overdue yet.
     *
     * @param  string|null  $dateToFinish  The due date as stored (UTC).
     * @param  CarbonImmutable  $now  Now, in the person's timezone (dtHelper()->userNow()).
     * @param  bool  $isDone  Whether the to-do's status counts as done.
     */
    public static function isOverdue(?string $dateToFinish, CarbonImmutable $now, bool $isDone = false): bool
    {
        if ($isDone) {
            return false;
        }

        $day = self::day($dateToFinish, $now->getTimezone());

        return $day !== null && $day->lessThan($now->startOfDay());
    }
}

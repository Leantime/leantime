<?php

declare(strict_types=1);

namespace Leantime\Domain\Tickets\Support;

use Carbon\CarbonImmutable;

/**
 * Where an entry's bar starts and ends on the project timeline.
 *
 * - Both planned dates (editFrom and editTo): the bar runs between them.
 * - A to-do that misses one or both of them: what is there places the bar. It ends on the due
 *   date (dateToFinish) when nothing else says where it ends, and an entry with a single known
 *   day covers that day.
 * - Nothing to go by, or a milestone that misses a planned date: two days from now, or the
 *   milestone's own start day when that is later.
 *
 * This only reads dates. The timeline saves planned dates when someone moves or resizes a bar.
 */
final class TimelineDates
{
    /**
     * @param  string|null  $type  The entry's type: milestone, task, subtask, ...
     * @param  string|null  $editFrom  Planned start as stored (UTC).
     * @param  string|null  $editTo  Planned end as stored (UTC).
     * @param  string|null  $dateToFinish  Due date as stored (UTC).
     * @param  CarbonImmutable  $now  Now, in the person's timezone (dtHelper()->userNow()).
     * @return array{start: string, end: string} Planned dates as stored, or YYYY-MM-DD days in the
     *                                           person's timezone. The timeline draws an end day in full.
     */
    public static function range(?string $type, ?string $editFrom, ?string $editTo, ?string $dateToFinish, CarbonImmutable $now): array
    {
        $hasStart = dtHelper()->isValidDateString($editFrom);
        $hasEnd = dtHelper()->isValidDateString($editTo);

        if (strtolower((string) $type) !== 'milestone' && ! ($hasStart && $hasEnd)) {
            $timezone = $now->getTimezone();
            $due = DueDate::day($dateToFinish, $timezone);
            $start = DueDate::day($editFrom, $timezone) ?? DueDate::day($editTo, $timezone) ?? $due;

            if ($start !== null) {
                $end = DueDate::day($editTo, $timezone) ?? $due ?? $start;

                return [
                    'start' => $start->format('Y-m-d'),
                    // A due date before the planned start can't end the bar; it covers its start day.
                    'end' => $end->max($start)->format('Y-m-d'),
                ];
            }
        }

        $soon = $now->addDays(2)->format('Y-m-d');

        $start = $hasStart ? $editFrom : $soon;

        return [
            'start' => $start,
            // Without an end: two days from now, but never before its start (a bar can't run backwards).
            'end' => $hasEnd ? $editTo : max($soon, substr($start, 0, 10)),
        ];
    }
}

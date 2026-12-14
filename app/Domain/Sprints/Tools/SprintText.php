<?php

namespace Leantime\Domain\Sprints\Tools;

use Illuminate\Support\Str;
use Leantime\Domain\Sprints\Models\Sprints as Sprint;

/**
 * How the sprint tools show a sprint: dates in the user's timezone and whether it is running.
 */
final class SprintText
{
    /**
     * One line: id, name, first and last day, and current, upcoming or finished.
     */
    public static function line(Sprint $sprint): string
    {
        $line = '- #'.$sprint->id.' '.Str::sanitizeForLLM((string) $sprint->name, true)
            .' · '.self::day($sprint->startDate).' to '.self::day($sprint->endDate)
            .' · '.self::state($sprint);

        if ($sprint->isInherited) {
            $line .= ' · from the program; reading or changing it needs access to the program';
        }

        return $line;
    }

    /**
     * current, upcoming or finished, by the user's today.
     */
    public static function state(Sprint $sprint): string
    {
        $today = dtHelper()->userNow()->format('Y-m-d');
        $start = self::day($sprint->startDate);
        $end = self::day($sprint->endDate);

        if ($start !== '?' && $today < $start) {
            return 'upcoming';
        }

        if ($end !== '?' && $today > $end) {
            return 'finished';
        }

        return 'current';
    }

    /**
     * A stored date as the user's YYYY-MM-DD, or ? when there is none.
     */
    public static function day(?string $dbDate): string
    {
        if (! dtHelper()->isValidDateString((string) $dbDate)) {
            return '?';
        }

        return dtHelper()->parseDbDateTime((string) $dbDate)->setToUserTimezone()->format('Y-m-d');
    }

    /**
     * How the sprint is going, from the burndown rows: to-dos at the start, open now, and what an
     * even pace expects by now. The rows are UTC days, so "now" is the UTC day too.
     *
     * @param  array<int, array<string, mixed>>  $burndown
     */
    public static function progress(Sprint $sprint, array $burndown): string
    {
        if (self::state($sprint) === 'upcoming') {
            return 'Starts on '.self::day($sprint->startDate).'.';
        }

        $start = (float) ($burndown[0]['plannedNum'] ?? 0);
        if ($start <= 0) {
            // A count of 0 means no daily snapshot was taken, not an empty sprint.
            return 'There is no daily snapshot for this sprint yet, so there is no burndown.';
        }

        $today = dtHelper()->dbNow()->format('Y-m-d');
        $latest = null;
        foreach ($burndown as $row) {
            if (($row['date'] ?? '') > $today || ($row['actualNum'] ?? '') === '') {
                break;
            }
            $latest = $row;
        }

        if ($latest === null) {
            return 'Started with '.(int) $start.' to-dos.';
        }

        $open = (int) round((float) $latest['actualNum']);
        // A finished sprint should have nothing left, whatever its last chart point says.
        $expected = self::state($sprint) === 'finished' ? 0 : (int) ceil((float) $latest['plannedNum']);
        $verdict = $open <= $expected ? 'on track' : 'behind by '.($open - $expected).' to-dos';

        return 'Started with '.(int) $start.' to-dos. '.$open.' still open, where an even pace would have '.$expected.' open: '.$verdict.'.';
    }
}

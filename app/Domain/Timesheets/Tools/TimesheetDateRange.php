<?php

namespace Leantime\Domain\Timesheets\Tools;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Carbon\Exceptions\InvalidArgumentException as UnreadableDate;
use Carbon\Exceptions\InvalidFormatException;

/**
 * The dateFrom / dateTo the timesheet tools take, as the UTC range time entries are stored in.
 */
final class TimesheetDateRange
{
    /** The error a tool returns when a date can't be read. */
    public const ERROR = 'Give dateFrom and dateTo as YYYY-MM-DD or in the person\'s date format (whole days), or as ISO 8601 datetimes.';

    /**
     * A plain date, in the person's date format from their profile or as YYYY-MM-DD, is their
     * whole day in their timezone: from its start for dateFrom, to its end for dateTo. A value
     * with a time is used as given. Both come back in UTC.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}|null Null when either date can't be read.
     */
    public static function fromArguments(mixed $dateFrom, mixed $dateTo): ?array
    {
        try {
            return [self::parse($dateFrom, false), self::parse($dateTo, true)];
        } catch (UnreadableDate) {
            return null;
        }
    }

    /**
     * The Monday that starts the week a day falls in, at the start of that day in the person's
     * timezone (as My Timesheets shows the week). A plain date is read in their timezone; a
     * datetime with an offset is moved into it first, so 2026-12-22T00:00:00Z for a New York
     * user is still the week of Monday Dec 21.
     *
     * @return CarbonImmutable|null Null when the day can't be read.
     */
    public static function weekOf(mixed $day): ?CarbonImmutable
    {
        try {
            if (! is_string($day) || trim($day) === '' || dtHelper()->isImpossibleDay($day)) {
                throw new InvalidFormatException('Not a date');
            }

            return dtHelper()->parseUserDateTime(trim($day), 'start')
                ->setToUserTimezone()
                ->startOfWeek(CarbonInterface::MONDAY);
        } catch (UnreadableDate) {
            return null;
        }
    }

    /**
     * One date as UTC. Throws one of Carbon's unreadable-date exceptions when it can't be read.
     */
    private static function parse(mixed $value, bool $endOfDay): CarbonImmutable
    {
        if (! is_string($value) || trim($value) === '' || dtHelper()->isImpossibleDay($value)) {
            throw new InvalidFormatException('Not a date');
        }

        // 'start' / 'end' make a plain date (profile format or YYYY-MM-DD) the start or end of
        // that day; a value with a time keeps its time. Without them a plain YYYY-MM-DD got a
        // time of day and the window cut most of the first day off.
        return dtHelper()->parseUserDateTime(trim($value), $endOfDay ? 'end' : 'start')->setToDbTimezone();
    }
}

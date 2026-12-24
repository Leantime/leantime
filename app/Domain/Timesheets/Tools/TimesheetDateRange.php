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
            if (! self::isRealDay($day)) {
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
        if (! self::isRealDay($value)) {
            throw new InvalidFormatException('Not a date');
        }

        // 'start' / 'end' make a plain date (profile format or YYYY-MM-DD) the start or end of
        // that day; a value with a time keeps its time. Without them a plain YYYY-MM-DD got a
        // time of day and the window cut most of the first day off.
        return dtHelper()->parseUserDateTime(trim($value), $endOfDay ? 'end' : 'start')->setToDbTimezone();
    }

    /**
     * False for an empty value, a day that doesn't exist (2026-02-30, also as 20260230T090000Z)
     * or a time that doesn't exist (25:00, 9:61, 09:00:61). The parser would roll those over to
     * another day or hour instead of refusing them. 24:00:00, ISO 8601's end of the day, is
     * allowed.
     */
    private static function isRealDay(mixed $value): bool
    {
        if (! is_string($value) || trim($value) === '' || dtHelper()->isImpossibleDay($value)) {
            return false;
        }

        $value = trim($value);

        // The time as 9:05, 09:05:00 or the compact 090500 after the T.
        if (preg_match('/(?:^|[T\s])(\d{1,2}):(\d{1,2})(?::(\d{1,2}))?/', $value, $time) !== 1
            && preg_match('/^\d{8}T(\d{2})(\d{2})(\d{2})?/', $value, $time) !== 1) {
            return true;
        }

        [$hour, $minute, $second] = [(int) $time[1], (int) $time[2], (int) ($time[3] ?? 0)];
        if ($hour === 24 && $minute === 0 && $second === 0) {
            return true;
        }

        // date_parse() also catches what the pattern doesn't read, like a stray digit.
        return $hour < 24 && $minute < 60 && $second < 60 && date_parse($value)['error_count'] === 0;
    }
}

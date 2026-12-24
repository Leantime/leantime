<?php

namespace Leantime\Domain\Timesheets\Tools;

use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidArgumentException as UnreadableDate;
use Carbon\Exceptions\InvalidFormatException;

/**
 * The dateFrom / dateTo the timesheet tools take, as the UTC range time entries are stored in.
 */
final class TimesheetDateRange
{
    /** The error a tool returns when a date can't be read. */
    public const ERROR = 'Give dateFrom and dateTo as YYYY-MM-DD (whole days), or as ISO 8601 datetimes.';

    /**
     * A plain date (2026-12-22) is the person's whole day: from its start for dateFrom, to its
     * end for dateTo. A value with a time is used as given. Both come back in UTC.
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
     * One date as UTC. Throws one of Carbon's unreadable-date exceptions when it can't be read.
     */
    private static function parse(mixed $value, bool $endOfDay): CarbonImmutable
    {
        if (! is_string($value) || trim($value) === '' || dtHelper()->isImpossibleDay($value)) {
            throw new InvalidFormatException('Not a date');
        }

        $value = trim($value);
        $date = dtHelper()->parseUserDateTime($value);

        // Without a time, parsing adds the current time of day, which would cut the day short.
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            $date = $endOfDay ? $date->endOfDay() : $date->startOfDay();
        }

        return $date->setToDbTimezone();
    }
}

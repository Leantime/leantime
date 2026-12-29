<?php

namespace Leantime\Core\Support;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidDateException;
use Carbon\Exceptions\InvalidFormatException;
use DateTime;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Contracts\Container\BindingResolutionException;
use Leantime\Core\Configuration\Environment;
use Leantime\Core\Language;

/**
 * Class DateTimeHelper
 *
 * A helper class for working with dates and times.
 * This class should NOT contain any formatting methods. Any datetime formatting should be included into the
 * CarbonMacros class
 *
 * @mixin CarbonMacros
 */
class DateTimeHelper extends CarbonImmutable
{
    private readonly string $userTimezone;

    private readonly string $userLanguage;

    private readonly string $userDateFormat;

    private readonly string $userTimeFormat;

    private readonly string $dbTimezone;

    private readonly string $dbFormat;

    private ?CarbonImmutable $datetime;

    /**
     * Constructs a new instance of the class.
     *
     * @param  DateTimeInterface|null|string  $time  Optional. The datetime object, ISO format string, or null.
     * @param  DateTimeZone|null|string  $tz  Optional. The timezone object, timezone identifier, or null.
     *
     * @throws BindingResolutionException
     */
    public function __construct($time = null, $tz = null)
    {
        parent::__construct($time, $tz);

        // Check if our custom macros are already registered
        if (! static::hasMacro('formatDateTimeForDb')) {
            static::mixin(new CarbonMacros(
                session('usersettings.timezone') ?? app()->make(Environment::class)->defaultTimezone,
                str_replace('-', '_', session('usersettings.language') ?? app()->make(Environment::class)->language),
                session('usersettings.date_format') ?: app()->make(Language::class)->__('language.dateformat'),
                session('usersettings.time_format') ?: app()->make(Language::class)->__('language.timeformat')
            ));
        }

        // Continue with regular initialization
        $language = app()->make(Language::class);
        $config = app()->make(Environment::class);

        // These are read only for a reason
        $this->dbFormat = 'Y-m-d H:i:s';
        $this->dbTimezone = 'UTC';

        // Session is set in middleware, unlikely to not be set but just in case set defaults.
        $this->userTimezone = session('usersettings.timezone') ?? $config->defaultTimezone;
        $this->userLanguage = str_replace('-', '_', (session('usersettings.language') ?? $config->language));

        $this->userDateFormat = session('usersettings.date_format') ?: $language->__('language.dateformat');
        $this->userTimeFormat = session('usersettings.time_format') ?: $language->__('language.timeformat');
    }

    /**
     * Parses a user input date and time and returns a CarbonImmutable object.
     *
     * @param  string  $userDate  The user input date in the format specified by $this->userDateFormat.
     * @param  ?string  $userTime  The user input time in the format specified by $this->userTimeFormat.
     *                             Defaults to an empty string. Can also be one of start|end to denote start or end time of
     *                             day
     * @return CarbonImmutable The parsed date and time in user timezone as a CarbonImmutable object.
     *
     * @throws InvalidDateException
     */
    public function parseUserDateTime(string $userDate, ?string $userTime = ''): CarbonImmutable
    {
        // Initialize result variable to null
        $this->datetime = null;

        // Validate input string
        if (! $this->isValidDateString($userDate)) {
            throw new InvalidDateException(
                'The string is not a valid date time string to parse as user datetime string', $userDate
            );
        }

        try {

            // If no standard format worked, handle user format cases
            $locale = substr($this->userLanguage, 0, 2);
            $trimmedDate = trim($userDate);
            $dateFormat = $this->userDateFormat;

            // A format with day or month names ("Tue, 29 Dec 26") is read by its numbers and month.
            $namedDay = $this->dayFromNamedFormat($trimmedDate);
            if ($namedDay !== null) {
                $trimmedDate = $namedDay;
                $dateFormat = 'Y-m-d';
            }

            if ($userTime === 'start') {
                $this->datetime = CarbonImmutable::createFromLocaleFormat(
                    '!'.$dateFormat,
                    $locale,
                    $trimmedDate,
                    $this->userTimezone
                )
                    ->startOfDay();
            } elseif ($userTime === 'end') {
                $this->datetime = CarbonImmutable::createFromLocaleFormat(
                    '!'.$dateFormat,
                    $locale,
                    $trimmedDate,
                    $this->userTimezone
                )
                    ->endOfDay();
            } elseif ($userTime === '' || $userTime === null) {
                $this->datetime = CarbonImmutable::createFromLocaleFormat(
                    '!'.$dateFormat,
                    $locale,
                    $trimmedDate,
                    $this->userTimezone
                );
            } else {
                // Time fields send 24-hour time (15:30), whatever format the person reads times in.
                $timeFormat = preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', trim($userTime)) === 1 ? 'H:i' : $this->userTimeFormat;
                $this->datetime = CarbonImmutable::createFromLocaleFormat(
                    '!'.$dateFormat.' '.$timeFormat,
                    $locale,
                    trim($trimmedDate.' '.$userTime),
                    $this->userTimezone
                );
            }

            return $this->datetime;

        } catch (\Exception $e) {
            // Try standard formats first (non timezone formats are assumed user timezone)
            $standardFormat = $this->tryParseStandardFormats($userDate, $this->userTimezone);
            if ($standardFormat !== false) {
                // A bare YYYY-MM-DD with 'start' or 'end' means that day's start or end here too;
                // it would otherwise come back at noon (e.g. for an m/d/Y user) and land a day late
                // in views that round noon up. A value with a time keeps its time.
                $dateOnly = preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($userDate)) === 1;
                $this->datetime = match (true) {
                    $dateOnly && $userTime === 'start' => $standardFormat->startOfDay(),
                    $dateOnly && $userTime === 'end' => $standardFormat->endOfDay(),
                    default => $standardFormat,
                };

                return $this->datetime;
            }

            throw new InvalidFormatException('The string is not a valid date time string to parse as user datetime string', previous: $e);
        }

    }

    /**
     * Reads a date written in a format with day or month names, like "Tue, 29 Dec 26".
     *
     * The day name is skipped: day, month and year say it all. Month names are compared with those
     * of the language file, which the date picker writes, and with Carbon's, which pages print. The
     * two differ in many languages, and Carbon can't read all of its own names back.
     *
     * @return ?string The day as Y-m-d; null for a format without names, or when it can't be read.
     */
    private function dayFromNamedFormat(string $date): ?string
    {
        if (preg_match('/[MF]/', $this->userDateFormat) !== 1) {
            return null;
        }

        $pattern = '';
        foreach (mb_str_split($this->userDateFormat) as $character) {
            $pattern .= match ($character) {
                'd' => '(?<day>\d{1,2})',
                'Y' => '(?<year>\d{4})',
                'y' => '(?<year>\d{2})',
                'M', 'F' => '(?<month>.+?)',
                'D', 'l' => '.+?',
                default => preg_quote($character, '/'),
            };
        }

        if (preg_match('/^'.$pattern.'$/u', $date, $parts) !== 1 || ! isset($parts['day'], $parts['month'], $parts['year'])) {
            return null;
        }

        $day = (int) $parts['day'];
        // Two digits mean what they mean to PHP: 70 to 99 are 1970 to 1999, the others 2000 to 2069.
        $year = (int) $parts['year'];
        if (strlen($parts['year']) === 2) {
            $year += $year >= 70 ? 1900 : 2000;
        }
        $months = array_filter(range(1, 12), fn (int $month): bool => in_array(
            $this->plainName($parts['month']),
            $this->monthNames($month),
            true
        ) || $this->asPrinted($year, $month, $day) === $date);

        $month = count($months) === 1 ? (int) reset($months) : 0;

        return checkdate($month, $day, $year) ? sprintf('%04d-%02d-%02d', $year, $month, $day) : null;
    }

    /**
     * How pages print this day for the person; '' when the day doesn't exist.
     */
    private function asPrinted(int $year, int $month, int $day): string
    {
        return checkdate($month, $day, $year)
            ? CarbonImmutable::create($year, $month, $day)->locale($this->userLanguage)->translatedFormat($this->userDateFormat)
            : '';
    }

    /**
     * The names a month has in the person's language: long and short, from the language file and Carbon.
     *
     * @return array<int, string>
     */
    private function monthNames(int $month): array
    {
        $language = app()->make(Language::class);
        $carbon = CarbonImmutable::create(2000, $month, 1)->locale($this->userLanguage);

        return array_map($this->plainName(...), array_filter([
            explode(',', $language->__('language.monthNames'))[$month - 1] ?? '',
            explode(',', $language->__('language.monthNamesShort'))[$month - 1] ?? '',
            $carbon->translatedFormat('F'),
            $carbon->translatedFormat('M'),
        ]));
    }

    private function plainName(string $name): string
    {
        return rtrim(mb_strtolower(trim($name)), '.');
    }

    /**
     * Parses a database date string and returns a CarbonImmutable instance.
     *
     * @param  string  $dbDate  The date string in the database format to parse.
     * @return CarbonImmutable The parsed CarbonImmutable instance in db timezone (UTC)
     *
     * @throws InvalidDateException
     */
    public function parseDbDateTime(string $dbDate): CarbonImmutable
    {
        if (! $this->isValidDateString($dbDate)) {
            throw new InvalidDateException('The string is not a valid date time string to parse as Database string', $dbDate);
        }

        try {
            $this->datetime = CarbonImmutable::createFromFormat($this->dbFormat, $dbDate, $this->dbTimezone)->locale(
                $this->userLanguage
            );

            return $this->datetime;

        } catch (\Exception $e) {

            // Try standard formats first (non timezone formats are assumed user timezone)
            $standardFormat = $this->tryParseStandardFormats($dbDate, $this->dbTimezone);
            if ($standardFormat !== false) {
                $this->datetime = $standardFormat;

                return $this->datetime;
            }

            throw new InvalidFormatException('The string is not a valid date time string to parse as Database string', previous: $e);
        }
    }

    protected function tryParseStandardFormats($userDate, $timezone): CarbonImmutable|false
    {
        // Define standard formats to try first
        $standardFormats = [
            "Y-m-d\TH:i:sP",     // ISO 8601 with timezone offset (e.g., 2025-04-16T00:00:00-04:00)
            "Y-m-d\TH:i:s\Z",    // ISO 8601 UTC/Zulu time (e.g., 2025-04-16T00:00:00Z)
            "Y-m-d\TH:i:s.uP",   // ISO 8601 with fractional seconds, as JavaScript's toISOString() writes (e.g., 2025-04-16T00:00:00.000Z)
            "Y-m-d\TH:i:s.u",    // ISO 8601 with fractional seconds and no timezone, read in the given timezone (e.g., 2025-04-16T00:00:00.000)
            'Y-m-d H:i:s',
            DateTime::ATOM,
            DateTime::ISO8601,
            DateTime::W3C,
            "Ymd\THis\Z",    // ISO 8601 UTC/Zulu time (e.g., 20250429T110000Z) (for ical)
            "Ymd\THis",    // ISO 8601 no timezone (e.g., 20250429T110000) (for ical)
            "Y-m-d\TH:i:s",      // ISO 8601 without timezone (e.g., 2025-04-16T00:00:00)
            "Y-m-d\TH:i:se",
            'Y-m-d',
            'Y-m-d H:i',
        ];

        // Added in PHP 8.2
        if (defined('DateTime::ISO8601_EXPANDED')) {
            $standardFormats[] = DateTime::ISO8601_EXPANDED;
        }

        // Try standard formats first
        foreach ($standardFormats as $format) {
            try {

                // If dates provided don't timezone informaiton, we assume it's in user datetime
                if ($format === 'Y-m-d') {
                    return CarbonImmutable::createFromFormat($format, $userDate, $timezone)->midDay();
                }

                // A literal Z means UTC (20250429T110000Z); without this it was read in $timezone.
                return CarbonImmutable::createFromFormat($format, $userDate, str_ends_with($format, '\Z') ? 'UTC' : $timezone);
            } catch (\Exception) {
                // Continue to next format
            }
        }

        return false;

    }

    /**
     * Parses a user 24-hour time string and returns a CarbonImmutable instance.
     *
     * @param  string  $local24Time  The 24-hour time string to parse.
     * @return CarbonImmutable The parsed CarbonImmutable instance in the user's timezone
     */
    public function parseUser24hTime(string $local24Time): CarbonImmutable
    {
        $this->datetime = CarbonImmutable::createFromFormat('!H:i', $local24Time, $this->userTimezone);

        return $this->datetime;
    }

    /**
     * Parses a database 24-hour time string and returns a CarbonImmutable instance.
     *
     * @param  string  $db24Time  The 24-hour time string to parse.
     * @return CarbonImmutable The parsed CarbonImmutable instance in the database timezone (UTC)
     */
    public function parseDb24hTime(string $db24Time): CarbonImmutable
    {
        $this->datetime = CarbonImmutable::createFromFormat('!H:i', $db24Time, $this->dbTimezone);

        return $this->datetime;
    }

    /**
     * Returns the current date and time based on the user's timezone and language.
     *
     * @return CarbonImmutable The current date and time in the user's timezone and language.
     */
    public function userNow(): CarbonImmutable
    {
        return CarbonImmutable::now($this->userTimezone)->locale($this->userLanguage);
    }

    /**
     * Returns the current date and time in the database timezone as a CarbonImmutable instance.
     *
     * @return CarbonImmutable The current date and time in the database timezone (UTC) as a CarbonImmutable instance.
     */
    public function dbNow(): CarbonImmutable
    {
        return CarbonImmutable::now($this->dbTimezone)->locale($this->userLanguage);
    }

    /**
     * Sets the CarbonImmutable date for the current instance.
     *
     * @param  CarbonImmutable|Carbon  $date  The CarbonImmutable or Carbon instance to set the date.
     * @return string|CarbonImmutable|false
     */
    public function setCarbonDate(CarbonImmutable|Carbon $date): string|CarbonImmutable|bool
    {
        return $this->datetime = CarbonImmutable::create($date)->locale($this->userLanguage);
    }

    /**
     * True when a value names a day that doesn't exist, like 2026-02-30 or 02/30/2026 for an m/d/Y
     * user. The parser would otherwise roll it over to another day (March 2) without saying so.
     * Values that aren't dates at all return false: the parser reports those itself.
     */
    public function isImpossibleDay(string $value): bool
    {
        $value = trim($value);

        // Anything that starts with a YYYY-MM-DD day (a plain date, ISO 8601 or a stored timestamp),
        // or with the compact YYYYMMDDT form iCal uses (20260230T090000Z).
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:$|[T ])/', $value, $day) === 1
            || preg_match('/^(\d{4})(\d{2})(\d{2})T/', $value, $day) === 1) {
            return ! checkdate((int) $day[2], (int) $day[3], (int) $day[1]);
        }

        $parsed = date_parse_from_format($this->userDateFormat, $value);

        // Only a value that fits the user's format but names no real day.
        return $parsed['error_count'] === 0 && $parsed['warning_count'] > 0;
    }

    /**
     * isValidDateString - checks if a given string is a valid date and time string
     *
     * @param  ?string  $dateTimeString  The date and time string to be validated
     * @return bool Returns true if the string is a valid string that is worth sending to a parser, false otherwise
     */
    public function isValidDateString(?string $dateTimeString): bool
    {
        return empty($dateTimeString) === false
            && $dateTimeString !== '1969-12-31 00:00:00'
            && $dateTimeString !== '0000-00-00 00:00:00';
    }
}

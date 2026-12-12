<?php

namespace Leantime\Core\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Leantime\Core\Language;

/**
 * Class CarbonMacros
 *
 * This class provides macros for formatting date and time using the Carbon library.
 * Class is being loaded via mixins and then available to the Carbon object
 *
 * @property string $userTimezone The user's timezone
 * @property string $userLanguage The user's language
 * @property string $userDateFormat The user's date format
 * @property string $userTimeFormat The user's time format
 * @property string $dbTimezone The database timezone
 * @property string $dbFormat The database format
 *
 * @method static CarbonImmutable this()
 */
class CarbonMacros
{
    /**
     * Constructor method for creating a new instance of the class.
     *
     * @param  string  $userTimezone  The user's preferred timezone.
     * @param  string  $userLanguage  The user's preferred language.
     * @param  string  $userDateFormat  The user's preferred date format.
     * @param  string  $userTimeFormat  The user's preferred time format.
     * @param  string  $dbFormat  The format to be used for database storage.
     * @param  string  $dbTimezone  The timezone to be used for database storage.
     * @return void
     */
    public function __construct(
        public string $userTimezone = '',
        public string $userLanguage = '',
        public string $userDateFormat = '',
        public string $userTimeFormat = '',
        public string $dbFormat = 'Y-m-d H:i:s',
        public string $dbTimezone = 'UTC'
    ) {

        if ($userLanguage == 'nl_NL') {
            $language = app()->make(Language::class);
            $translator = \Carbon\Translator::get('nl_NL');
            $translator->setTranslations([
                'weekdays_short' => explode(',', $language->__('language.dayNamesShort')),
                'weekdays_min' => explode(',', $language->__('language.dayNamesMin')),
                'months_short' => explode(',', $language->__('language.monthNamesShort')),
                'mmm_suffix' => '',
            ]);
            $translator = \Carbon\Translator::get('nl');
            $translator->setTranslations([
                'weekdays_short' => explode(',', $language->__('language.dayNamesShort')),
                'weekdays_min' => explode(',', $language->__('language.dayNamesMin')),
                'months_short' => explode(',', $language->__('language.monthNamesShort')),
                'mmm_suffix' => '',
            ]);
        }

    }

    /**
     * Formats the current date for the user based on the user's timezone,
     * language, and date format.
     *
     * Pass a {@see UserLocale} to format it for someone other than the signed-in user.
     *
     * @return \Closure Returns a closure that accepts an optional UserLocale and returns
     *                  the formatted date as per the user's settings.
     */
    public function formatDateForUser(): \Closure
    {
        $mixin = $this;

        return function (?UserLocale $for = null) use ($mixin): string {
            return self::this()
                ->locale($for?->carbonLocale() ?? $mixin->userLanguage)
                ->setTimezone($for->timezone ?? $mixin->userTimezone)
                ->translatedFormat($for->dateFormat ?? $mixin->userDateFormat);
        };
    }

    /**
     * Formats the current time for the user based on the user's timezone,
     * language, and time format.
     *
     * Pass a {@see UserLocale} to format it for someone other than the signed-in user.
     *
     * @return \Closure Returns a closure that accepts an optional UserLocale and returns
     *                  the formatted time as per the user's settings.
     */
    public function formatTimeForUser(): \Closure
    {
        $mixin = $this;

        return function (?UserLocale $for = null) use ($mixin): string {
            return self::this()
                ->setTimezone($for->timezone ?? $mixin->userTimezone)
                ->locale($for?->carbonLocale() ?? $mixin->userLanguage)
                ->translatedFormat($for->timeFormat ?? $mixin->userTimeFormat);
        };
    }

    /**
     * The day as people say it, in the user's timezone and language: "Fri, Nov 28", with the
     * year when it isn't this year ("Sat, Jan 9, 2027"). For notifications, where "11/28/2026"
     * is harder to read at a glance.
     *
     * Pass a {@see UserLocale} to format it for someone other than the signed-in user, and
     * `$now` to fix "this year" (tests).
     *
     * @return \Closure Returns a closure that accepts an optional UserLocale and reference time.
     */
    public function formatFriendlyDateForUser(): \Closure
    {
        $mixin = $this;

        return function (?UserLocale $for = null, ?CarbonInterface $now = null) use ($mixin): string {
            $timezone = $for->timezone ?? $mixin->userTimezone;
            $date = self::this()->setTimezone($timezone)->locale($for?->carbonLocale() ?? $mixin->userLanguage);
            $today = CarbonImmutable::instance($now ?? CarbonImmutable::now())->setTimezone($timezone);

            return $date->year === $today->year
                ? $date->isoFormat('ddd, MMM D')
                : $date->isoFormat('ddd, MMM D, YYYY');
        };
    }

    /**
     * A moment as people say it, relative to now, in the user's timezone, language and time
     * format: the time alone today ("4:02 PM"), "Yesterday 4:02 PM", the weekday within the last
     * week ("Saturday 21:00"), else the day and time ("Fri, Nov 14, 4:02 PM").
     *
     * Pass a {@see UserLocale} to format it for someone other than the signed-in user, and
     * `$now` to fix the reference time (tests).
     *
     * @return \Closure Returns a closure that accepts an optional UserLocale and reference time.
     */
    public function formatFriendlyDateTimeForUser(): \Closure
    {
        $mixin = $this;

        return function (?UserLocale $for = null, ?CarbonInterface $now = null) use ($mixin): string {
            $timezone = $for->timezone ?? $mixin->userTimezone;
            $at = self::this()->setTimezone($timezone)->locale($for?->carbonLocale() ?? $mixin->userLanguage);
            $today = CarbonImmutable::instance($now ?? CarbonImmutable::now())->setTimezone($timezone);
            $time = $at->translatedFormat($for->timeFormat ?? $mixin->userTimeFormat);

            // Calendar days, not 24-hour periods; rounded, since a day with a DST change is 23 or 25 hours.
            $days = (int) round($at->startOfDay()->diffInDays($today->startOfDay(), false));

            if ($days === 0) {
                return $time;
            }
            if ($days === 1) {
                // Carbon's own word, in the user's language ("Yesterday", "Gestern", "Hier").
                $yesterday = (string) $at->translate('diff_yesterday');

                return mb_strtoupper(mb_substr($yesterday, 0, 1)).mb_substr($yesterday, 1).' '.$time;
            }
            if ($days > 1 && $days < 7) {
                return $at->isoFormat('dddd').' '.$time;
            }

            return $at->formatFriendlyDateForUser($for, $today).', '.$time;
        };
    }

    /**
     * Formats the current time for the user based on the user's timezone,
     * language, and time format.
     *
     * @return \Closure Returns a closure that accepts no arguments and returns
     *                  the formatted time as per the user's settings.
     */
    public function format24HTimeForUser(): \Closure
    {
        $mixin = $this;

        return function () use ($mixin): string {
            return self::this()
                ->setTimezone($mixin->userTimezone)
                ->locale($mixin->userLanguage)
                ->translatedFormat('H:i');
        };
    }

    /**
     * Formats the current date and time for storing in the database based on
     * the database timezone, user language, and database format.
     *
     * @return \Closure Returns a closure that accepts no arguments and returns
     *                  the formatted date and time as per the database settings.
     */
    public function formatDateTimeForDb(): \Closure
    {
        $mixin = $this;

        return function () use ($mixin): string {
            return self::this()
                ->setTimezone($mixin->dbTimezone)
                ->locale($mixin->userLanguage)
                ->format($mixin->dbFormat);
        };
    }

    /**
     * Sets the current timezone and locale to the user's timezone and language.
     *
     * @return \Closure Returns a closure that accepts no arguments and sets the
     *                  timezone and locale to the user's settings.
     */
    public function setToUserTimezone(): \Closure
    {
        $mixin = $this;

        return function () use ($mixin): CarbonImmutable {
            return self::this()
                ->setTimezone($mixin->userTimezone)
                ->locale($mixin->userLanguage);
        };
    }

    /**
     * Sets the timezone of the current datetime object to the database timezone
     * and sets the locale to the user's language.
     *
     * @return \Closure Returns a closure that accepts no arguments and returns the
     *                  current datetime object with the timezone and locale set.
     */
    public function setToDbTimezone(): \Closure
    {
        $mixin = $this;

        return function () use ($mixin): CarbonImmutable {
            return self::this()
                ->setTimezone($mixin->dbTimezone)
                ->locale($mixin->userLanguage);
        };
    }
}

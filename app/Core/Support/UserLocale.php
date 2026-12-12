<?php

namespace Leantime\Core\Support;

/**
 * One person's date and time settings: their timezone, language and the formats they chose
 * (or their language's defaults).
 *
 * The date macros ({@see CarbonMacros}) use the signed-in user's settings. Pass one of these to
 * format a date for someone else, e.g. each reader of an email built in a background job:
 * `$date->formatDateForUser($reader)`. Build it with {@see UserLocales::forUser()}.
 */
final class UserLocale
{
    /**
     * @param  string  $timezone  An identifier PHP accepts, e.g. 'Europe/Berlin'.
     * @param  string  $language  Leantime's form, e.g. 'de-DE'.
     * @param  string  $dateFormat  A PHP date format, e.g. 'd.m.Y'.
     * @param  string  $timeFormat  A PHP date format, e.g. 'H:i'.
     */
    public function __construct(
        public readonly string $timezone,
        public readonly string $language,
        public readonly string $dateFormat,
        public readonly string $timeFormat,
    ) {}

    /** The language in the form Carbon's translations use: 'de-DE' → 'de_DE'. */
    public function carbonLocale(): string
    {
        return str_replace('-', '_', $this->language);
    }
}

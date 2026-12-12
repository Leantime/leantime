<?php

namespace Leantime\Domain\Connector\Services;

use Carbon\CarbonImmutable;

/**
 * Reads the dates and times of an import file, the same way for the check step and the import.
 */
class ImportDates
{
    /** Time formats that name their own timezone, with the timezone a Z stands for (null: the offset in the value). */
    private const ZONED_FORMATS = [
        'Y-m-d\TH:i:s\Z' => 'UTC',
        'Y-m-d\TH:i:s.u\Z' => 'UTC',
        'Y-m-d\TH:i\Z' => 'UTC',
        'Ymd\THis\Z' => 'UTC',
        'Y-m-d\TH:i:sP' => null,
        'Y-m-d\TH:i:s.uP' => null,
        'Y-m-d\TH:iP' => null,
    ];

    /**
     * Reads a date or time from the file. A time that names its own timezone
     * (2026-11-25T09:00:00Z, 20261125T090000Z, 2026-11-25T09:00:00+02:00) is read in that
     * timezone and returned in the person's, so 09:00 UTC stays 09:00 UTC. Anything else is
     * read in the person's timezone and format, as they would type it.
     *
     * The shared date helper reads a trailing Z as a letter, in the person's timezone (#4137),
     * so zoned times are read here before falling back to it.
     *
     * An impossible date or time (2026-02-31T09:00Z, 2026-02-31 09:00, 2026-11-25 25:00) is
     * refused, not rolled over to the next month or day, so the check step flags it for
     * correction.
     *
     * @throws \Exception When the value isn't a date.
     */
    public function parse(string $value): CarbonImmutable
    {
        $value = trim($value);
        $userTimezone = dtHelper()->userNow()->getTimezone();

        foreach (self::ZONED_FORMATS as $format => $timezone) {
            try {
                $date = CarbonImmutable::createFromFormat('!'.$format, $value, $timezone);
            } catch (\Exception $e) {
                continue;
            }

            if (! $date instanceof CarbonImmutable) {
                continue;
            }

            $this->refuseRolledOver($value);

            return $date->setTimezone($userTimezone);
        }

        $date = dtHelper()->parseUserDateTime($value);
        $this->refuseRolledOver($value);

        return $date;
    }

    /**
     * Refuses a value the last parse only accepted with a warning: the parser rolls 31 February
     * over to 3 March, and hour 25 over to the next day, and only warns about it.
     *
     * @throws \InvalidArgumentException When the value isn't a real date or time.
     */
    private function refuseRolledOver(string $value): void
    {
        // false when the last parse had nothing to report.
        $errors = CarbonImmutable::getLastErrors() ?: [];
        if (! empty($errors['warnings'] ?? [])) {
            throw new \InvalidArgumentException('Not a real date: '.$value);
        }
    }
}

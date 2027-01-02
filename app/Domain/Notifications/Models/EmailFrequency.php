<?php

namespace Leantime\Domain\Notifications\Models;

use Carbon\CarbonInterval;
use Leantime\Domain\Queue\Workers\EmailWorker;

/**
 * How long Leantime waits between two update emails: the choices the settings pages offer, and
 * what a stored value means. {@see EmailWorker} decides with it, the pages show it.
 */
final class EmailFrequency
{
    /** Seconds => label. */
    public const CHOICES = [
        60 => 'label.1min',
        300 => 'label.5min',
        900 => 'label.15min',
        1800 => 'label.30min',
        3600 => 'label.1h',
        10800 => 'label.3h',
        21600 => 'label.6h',
        43200 => 'label.12h',
        86400 => 'label.24h',
        172800 => 'label.48h',
        604800 => 'label.1w',
    ];

    /** The shortest wait the company page offers. */
    public const COMPANY_MINIMUM = 300;

    /** What "6 hours" was stored as by mistake (it is 10 hours). No page ever offered 10 hours. */
    private const OLD_SIX_HOURS = 36000;

    /**
     * A stored or submitted wait in seconds, 0 when nothing was chosen.
     *
     * "6 hours" saved with the old number reads as 6 hours, and is stored right with the next save.
     */
    public static function seconds(mixed $stored): int
    {
        $seconds = is_scalar($stored) ? max(0, (int) $stored) : 0;

        return $seconds === self::OLD_SIX_HOURS ? 21600 : $seconds;
    }

    /**
     * The choices from a shortest wait up.
     *
     * @return array<int, string> Seconds => label.
     */
    public static function choicesFrom(int $minimum): array
    {
        return array_filter(self::CHOICES, fn (int $seconds): bool => $seconds >= $minimum, ARRAY_FILTER_USE_KEY);
    }

    /**
     * The words for a wait, also for one no page offers (set through the API).
     */
    public static function label(int $seconds): string
    {
        return isset(self::CHOICES[$seconds])
            ? (string) __(self::CHOICES[$seconds])
            : CarbonInterval::seconds($seconds)->cascade()->forHumans();
    }
}

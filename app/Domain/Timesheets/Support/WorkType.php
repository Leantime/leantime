<?php

declare(strict_types=1);

namespace Leantime\Domain\Timesheets\Support;

/**
 * Reads the type of work stored on a time entry.
 *
 * Entries saved before unknown types were refused can hold something that isn't in the list of
 * types: the type's label ("label.development", from the Add Time page) or a name an API caller
 * made up. A label reads as its type, anything else as General, billable. The stored value stays.
 */
final class WorkType
{
    public const DEFAULT = 'GENERAL_BILLABLE';

    /**
     * The type an entry is shown as.
     *
     * @param  mixed  $stored  The type stored on the entry.
     * @param  array<string, string>  $kinds  Language keys by type (Timesheets::getLoggableHourTypes()).
     */
    public static function shownAs(mixed $stored, array $kinds): string
    {
        if (is_string($stored) && isset($kinds[$stored])) {
            return $stored;
        }

        $type = array_search($stored, $kinds, true);

        return $type === false ? self::DEFAULT : $type;
    }

    /**
     * The language key of the type an entry is shown as.
     *
     * @param  mixed  $stored  The type stored on the entry.
     * @param  array<string, string>  $kinds  Language keys by type (Timesheets::getLoggableHourTypes()).
     */
    public static function label(mixed $stored, array $kinds): string
    {
        return $kinds[self::shownAs($stored, $kinds)];
    }
}

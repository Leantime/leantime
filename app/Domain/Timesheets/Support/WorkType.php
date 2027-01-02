<?php

declare(strict_types=1);

namespace Leantime\Domain\Timesheets\Support;

/**
 * Reads the type of work stored on a time entry.
 *
 * Entries saved before unknown types were refused can hold something that isn't in the list of
 * types: the type's label ("label.development", from the Add Time page) or a name an API caller
 * made up. A label reads as its type, anything else as General, billable. Upper and lower case
 * read the same, as they do in a MySQL database. The stored value stays.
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
        return self::find($stored, $kinds) ?? self::DEFAULT;
    }

    /**
     * The type a stored type or label stands for, whatever its case. Null when there is none.
     *
     * @param  mixed  $stored  The type stored on the entry.
     * @param  array<string, string>  $kinds  Language keys by type (Timesheets::getLoggableHourTypes()).
     */
    public static function find(mixed $stored, array $kinds): ?string
    {
        if (! is_string($stored)) {
            return null;
        }

        $stored = strtolower($stored);
        foreach ($kinds as $type => $label) {
            if ($stored === strtolower($type) || $stored === strtolower($label)) {
                return $type;
            }
        }

        return null;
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

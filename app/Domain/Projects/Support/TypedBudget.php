<?php

namespace Leantime\Domain\Projects\Support;

use Leantime\Domain\Connector\Services\Connector;

/**
 * Budget amounts as people type them: "12,500", "$12,500.00", "12.500,50 €", "12'500".
 */
final class TypedBudget
{
    /** The largest whole number the budget cost column holds. */
    private const LARGEST_COST = 2147483647;

    /**
     * The budget cost in whole units, 0 when nothing was typed, null when it isn't a number.
     */
    public static function cost(mixed $typed): ?int
    {
        $number = self::number($typed);
        if ($number === null) {
            return null;
        }

        $cost = round((float) $number);

        return abs($cost) <= self::LARGEST_COST ? (int) $cost : null;
    }

    /**
     * The budget hours as a plain decimal, '' when nothing was typed, null when it isn't a number.
     *
     * The form sends the saved hours back when nobody touched them. A saved 37.125 is then no typed
     * 37,125, and older text that isn't a number doesn't stop the rest of the page from being saved.
     *
     * @param  mixed  $saved  The hours the project has now
     */
    public static function hours(mixed $typed, mixed $saved = null): ?string
    {
        $hours = self::number($typed);
        $untouched = is_scalar($typed) && is_scalar($saved) && trim((string) $typed) === trim((string) $saved);

        return $untouched && ($hours === null || is_numeric($saved)) ? (string) $saved : $hours;
    }

    private static function number(mixed $typed): ?string
    {
        $text = trim(is_scalar($typed) ? (string) $typed : '');
        if ($text === '') {
            return '';
        }

        // A currency sign or a code like EUR, before or after the amount, and Swiss apostrophes.
        $text = preg_replace('/^(-?)\s*(?:\p{Sc}|\b[A-Z]{3}\b)\s*|\s*(?:\p{Sc}|\b[A-Z]{3}\b)$/u', '$1', $text) ?? $text;
        $text = preg_replace("/(?<=\d)['’](?=\d{3})/u", '', $text) ?? $text;

        // One separator before exactly three digits groups thousands: nobody budgets 12.500 as twelve and a half.
        if (preg_match('/^-?[1-9]\d{0,2}[.,]\d{3}$/', $text) === 1) {
            return str_replace([',', '.'], '', $text);
        }

        return Connector::normalisedNumber($text);
    }
}

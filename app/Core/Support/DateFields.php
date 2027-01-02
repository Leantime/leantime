<?php

namespace Leantime\Core\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Leantime\Core\Exceptions\ValidationException;

/**
 * Dates a caller sends to a service, as the database stores them.
 */
final class DateFields
{
    /**
     * The given date fields in UTC, in the database format. They arrive in the caller's timezone,
     * as a plain day (that day in the caller's timezone, from its start or up to its end) or as a
     * date and time, with or without an offset. An empty value clears the date and is passed on as
     * it is; a field that isn't sent stays out.
     *
     * @param  array<string, mixed>  $values  The values sent.
     * @param  array<string, 'start'|'end'>  $edges  Field name => the edge of the day a plain day means.
     * @return array<string, mixed> The values with those dates in the database format.
     *
     * @throws ValidationException When a date can't be read or isn't a real day.
     */
    public static function forDb(array $values, array $edges): array
    {
        foreach ($edges as $field => $edge) {
            $value = $values[$field] ?? null;
            if ($value === null || $value === '') {
                continue;
            }

            if ($value instanceof CarbonInterface) {
                $values[$field] = $value->toImmutable()->formatDateTimeForDb();

                continue;
            }

            try {
                if (! is_string($value)) {
                    throw new \InvalidArgumentException('Not a string.');
                }
                $parsed = dtHelper()->parseUserDateTime(trim($value), $edge);
            } catch (\Throwable $e) {
                $message = "{$field} is not a date. Use YYYY-MM-DD or ISO 8601.";
                throw new ValidationException([$field => [$message]], $message, $e);
            }

            // The parser rolls a day that doesn't exist (Feb 31) over to another day and only
            // warns about it; refuse it rather than save a day nobody asked for.
            if ((CarbonImmutable::getLastErrors()['warning_count'] ?? 0) > 0) {
                $message = "{$field} is not a real day: {$value}.";
                throw new ValidationException([$field => [$message]], $message);
            }

            $values[$field] = $parsed->formatDateTimeForDb();
        }

        return $values;
    }
}

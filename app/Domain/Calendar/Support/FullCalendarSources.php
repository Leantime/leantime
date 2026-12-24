<?php

namespace Leantime\Domain\Calendar\Support;

/**
 * A user's calendar as FullCalendar event sources (https://fullcalendar.io/docs/event-source-object).
 */
class FullCalendarSources
{
    /**
     * Leantime's entries as one source, followed by one source per subscribed external calendar.
     * Calendars a plugin manages bring their own events and are left out, as on the full calendar.
     *
     * @param  array<int, array<string, mixed>>  $calendarEntries  As returned by Calendar::getCalendar().
     * @param  array<int, array<string, mixed>>  $externalCalendars  As returned by Calendar::getMyExternalCalendars().
     * @return array<int, array<string, mixed>>
     */
    public static function from(array $calendarEntries, array $externalCalendars): array
    {
        $sources = [['events' => array_map(self::event(...), array_values($calendarEntries))]];

        foreach ($externalCalendars as $externalCalendar) {
            if (! empty($externalCalendar['managedByPlugin'])) {
                continue;
            }

            $sources[] = [
                'url' => BASE_URL.'/calendar/externalCal/'.(int) $externalCalendar['id'],
                'format' => 'ics',
                'color' => (string) $externalCalendar['colorClass'],
                'editable' => false,
            ];
        }

        return $sources;
    }

    /**
     * One entry (personal event or dated To-Do) as a FullCalendar event.
     *
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    private static function event(array $entry): array
    {
        $isCalendarEvent = ($entry['eventType'] ?? '') === 'calendar';
        $color = $entry['backgroundColor'] ?? 'var(--accent2)';

        $event = [
            'title' => (string) $entry['title'],
            'start' => format($entry['dateFrom'])->jsTimestamp(),
            'allDay' => ($entry['allDay'] ?? false) === true,
            'backgroundColor' => $color,
            'borderColor' => $entry['borderColor'] ?? $color,
            // What calendarController.js saves when the entry is moved (spelled as there).
            'enitityType' => $isCalendarEvent ? 'event' : 'ticket',
            'enitityId' => (int) $entry['id'],
            // Shown with the title on hover.
            'projectName' => $isCalendarEvent ? '' : (string) ($entry['projectName'] ?? ''),
            // The hash router opens the dialog on top of whatever page is showing.
            'url' => $isCalendarEvent
                ? '#/calendar/editEvent/'.(int) $entry['id']
                : '#/tickets/showTicket/'.(int) $entry['id'].'?projectId='.(int) ($entry['projectId'] ?? 0),
        ];

        if (isset($entry['dateTo'])) {
            $event['end'] = format($entry['dateTo'])->jsTimestamp();
        }

        return $event;
    }
}

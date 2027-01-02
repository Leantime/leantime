<?php

namespace Leantime\Domain\Calendar\Support;

use Carbon\CarbonImmutable;

/**
 * A user's calendar as FullCalendar event sources (https://fullcalendar.io/docs/event-source-object).
 */
class FullCalendarSources
{
    /**
     * The dates a calendar gets with the page: this month and a little more on both sides, so every
     * day of a month view has its entries. It asks for other dates when someone moves there.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable} First and last moment, in the user's timezone.
     */
    public static function firstDates(): array
    {
        $month = dtHelper()->userNow()->startOfMonth();

        return [$month->subDays(7), $month->addMonth()->addDays(14)];
    }

    /**
     * Leantime's entries as a source that calendarController.js (entrySource) fills up: the entries of
     * the first dates, and which dates those are.
     *
     * @param  array<int, array<string, mixed>>  $calendarEntries  Calendar::getCalendar() for the first dates.
     * @param  array{0: CarbonImmutable, 1: CarbonImmutable}  $firstDates  See {@see firstDates()}.
     * @param  bool  $hideDone  Whether done to-dos are left out, also of the dates loaded later.
     * @return array<string, mixed>
     */
    public static function entries(array $calendarEntries, array $firstDates, bool $hideDone = false): array
    {
        return [
            'events' => self::events($calendarEntries),
            'loadedFrom' => $firstDates[0]->getTimestampMs(),
            'loadedUntil' => $firstDates[1]->getTimestampMs(),
            'hideDone' => $hideDone,
        ];
    }

    /**
     * Entries as FullCalendar events.
     *
     * @param  array<int, array<string, mixed>>  $calendarEntries  As returned by Calendar::getCalendar().
     * @return array<int, array<string, mixed>>
     */
    public static function events(array $calendarEntries): array
    {
        return array_map(self::event(...), array_values($calendarEntries));
    }

    /**
     * Leantime's entries as one source, followed by one source per subscribed external calendar.
     *
     * @param  array<string, mixed>  $entries  See {@see entries()}.
     * @param  array<int, array<string, mixed>>  $externalCalendars  As returned by Calendar::getMyExternalCalendars().
     * @return array<int, array<string, mixed>>
     */
    public static function from(array $entries, array $externalCalendars): array
    {
        $sources = [$entries];

        foreach ($externalCalendars as $externalCalendar) {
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
            'dateContext' => (string) ($entry['dateContext'] ?? ''),
            // Shown with the title on hover.
            'projectName' => $isCalendarEvent ? '' : (string) ($entry['projectName'] ?? ''),
            // What a month view shows: a day is too narrow for the whole title.
            'headline' => $isCalendarEvent ? '' : (string) ($entry['headline'] ?? ''),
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

<?php

namespace Unit\app\Domain\Calendar\Support;

use Leantime\Domain\Calendar\Support\FullCalendarSources;
use Unit\TestCase;

/**
 * The side calendar's data: personal events, dated To-Dos and subscribed calendars.
 */
class FullCalendarSourcesTest extends TestCase
{
    public function test_events_and_todos_open_their_own_dialog(): void
    {
        [$leantime] = FullCalendarSources::from([
            ['id' => 5, 'eventType' => 'calendar', 'title' => 'Dentist', 'dateFrom' => '2026-12-24 09:00:00', 'dateTo' => '2026-12-24 10:00:00', 'allDay' => false],
            ['id' => 9, 'eventType' => 'ticket', 'title' => 'Order supplies', 'dateFrom' => '2026-12-24 11:00:00', 'projectId' => 3, 'projectName' => 'Food Pantry', 'allDay' => true, 'backgroundColor' => '#123456'],
        ], []);

        [$event, $todo] = $leantime['events'];

        $this->assertSame('#/calendar/editEvent/5', $event['url']);
        $this->assertSame(['event', 5], [$event['enitityType'], $event['enitityId']]);
        $this->assertSame('', $event['projectName']);
        $this->assertFalse($event['allDay']);
        $this->assertSame(3600 * 1000, $event['end'] - $event['start']);

        $this->assertSame('#/tickets/showTicket/9?projectId=3', $todo['url']);
        $this->assertSame(['ticket', 9], [$todo['enitityType'], $todo['enitityId']]);
        $this->assertSame('Food Pantry', $todo['projectName']);
        $this->assertTrue($todo['allDay']);
        $this->assertSame('#123456', $todo['borderColor']);
        $this->assertArrayNotHasKey('end', $todo);
    }

    public function test_subscribed_calendars_are_sources_unless_a_plugin_brings_their_events(): void
    {
        $sources = FullCalendarSources::from([], [
            ['id' => 7, 'colorClass' => '#ff0000'],
            ['id' => 8, 'colorClass' => '#00ff00', 'managedByPlugin' => true],
        ]);

        $this->assertCount(2, $sources);
        $this->assertStringEndsWith('/calendar/externalCal/7', $sources[1]['url']);
        $this->assertSame('ics', $sources[1]['format']);
        $this->assertFalse($sources[1]['editable']);
    }
}

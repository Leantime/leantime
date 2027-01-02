<?php

namespace Unit\app\Domain\Calendar\Support;

use Carbon\CarbonImmutable;
use Leantime\Core\Support\DateTimeHelper;
use Leantime\Domain\Calendar\Support\FullCalendarSources;
use Unit\TestCase;

/**
 * The side calendar's data: personal events, dated To-Dos and subscribed calendars.
 */
class FullCalendarSourcesTest extends TestCase
{
    public function test_events_and_todos_open_their_own_dialog(): void
    {
        [$event, $todo] = FullCalendarSources::events([
            ['id' => 5, 'eventType' => 'calendar', 'title' => 'Dentist', 'dateFrom' => '2026-12-24 09:00:00', 'dateTo' => '2026-12-24 10:00:00', 'allDay' => false],
            ['id' => 9, 'eventType' => 'ticket', 'dateContext' => 'due', 'title' => 'Due To-Do: Order supplies (New)', 'headline' => 'Order supplies', 'dateFrom' => '2026-12-24 11:00:00', 'projectId' => 3, 'projectName' => 'Food Pantry', 'allDay' => true, 'backgroundColor' => '#123456'],
        ]);

        $this->assertSame('#/calendar/editEvent/5', $event['url']);
        $this->assertSame(['event', 5], [$event['enitityType'], $event['enitityId']]);
        $this->assertSame('', $event['projectName']);
        $this->assertSame('', $event['headline']);
        $this->assertFalse($event['allDay']);
        $this->assertSame(3600 * 1000, $event['end'] - $event['start']);

        $this->assertSame('#/tickets/showTicket/9?projectId=3', $todo['url']);
        $this->assertSame(['ticket', 9, 'due'], [$todo['enitityType'], $todo['enitityId'], $todo['dateContext']]);
        $this->assertSame('Food Pantry', $todo['projectName']);
        $this->assertSame(['Due To-Do: Order supplies (New)', 'Order supplies'], [$todo['title'], $todo['headline']]);
        $this->assertTrue($todo['allDay']);
        $this->assertSame('#123456', $todo['borderColor']);
        $this->assertArrayNotHasKey('end', $todo);
    }

    /**
     * A month view shows up to six weeks: every day of it has its entries before anything else loads.
     */
    public function test_the_first_dates_cover_every_day_of_a_month_view(): void
    {
        session(['usersettings.timezone' => 'America/Los_Angeles']);
        app()->forgetInstance(DateTimeHelper::class);

        foreach (['2026-12-25', '2027-02-10', '2028-02-29', '2027-03-20'] as $today) {
            CarbonImmutable::setTestNow($today.' 20:00:00');
            [$from, $until] = FullCalendarSources::firstDates();
            $month = dtHelper()->userNow()->startOfMonth();

            // A grid starts at most six days before the 1st and is 42 days long.
            $this->assertLessThanOrEqual($month->subDays(6), $from, $today);
            $this->assertGreaterThanOrEqual($month->addDays(42), $until, $today);
        }

        CarbonImmutable::setTestNow();
        app()->forgetInstance(DateTimeHelper::class);
        $entries = FullCalendarSources::entries([], [$from, $until], hideDone: true);
        $this->assertSame([[], $from->getTimestampMs(), $until->getTimestampMs(), true], array_values($entries));
    }

    public function test_subscribed_calendars_are_read_only_sources(): void
    {
        $sources = FullCalendarSources::from(['events' => []], [
            ['id' => 7, 'colorClass' => '#ff0000'],
        ]);

        $this->assertCount(2, $sources);
        $this->assertStringEndsWith('/calendar/externalCal/7', $sources[1]['url']);
        $this->assertSame('ics', $sources[1]['format']);
        $this->assertFalse($sources[1]['editable']);
    }
}

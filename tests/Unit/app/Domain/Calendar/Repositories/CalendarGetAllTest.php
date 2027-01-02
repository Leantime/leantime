<?php

namespace Unit\app\Domain\Calendar\Repositories;

use Illuminate\Database\SQLiteConnection;
use Leantime\Domain\Calendar\Repositories\Calendar;
use Unit\TestCase;

/**
 * Calendar::getAll() returns one user's own events.
 *
 * It filtered on `userId >= :userId`, so a user's calendar also held the events of every user with
 * a higher id. That feed backs My Calendar, the dashboard calendar, CalDAV sync and the MCP
 * calendar tools. With no user id it returned every user's events.
 *
 * Runs against a real in-memory SQLite database.
 */
final class CalendarGetAllTest extends TestCase
{
    private Calendar $calendar;

    private SQLiteConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();

        $connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $connection->statement('CREATE TABLE zp_calendar (
            id INTEGER PRIMARY KEY, userId INTEGER, dateFrom TEXT NULL, dateTo TEXT NULL,
            description TEXT, allDay TEXT
        )');
        $connection->table('zp_calendar')->insert([
            ['id' => 1, 'userId' => 2, 'dateFrom' => '2026-11-10 09:00:00', 'dateTo' => '2026-11-10 10:00:00', 'description' => 'Own event', 'allDay' => 'false'],
            ['id' => 2, 'userId' => 3, 'dateFrom' => '2026-11-10 11:00:00', 'dateTo' => '2026-11-10 12:00:00', 'description' => 'Higher id: doctor appointment', 'allDay' => 'false'],
            ['id' => 3, 'userId' => 1, 'dateFrom' => '2026-11-10 13:00:00', 'dateTo' => '2026-11-10 14:00:00', 'description' => 'Lower id', 'allDay' => 'false'],
            ['id' => 4, 'userId' => 2, 'dateFrom' => null, 'dateTo' => null, 'description' => 'No date', 'allDay' => 'false'],
            ['id' => 5, 'userId' => 2, 'dateFrom' => '2026-11-09 23:00:00', 'dateTo' => '2026-11-10 10:00:00', 'description' => 'Overnight', 'allDay' => 'false'],
            ['id' => 6, 'userId' => 2, 'dateFrom' => '2026-11-11 08:00:00', 'dateTo' => '2026-11-11 09:00:00', 'description' => 'Next day', 'allDay' => 'false'],
        ]);

        $this->connection = $connection;
        $this->calendar = (new \ReflectionClass(Calendar::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Calendar::class, 'db'))->setValue($this->calendar, $connection);
    }

    public function test_returns_only_the_users_own_events(): void
    {
        $events = $this->calendar->getAll(2, null, null);

        $this->assertSame([5, 1, 6], array_map(intval(...), array_column($events, 'id')));
    }

    public function test_never_returns_events_of_users_with_a_higher_id(): void
    {
        $owners = array_unique(array_map(intval(...), array_column($this->calendar->getAll(1, null, null), 'userId')));

        $this->assertSame([1], array_values($owners));
    }

    public function test_without_a_user_returns_nothing(): void
    {
        $this->assertSame([], $this->calendar->getAll(null, null, null));
        $this->assertSame([], $this->calendar->getAll(0, null, null));
    }

    public function test_a_window_returns_events_that_overlap_it(): void
    {
        // 10 Nov: the overnight event that ends at 10:00 counts; the next day's doesn't.
        $events = $this->calendar->getAll(2, new \Carbon\CarbonImmutable('2026-11-10 00:00:00', 'UTC'), new \Carbon\CarbonImmutable('2026-11-10 23:59:59', 'UTC'));

        $this->assertSame([5, 1], array_map(intval(...), array_column($events, 'id')));
    }

    public function test_a_window_keeps_events_saved_without_an_end(): void
    {
        $event = ['userId' => 4, 'description' => 'No end', 'allDay' => 'false'];
        $this->connection->table('zp_calendar')->insert([
            ['id' => 7, 'dateFrom' => '2026-11-10 09:00:00', 'dateTo' => null] + $event,
            ['id' => 8, 'dateFrom' => '2026-11-10 10:00:00', 'dateTo' => '0000-00-00 00:00:00'] + $event,
            ['id' => 9, 'dateFrom' => '2026-11-10 11:00:00', 'dateTo' => ''] + $event,
            ['id' => 10, 'dateFrom' => '2026-11-09 09:00:00', 'dateTo' => null] + $event,
        ]);

        $events = $this->calendar->getAll(4, new \Carbon\CarbonImmutable('2026-11-10 00:00:00', 'UTC'), new \Carbon\CarbonImmutable('2026-11-10 23:59:59', 'UTC'));

        $this->assertSame([7, 8, 9], array_map(intval(...), array_column($events, 'id')));
    }
}

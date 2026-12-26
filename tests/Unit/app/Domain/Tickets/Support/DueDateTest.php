<?php

namespace Unit\app\Domain\Tickets\Support;

use Carbon\CarbonImmutable;
use Leantime\Domain\Tickets\Support\DueDate;
use Unit\TestCase;

/**
 * A due date is stored in UTC (the end of the person's day) and read as a day where the person
 * is. It is overdue once that day is over there, never before and never because UTC has moved
 * on to the next day. A done to-do is never overdue.
 */
final class DueDateTest extends TestCase
{
    /**
     * @dataProvider dayBoundaries
     */
    public function test_overdue_turns_on_at_the_persons_midnight(string $timezone, string $stored, string $localNow, bool $overdue): void
    {
        $now = CarbonImmutable::parse($localNow, $timezone);

        $this->assertSame($overdue, DueDate::isOverdue($stored, $now));
    }

    public static function dayBoundaries(): array
    {
        return [
            // Due Dec 21 in Los Angeles is stored as 2026-12-22 07:59:59 UTC.
            'Los Angeles, last second of the due day' => ['America/Los_Angeles', '2026-12-22 07:59:59', '2026-12-21 23:59:59', false],
            'Los Angeles, first second of the next day' => ['America/Los_Angeles', '2026-12-22 07:59:59', '2026-12-22 00:00:00', true],
            'Los Angeles, next morning (UTC is still on the due day)' => ['America/Los_Angeles', '2026-12-22 07:59:59', '2026-12-22 07:00:00', true],
            'Los Angeles, due at 2:59 pm today, now 6 pm (UTC is already tomorrow)' => ['America/Los_Angeles', '2026-12-21 22:59:59', '2026-12-21 18:00:00', false],
            // Due Dec 21 in Berlin is stored as 2026-12-21 22:59:59 UTC.
            'Berlin, just after midnight (UTC is still on the due day)' => ['Europe/Berlin', '2026-12-21 22:59:59', '2026-12-22 00:30:00', true],
            'Berlin, late on the due day' => ['Europe/Berlin', '2026-12-21 22:59:59', '2026-12-21 23:30:00', false],
            // Due Dec 21 in Tokyo is stored as 2026-12-21 14:59:59 UTC.
            'Tokyo, evening of the due day' => ['Asia/Tokyo', '2026-12-21 14:59:59', '2026-12-21 20:00:00', false],
            'Tokyo, next morning (UTC is still on the due day)' => ['Asia/Tokyo', '2026-12-21 14:59:59', '2026-12-22 08:00:00', true],
            // Due Dec 21 in Auckland (UTC+13 in December) is stored as 2026-12-21 10:59:59 UTC.
            'Auckland, just after midnight' => ['Pacific/Auckland', '2026-12-21 10:59:59', '2026-12-22 00:30:00', true],
            'Auckland, during the due day' => ['Pacific/Auckland', '2026-12-21 10:59:59', '2026-12-21 12:00:00', false],
            'UTC, next day' => ['UTC', '2026-12-21 23:59:59', '2026-12-22 00:00:00', true],
            'UTC, same day' => ['UTC', '2026-12-21 23:59:59', '2026-12-21 23:59:59', false],
        ];
    }

    public function test_a_done_to_do_is_never_overdue(): void
    {
        $now = CarbonImmutable::parse('2026-12-28 09:00:00', 'Europe/Berlin');

        $this->assertTrue(DueDate::isOverdue('2026-12-21 22:59:59', $now));
        $this->assertFalse(DueDate::isOverdue('2026-12-21 22:59:59', $now, true));
    }

    /**
     * @dataProvider noDueDate
     */
    public function test_no_due_date_is_never_overdue(?string $stored): void
    {
        $now = CarbonImmutable::parse('2026-12-28 09:00:00', 'UTC');

        $this->assertNull(DueDate::day($stored, 'UTC'));
        $this->assertFalse(DueDate::isOverdue($stored, $now));
    }

    public static function noDueDate(): array
    {
        return [
            'null' => [null],
            'empty' => [''],
            'zero date' => ['0000-00-00 00:00:00'],
            'legacy no-date value' => ['1969-12-31 00:00:00'],
            'not a date' => ['someday'],
        ];
    }

    public function test_the_day_is_local_midnight_of_the_persons_due_day(): void
    {
        $day = DueDate::day('2026-12-22 07:59:59', 'America/Los_Angeles');

        $this->assertSame('2026-12-21 00:00:00', $day->format('Y-m-d H:i:s'));
        $this->assertSame('America/Los_Angeles', $day->getTimezone()->getName());
        $this->assertSame('2026-12-22', DueDate::day('2026-12-22 07:59:59', 'Asia/Tokyo')->format('Y-m-d'));
    }
}

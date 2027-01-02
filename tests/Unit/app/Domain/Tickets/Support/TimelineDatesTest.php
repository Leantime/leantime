<?php

namespace Unit\app\Domain\Tickets\Support;

use Carbon\CarbonImmutable;
use Leantime\Domain\Tickets\Support\TimelineDates;
use Unit\TestCase;

/**
 * Where a bar sits on the project timeline. A to-do without planned dates used to be drawn two
 * days from now even when it had a due date.
 */
class TimelineDatesTest extends TestCase
{
    private const LA = 'America/Los_Angeles'; // UTC-8 in December and January

    private const NONE = [null, '', '0000-00-00 00:00:00', '1969-12-31 00:00:00'];

    private static function now(string $timezone = 'UTC'): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-12-23 12:00:00', $timezone);
    }

    /** @param array{0: ?string, 1: ?string, 2: ?string} $dates planned start, planned end, due date */
    private static function todo(array $dates, string $timezone = 'UTC'): array
    {
        return array_values(TimelineDates::range('task', ...[...$dates, self::now($timezone)]));
    }

    public function test_a_to_do_with_only_a_due_date_sits_on_its_due_date(): void
    {
        foreach (self::NONE as $none) {
            $this->assertSame(['2027-01-06', '2027-01-06'], self::todo([$none, $none, '2027-01-06 17:00:00']));
        }
    }

    public function test_the_due_day_is_the_persons_day(): void
    {
        // End of January 6 in Los Angeles is stored as the next morning in UTC.
        $this->assertSame(['2027-01-06', '2027-01-06'], self::todo([null, null, '2027-01-07 07:59:59'], self::LA));
        // Midnight on January 6 in Tokyo is stored as the afternoon before.
        $this->assertSame(['2027-01-06', '2027-01-06'], self::todo([null, null, '2027-01-05 15:00:00'], 'Asia/Tokyo'));
    }

    public function test_a_planned_start_alone_runs_to_the_due_date(): void
    {
        $this->assertSame(['2027-01-04', '2027-01-06'], self::todo(['2027-01-04 09:00:00', null, '2027-01-06 17:00:00']));
    }

    public function test_a_planned_start_alone_covers_its_day_when_the_due_date_is_missing_or_earlier(): void
    {
        $this->assertSame(['2027-01-04', '2027-01-04'], self::todo(['2027-01-04 09:00:00', null, null]));
        $this->assertSame(['2027-01-04', '2027-01-04'], self::todo(['2027-01-04 09:00:00', null, '2027-01-02 17:00:00']));
    }

    public function test_a_planned_end_alone_covers_its_day(): void
    {
        $this->assertSame(['2027-01-04', '2027-01-04'], self::todo([null, '2027-01-04 09:00:00', '2027-01-06 17:00:00']));
    }

    public function test_a_planned_date_alone_is_the_day_the_person_picked(): void
    {
        // January 4 starts at 08:00 UTC in Los Angeles, and at 15:00 UTC the day before in Tokyo.
        $this->assertSame(['2027-01-04', '2027-01-04'], self::todo(['2027-01-04 08:00:00', null, null], self::LA));
        $this->assertSame(['2027-01-04', '2027-01-04'], self::todo(['2027-01-03 15:00:00', null, null], 'Asia/Tokyo'));
        $this->assertSame(['2027-01-04', '2027-01-04'], self::todo([null, '2027-01-05 07:59:59', null], self::LA));
        $this->assertSame(['2027-01-04', '2027-01-04'], self::todo([null, '2027-01-04 14:59:59', null], 'Asia/Tokyo'));
    }

    public function test_both_planned_dates_are_used_as_stored(): void
    {
        $this->assertSame(
            ['2027-01-04 09:00:00', '2027-01-05 10:00:00'],
            self::todo(['2027-01-04 09:00:00', '2027-01-05 10:00:00', '2027-01-20 17:00:00'], self::LA)
        );
    }

    public function test_a_to_do_without_any_date_stays_two_days_from_now(): void
    {
        foreach (self::NONE as $none) {
            $this->assertSame(['2026-12-25', '2026-12-25'], self::todo([$none, $none, $none]));
        }
    }

    public function test_milestones_keep_their_planned_dates_and_ignore_the_due_date(): void
    {
        $milestone = fn (?string $from, ?string $to): array => array_values(
            TimelineDates::range('milestone', $from, $to, '2027-02-01 17:00:00', self::now(self::LA))
        );

        $this->assertSame(['2027-01-04 08:00:00', '2027-01-30 08:00:00'], $milestone('2027-01-04 08:00:00', '2027-01-30 08:00:00'));
        $this->assertSame(['2026-12-25', '2027-01-30 08:00:00'], $milestone(null, '2027-01-30 08:00:00'));
        $this->assertSame(['2026-12-25', '2026-12-25'], $milestone(null, null));
        // Without an end, the bar never ends before it starts.
        $this->assertSame(['2027-01-04 08:00:00', '2027-01-04'], $milestone('2027-01-04 08:00:00', null));
        $this->assertSame(['2026-12-01 08:00:00', '2026-12-25'], $milestone('2026-12-01 08:00:00', null));
    }
}

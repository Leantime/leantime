<?php

namespace Unit\app\Domain\Connector\Services;

use Leantime\Core\Support\DateTimeHelper;
use Leantime\Domain\Connector\Services\ImportDates;
use Unit\TestCase;

/**
 * The check step and the import read a file's dates the same way.
 */
final class ImportDatesTest extends TestCase
{
    public function test_a_time_that_names_its_timezone_is_read_in_that_timezone(): void
    {
        $timezone = session('usersettings.timezone');
        session(['usersettings.timezone' => 'America/New_York']);
        app()->forgetInstance(DateTimeHelper::class);

        try {
            $utc = fn (string $value) => (new ImportDates)->parse($value)->setTimezone('UTC')->format('Y-m-d H:i');

            $this->assertSame('2026-11-25 09:00', $utc('2026-11-25T09:00:00Z'));
            $this->assertSame('2026-11-25 09:00', $utc('20261125T090000Z'));
            $this->assertSame('2026-11-25 07:00', $utc('2026-11-25T09:00:00+02:00'));
            $this->assertSame('2026-11-25 14:00', $utc('2026-11-25 09:00'), 'a time without a timezone is the person\'s own');
            $this->assertSame('America/New_York', (new ImportDates)->parse('2026-11-25T09:00:00Z')->getTimezone()->getName(), 'shown in the person\'s timezone');
        } finally {
            session(['usersettings.timezone' => $timezone]);
            app()->forgetInstance(DateTimeHelper::class);
        }
    }

    public function test_a_real_date_in_the_persons_format_is_still_read(): void
    {
        $this->assertSame('2026-11-25', (new ImportDates)->parse('11/25/2026')->format('Y-m-d'));
        $this->assertSame('2026-02-28 09:00', (new ImportDates)->parse('2026-02-28 09:00:00')->format('Y-m-d H:i'));
    }

    public function test_a_value_that_is_no_date_is_refused(): void
    {
        $this->expectException(\Exception::class);

        (new ImportDates)->parse('next week');
    }

    /**
     * @dataProvider impossibleTimes
     */
    public function test_an_impossible_date_or_time_is_refused_not_rolled_over(string $value): void
    {
        $this->expectException(\Exception::class);

        (new ImportDates)->parse($value);
    }

    public static function impossibleTimes(): array
    {
        return [
            '31 February, minutes' => ['2026-02-31T09:00Z'],
            '31 February, seconds' => ['2026-02-31T09:00:00Z'],
            'month 13, offset' => ['2026-13-01T09:00:00+02:00'],
            'hour 25' => ['2026-11-25T25:00Z'],
            'compact 30 February' => ['20260230T090000Z'],
            '31 February, no timezone' => ['2026-02-31 09:00:00'],
            'hour 25, no timezone' => ['2026-11-25 25:00:00'],
            '31 February, the person\'s format' => ['02/31/2026'],
        ];
    }
}

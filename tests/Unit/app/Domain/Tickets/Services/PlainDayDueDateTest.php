<?php

namespace Unit\app\Domain\Tickets\Services;

use Carbon\CarbonImmutable;
use Leantime\Core\Support\CarbonMacros;
use Leantime\Core\Support\DateTimeHelper;
use Leantime\Domain\Tickets\Services\Tickets;
use Unit\TestCase;

/**
 * A due date sent as a plain day (YYYY-MM-DD, what assistants, the API and the mobile app send)
 * is that day in the person's timezone, stored in UTC like every other date. Read back in the
 * person's timezone it is the same day, east and west of UTC and in any date format setting.
 */
final class PlainDayDueDateTest extends TestCase
{
    protected function tearDown(): void
    {
        session()->forget(['usersettings.timezone', 'usersettings.date_format', 'usersettings.time_format']);
        app()->forgetInstance(DateTimeHelper::class);

        parent::tearDown();
    }

    private function useTimezone(string $timezone, string $dateFormat): void
    {
        session(['usersettings.timezone' => $timezone, 'usersettings.date_format' => $dateFormat, 'usersettings.time_format' => 'H:i']);
        app()->forgetInstance(DateTimeHelper::class);
        CarbonImmutable::mixin(new CarbonMacros($timezone, 'en_US', $dateFormat, 'H:i'));
    }

    private function storedDueDate(array $values): string
    {
        $service = (new \ReflectionClass(Tickets::class))->newInstanceWithoutConstructor();

        return $service->prepareTicketDates($values)['dateToFinish'];
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function people(): array
    {
        return [
            'New York, Y-m-d' => ['America/New_York', 'Y-m-d'],
            'New York, m/d/Y' => ['America/New_York', 'm/d/Y'],
            'Los Angeles, d.m.Y' => ['America/Los_Angeles', 'd.m.Y'],
            'Kiritimati (UTC+14), Y-m-d' => ['Pacific/Kiritimati', 'Y-m-d'],
            'UTC, Y-m-d' => ['UTC', 'Y-m-d'],
        ];
    }

    /**
     * @dataProvider people
     */
    public function test_a_plain_day_is_that_day_in_the_persons_timezone(string $timezone, string $dateFormat): void
    {
        $this->useTimezone($timezone, $dateFormat);

        $stored = $this->storedDueDate(['dateToFinish' => '2026-12-20']);

        $this->assertSame(
            '2026-12-20',
            CarbonImmutable::createFromFormat('Y-m-d H:i:s', $stored, 'UTC')->setTimezone($timezone)->format('Y-m-d'),
            "stored {$stored} UTC"
        );
    }

    public function test_a_plain_day_west_of_utc_is_not_stored_as_utc_midnight(): void
    {
        $this->useTimezone('America/New_York', 'Y-m-d');

        // UTC midnight would read as Dec 19 in New York.
        $this->assertNotSame('2026-12-20 00:00:00', $this->storedDueDate(['dateToFinish' => '2026-12-20']));
    }

    public function test_a_date_with_a_time_keeps_its_offset(): void
    {
        $this->useTimezone('America/New_York', 'Y-m-d');

        $this->assertSame('2026-12-20 22:00:00', $this->storedDueDate(['dateToFinish' => '2026-12-20T17:00:00-05:00']));
    }
}

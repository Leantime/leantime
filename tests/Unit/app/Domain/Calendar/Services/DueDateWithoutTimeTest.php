<?php

namespace Unit\app\Domain\Calendar\Services;

use Leantime\Core\Configuration\Environment;
use Leantime\Core\Language;
use Leantime\Core\Support\DateTimeHelper;
use Leantime\Core\Support\OutboundHttpClient;
use Leantime\Domain\Calendar\Repositories\Calendar as CalendarRepository;
use Leantime\Domain\Calendar\Services\Calendar;
use Leantime\Domain\Setting\Repositories\Setting;
use Leantime\Domain\Tickets\Services\Tickets;
use Unit\TestCase;

/**
 * A due date without a time is stored as the end of the person's day, in UTC. The calendar shows it
 * all-day in every time zone, not as an entry at 11:59 PM that reaches into the next day.
 */
final class DueDateWithoutTimeTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    protected function tearDown(): void
    {
        app()->forgetInstance(DateTimeHelper::class);

        parent::tearDown();
    }

    private function isAllDay(string $timezone, string $dueInUtc): bool
    {
        session(['usersettings.timezone' => $timezone]);
        app()->forgetInstance(DateTimeHelper::class);
        app()->instance(Tickets::class, $this->make(Tickets::class, [
            'getOpenUserTicketsThisWeekAndLater' => fn (): array => ['thisWeek' => ['tickets' => [[
                'id' => 11, 'headline' => 'Order name badges', 'description' => '', 'projectId' => 3, 'status' => 3,
                'dateToFinish' => $dueInUtc, 'editFrom' => '', 'editTo' => '',
            ]]]],
            'getStatusLabels' => fn (): array => [],
        ]));

        $entries = (new Calendar(
            calendarRepo: $this->make(CalendarRepository::class, ['getAll' => fn (): array => []]),
            language: $this->make(Language::class, ['__' => fn ($key) => $key]),
            settingsRepo: $this->make(Setting::class, ['getSetting' => '']),
            config: $this->make(Environment::class),
            outboundHttpClient: $this->make(OutboundHttpClient::class)
        ))->getCalendar(1);

        $this->assertSame('due', $entries[0]['dateContext']);

        return $entries[0]['allDay'];
    }

    public function test_it_shows_all_day_in_every_time_zone(): void
    {
        $this->assertTrue($this->isAllDay('UTC', '2026-12-31 23:59:59'));
        $this->assertTrue($this->isAllDay('America/New_York', '2027-01-01 04:59:59'));
        $this->assertTrue($this->isAllDay('Asia/Tokyo', '2026-12-31 14:59:59'));
    }

    public function test_a_due_date_with_a_time_stays_at_that_time(): void
    {
        $this->assertFalse($this->isAllDay('America/New_York', '2026-12-31 20:00:00'));
        // 23:59:59 in UTC is a time of day elsewhere.
        $this->assertFalse($this->isAllDay('America/New_York', '2026-12-31 23:59:59'));
    }
}

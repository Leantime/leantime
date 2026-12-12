<?php

namespace Unit\app\Domain\Tickets\Support;

use Carbon\CarbonImmutable;
use Leantime\Core\Support\CarbonMacros;
use Leantime\Core\Support\DateTimeHelper;
use Leantime\Domain\Tickets\Models\Tickets;
use Leantime\Domain\Tickets\Support\TicketFormatter;
use Unit\TestCase;

/**
 * getTask and findTasks return a due date the way it was set: a calendar date from the mobile app
 * stays that date, a due date with a time is shown in the person's timezone.
 */
class TicketFormatterDueDateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        session(['usersettings.timezone' => 'America/New_York']);
        app()->forgetInstance(DateTimeHelper::class);
        CarbonImmutable::mixin(new CarbonMacros('America/New_York', 'en-US', 'Y-m-d', 'H:i'));
    }

    protected function tearDown(): void
    {
        app()->forgetInstance(DateTimeHelper::class);

        parent::tearDown();
    }

    private function dueDate(?string $dateToFinish): string
    {
        $ticket = new Tickets;
        $ticket->dateToFinish = $dateToFinish;

        return (new \ReflectionMethod(TicketFormatter::class, 'formatDueDate'))
            ->invoke(new TicketFormatter($ticket), $dateToFinish);
    }

    public function test_a_calendar_date_from_the_mobile_app_keeps_its_day(): void
    {
        // Stored by prepareTicketDates() as the date at 00:00 with no timezone conversion.
        $this->assertSame('2026-05-25', $this->dueDate('2026-05-25 00:00:00'));
    }

    public function test_a_due_date_with_a_time_is_shown_in_the_persons_timezone(): void
    {
        $this->assertSame('2026-12-05T17:00:00-05:00', $this->dueDate('2026-12-05 22:00:00'));
    }

    public function test_no_due_date_is_not_set(): void
    {
        $this->assertSame('Not set', $this->dueDate('0000-00-00 00:00:00'));
        $this->assertSame('Not set', $this->dueDate(null));
    }
}

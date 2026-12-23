<?php

namespace Unit\app\Domain\Tickets\Support;

use Carbon\CarbonImmutable;
use Leantime\Core\Support\CarbonMacros;
use Leantime\Core\Support\DateTimeHelper;
use Leantime\Domain\Tickets\Models\Tickets;
use Leantime\Domain\Tickets\Support\TicketFormatter;
use Unit\TestCase;

/**
 * getTask and findTasks return a due date, stored in UTC, in the person's timezone.
 */
final class TicketFormatterDueDateTest extends TestCase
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

        $data = (new \ReflectionMethod(TicketFormatter::class, 'prepareEntityData'))
            ->invoke(new TicketFormatter($ticket));

        return $data['dueDate'];
    }

    public function test_a_plain_day_is_the_end_of_that_day_in_the_persons_timezone(): void
    {
        // prepareTicketDates() stores "2026-05-25" for New York as the end of that day in UTC.
        $this->assertSame('2026-05-25T23:59:59-04:00', $this->dueDate('2026-05-26 03:59:59'));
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

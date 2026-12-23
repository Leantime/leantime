<?php

namespace Unit\app\Domain\Calendar\Tools;

use Laravel\Mcp\Request;
use Leantime\Domain\Calendar\Services\Calendar;
use Leantime\Domain\Calendar\Tools\GetCalendarTool;
use Unit\TestCase;

/**
 * getCalendar lists at most MAX_EVENTS events, and says so when there are more, so the assistant
 * knows it hasn't seen the whole range.
 */
final class GetCalendarToolTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    protected function setUp(): void
    {
        parent::setUp();
        session(['userdata.id' => 1, 'usersettings.timezone' => 'UTC']);
    }

    public function test_past_the_limit_it_says_how_many_it_left_out(): void
    {
        $text = $this->answer(Calendar::class, events: GetCalendarTool::MAX_EVENTS - 1, external: 2);

        $this->assertSame(GetCalendarTool::MAX_EVENTS, $this->listed($text));
        $this->assertStringContainsString('Showing the first '.GetCalendarTool::MAX_EVENTS.' of '.(GetCalendarTool::MAX_EVENTS + 1).' events. Ask for fewer days to see the rest.', $text);
    }

    public function test_within_the_limit_there_is_no_note(): void
    {
        $text = $this->answer(Calendar::class, events: 3, external: 2);

        $this->assertSame(5, $this->listed($text));
        $this->assertStringNotContainsString('Showing the first', $text);
    }

    public function test_no_events_says_so(): void
    {
        $this->assertSame('No calendar events found for the specified date range.', $this->answer(Calendar::class, events: 0, external: 0));
    }

    /**
     * How many events the answer lists, counted by their titles (not by the formatter's layout).
     */
    private function listed(string $text): int
    {
        return preg_match_all('/\bEvent \d+\b/', $text);
    }

    private function answer(string $class, int $events, int $external): string
    {
        $event = fn (int $i): array => [
            'id' => $i, 'title' => "Event {$i}", 'eventType' => 'calendar', 'allDay' => 'No', 'projectName' => '',
            'dateFrom' => '2026-12-14 15:00:00', 'dateTo' => '2026-12-14 16:00:00',
        ];
        $calendar = $this->make($class, [
            'getCalendar' => fn (): array => $events > 0 ? array_map($event, range(1, $events)) : [],
            'getExternalCalendarEvents' => fn (): array => $external > 0 ? array_map($event, range(1001, 1000 + $external)) : [],
        ]);

        return (string) (new GetCalendarTool($calendar))->handle(new Request(['from' => '2026-12-14', 'until' => '2026-12-20']))->content();
    }
}

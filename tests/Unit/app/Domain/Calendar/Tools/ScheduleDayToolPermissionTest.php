<?php

namespace Unit\app\Domain\Calendar\Tools;

use Laravel\Mcp\Request;
use Leantime\Core\Auth\Permissions\ToolPermissions;
use Leantime\Domain\Calendar\Services\Calendar;
use Leantime\Domain\Calendar\Tools\ScheduleDayTool;
use Leantime\Domain\Tickets\Models\Tickets as TicketModel;
use Leantime\Domain\Tickets\Services\Tickets;
use Unit\TestCase;

/**
 * scheduleDay needs calendar.create only to create events. Scheduling existing to-dos works
 * without it.
 */
class ScheduleDayToolPermissionTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    protected function setUp(): void
    {
        parent::setUp();

        session(['userdata.id' => 7]);

        // The person may not create calendar events.
        $permissions = $this->make(ToolPermissions::class, ['allows' => fn () => false]);
        app()->instance(ToolPermissions::class, $permissions);
    }

    private function calendar(): Calendar
    {
        return $this->make(Calendar::class, [
            'getCalendar' => fn () => [],
            'addEvent' => function () {
                throw new \RuntimeException('must not create events without calendar.create');
            },
        ]);
    }

    public function test_existing_to_dos_are_scheduled_without_calendar_create(): void
    {
        $task = new TicketModel;
        $task->headline = 'Write the report';
        $patched = [];
        $tickets = $this->make(Tickets::class, [
            'getScheduledTasks' => fn () => [],
            'getTicket' => fn () => $task,
            'patch' => function ($id) use (&$patched) {
                $patched[] = $id;

                return true;
            },
        ]);

        $result = (new ScheduleDayTool($this->calendar(), $tickets))
            ->handle(new Request(['date' => '2026-12-07T09:00:00', 'events' => [], 'taskIds' => [5]]));

        $this->assertFalse($result->isError());
        $this->assertSame([5], $patched);
    }

    public function test_creating_events_is_refused_without_calendar_create(): void
    {
        $tickets = $this->make(Tickets::class, ['getScheduledTasks' => fn () => []]);

        $result = (new ScheduleDayTool($this->calendar(), $tickets))
            ->handle(new Request(['date' => '2026-12-07T09:00:00', 'events' => [['title' => 'Focus', 'duration' => 30]]]));

        $this->assertTrue($result->isError());
        $this->assertStringContainsString("don't have permission", (string) $result->content());
    }
}

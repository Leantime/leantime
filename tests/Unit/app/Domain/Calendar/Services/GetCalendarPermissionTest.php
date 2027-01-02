<?php

namespace Unit\app\Domain\Calendar\Services;

use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Domain\Calendar\Permissions\CalendarPermissions;
use Leantime\Domain\Calendar\Services\Calendar;
use Unit\TestCase;

/**
 * getCalendar() needs calendar.view, like getMyCalendar(). The MCP tools getCalendar and scheduleDay
 * call it, and the MCP server checks each service call against its #[RequiresPermission].
 */
final class GetCalendarPermissionTest extends TestCase
{
    public function test_get_calendar_requires_calendar_view(): void
    {
        foreach (['getCalendar', 'getMyCalendar', 'getMyCalendarView'] as $method) {
            $attributes = (new \ReflectionMethod(Calendar::class, $method))->getAttributes(RequiresPermission::class);

            $this->assertCount(1, $attributes, $method);
            $this->assertSame(CalendarPermissions::VIEW, $attributes[0]->newInstance()->permission, $method);
        }
    }
}

<?php

namespace Unit\app\Domain\Calendar\Hxcontrollers;

use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\UI\Template;
use Leantime\Domain\Calendar\Hxcontrollers\SideApp;
use Leantime\Domain\Calendar\Permissions\CalendarPermissions;
use Leantime\Domain\Calendar\Services\Calendar;
use Unit\TestCase;

/**
 * The calendar in the side panel: needs the calendar permission, shows the signed-in user's entries.
 */
class SideAppTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    public function test_it_needs_the_calendar_permission(): void
    {
        $attributes = (new \ReflectionMethod(SideApp::class, 'get'))->getAttributes(RequiresPermission::class);

        $this->assertCount(1, $attributes);
        $this->assertSame(CalendarPermissions::VIEW, $attributes[0]->getArguments()[0]);
    }

    public function test_it_shows_the_signed_in_users_entries(): void
    {
        session(['userdata' => ['id' => 7]]);
        $assigned = [];
        $tpl = $this->make(Template::class, ['assign' => function ($name, $value) use (&$assigned): void {
            $assigned[$name] = $value;
        }]);
        $calendar = $this->make(Calendar::class, [
            'getCalendar' => fn (int $userId) => $userId === 7
                ? [['id' => 5, 'eventType' => 'calendar', 'title' => 'Dentist', 'dateFrom' => '2026-12-24 09:00:00']]
                : [],
            'getMyExternalCalendars' => [],
        ]);

        $controller = (new \ReflectionClass(SideApp::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($controller, 'tpl'))->setValue($controller, $tpl);
        $controller->init($calendar);
        $controller->get();

        $this->assertSame(['Dentist'], array_column($assigned['eventSources'][0]['events'], 'title'));
    }
}

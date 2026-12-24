<?php

namespace Unit\app\Domain\Calendar\Hxcontrollers;

use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\UI\Template;
use Leantime\Core\UI\UiState;
use Leantime\Domain\Calendar\Hxcontrollers\SideApp;
use Leantime\Domain\Calendar\Permissions\CalendarPermissions;
use Leantime\Domain\Calendar\Services\Calendar;
use Unit\TestCase;

/**
 * The calendar in the side panel: needs the calendar permission, opens in the view it was left in.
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

    /**
     * @dataProvider savedViews
     */
    public function test_it_opens_in_the_saved_view_or_the_day(string $saved, string $expected): void
    {
        $assigned = [];
        $tpl = $this->make(Template::class, ['assign' => function ($name, $value) use (&$assigned): void {
            $assigned[$name] = $value;
        }]);
        $calendar = $this->make(Calendar::class, ['getCalendar' => [], 'getMyExternalCalendars' => []]);
        $uiState = $this->make(UiState::class, ['get' => $saved]);

        $controller = (new \ReflectionClass(SideApp::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($controller, 'tpl'))->setValue($controller, $tpl);
        $controller->init($calendar, $uiState);
        $controller->get();

        $this->assertSame($expected, $assigned['initialView']);
        $this->assertSame([['events' => []]], $assigned['eventSources']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function savedViews(): array
    {
        return [
            'week list' => ['listWeek', 'listWeek'],
            'never changed' => ['', 'timeGridDay'],
            'not a view of this calendar' => ['dayGridMonth', 'timeGridDay'],
        ];
    }
}

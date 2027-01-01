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
        $this->assertSame(['Dentist', 'Finished to-do'], $this->shownTitles(hideDoneToggle: false));
    }

    public function test_done_todos_are_left_out_when_the_dashboard_calendar_hides_them(): void
    {
        $this->assertSame(['Dentist'], $this->shownTitles(hideDoneToggle: 'hide'));
    }

    /**
     * Renders the app for user 7, who has one event and one done to-do.
     *
     * @return array<int, string>
     */
    private function shownTitles(string|false $hideDoneToggle): array
    {
        session(['userdata' => ['id' => 7]]);
        $eventSources = [];
        $tpl = $this->make(Template::class, [
            'getToggleState' => $hideDoneToggle,
            'assign' => function ($name, $value) use (&$eventSources): void {
                $eventSources = $value;
            },
        ]);
        $event = ['id' => 5, 'eventType' => 'calendar', 'title' => 'Dentist', 'dateFrom' => '2026-12-24 09:00:00'];
        $doneTodo = ['id' => 9, 'eventType' => 'ticket', 'title' => 'Finished to-do', 'dateFrom' => '2026-12-24 11:00:00'];
        $calendar = $this->make(Calendar::class, [
            'getCalendar' => fn (int $userId, $from = null, $until = null, bool $includeDoneTickets = true): array => match (true) {
                $userId !== 7 => [],
                $includeDoneTickets => [$event, $doneTodo],
                default => [$event],
            },
            'getMyExternalCalendars' => [],
        ]);

        $controller = (new \ReflectionClass(SideApp::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($controller, 'tpl'))->setValue($controller, $tpl);
        $controller->init($calendar);
        $controller->get();

        return array_column($eventSources[0]['events'], 'title');
    }
}

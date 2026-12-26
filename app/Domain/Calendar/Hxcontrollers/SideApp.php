<?php

namespace Leantime\Domain\Calendar\Hxcontrollers;

use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\HtmxController;
use Leantime\Domain\Calendar\Permissions\CalendarPermissions;
use Leantime\Domain\Calendar\Services\Calendar as CalendarService;
use Leantime\Domain\Calendar\Support\FullCalendarSources;
use Leantime\Domain\Widgets\Hxcontrollers\Calendar as CalendarWidget;

/**
 * The calendar side app: the signed-in user's day in the panel on the right edge of the screen.
 * To-dos can be dropped on it, entries moved and resized (calendarController.js saves them);
 * events open their dialog, the panel header links to the full calendar.
 */
class SideApp extends HtmxController
{
    protected static string $view = 'calendar::partials.sideApp';

    private CalendarService $calendarService;

    /**
     * Initializes dependencies.
     */
    public function init(CalendarService $calendarService): void
    {
        $this->calendarService = $calendarService;
    }

    /**
     * Render the side calendar for the session user.
     */
    #[RequiresPermission(CalendarPermissions::VIEW)]
    public function get(): void
    {
        $userId = (int) session('userdata.id');
        // The same choice as on the dashboard, where it is made.
        $hideDoneTickets = $this->tpl->getToggleState(CalendarWidget::HIDE_DONE_TOGGLE) === 'hide';

        $firstDates = FullCalendarSources::firstDates();

        $this->tpl->assign('eventSources', FullCalendarSources::from(
            FullCalendarSources::entries(
                $this->calendarService->getCalendar($userId, ...$firstDates, includeDoneTickets: ! $hideDoneTickets),
                $firstDates,
                $hideDoneTickets
            ),
            $this->calendarService->getMyExternalCalendars($userId),
        ));
    }
}

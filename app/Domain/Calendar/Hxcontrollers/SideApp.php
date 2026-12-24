<?php

namespace Leantime\Domain\Calendar\Hxcontrollers;

use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\HtmxController;
use Leantime\Core\UI\UiState;
use Leantime\Domain\Calendar\Permissions\CalendarPermissions;
use Leantime\Domain\Calendar\Services\Calendar as CalendarService;
use Leantime\Domain\Calendar\Support\FullCalendarSources;

/**
 * The calendar side app: the signed-in user's agenda in the panel on the right edge of the
 * screen. Read-only; events open their dialog, the panel header links to the full calendar.
 */
class SideApp extends HtmxController
{
    /** Per-user state: the view the side calendar was left in. */
    public const VIEW_STATE = 'sideApps.calendar.view';

    private const VIEWS = ['timeGridDay', 'listWeek'];

    protected static string $view = 'calendar::partials.sideApp';

    private CalendarService $calendarService;

    private UiState $uiState;

    /**
     * Initializes dependencies.
     */
    public function init(CalendarService $calendarService, UiState $uiState): void
    {
        $this->calendarService = $calendarService;
        $this->uiState = $uiState;
    }

    /**
     * Render the side calendar for the session user.
     */
    #[RequiresPermission(CalendarPermissions::VIEW)]
    public function get(): void
    {
        $userId = (int) session('userdata.id');
        $savedView = (string) $this->uiState->get(self::VIEW_STATE, '');

        $this->tpl->assign('initialView', in_array($savedView, self::VIEWS, true) ? $savedView : 'timeGridDay');
        $this->tpl->assign('eventSources', FullCalendarSources::from(
            $this->calendarService->getCalendar($userId),
            $this->calendarService->getMyExternalCalendars($userId),
        ));
    }
}

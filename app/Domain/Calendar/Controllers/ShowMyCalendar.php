<?php

namespace Leantime\Domain\Calendar\Controllers;

use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\Controller;
use Leantime\Domain\Calendar\Events\ExternalCalendarsFilter;
use Leantime\Domain\Calendar\Permissions\CalendarPermissions;
use Leantime\Domain\Calendar\Services\Calendar as CalendarService;
use Leantime\Domain\Calendar\Support\FullCalendarSources;
use Symfony\Component\HttpFoundation\Response;

class ShowMyCalendar extends Controller
{
    private CalendarService $calendarService;

    /**
     * Initializes dependencies.
     */
    public function init(CalendarService $calendarService): void
    {
        $this->calendarService = $calendarService;
    }

    /**
     * Displays the user's calendar view.
     *
     * @param  array  $params  Request parameters
     */
    #[RequiresPermission(CalendarPermissions::VIEW)]
    public function get(array $params): Response
    {
        $firstDates = FullCalendarSources::firstDates();
        $this->tpl->assign('calendarEntries', FullCalendarSources::entries(
            $this->calendarService->getCalendar(session('userdata.id'), ...$firstDates),
            $firstDates
        ));

        session(['lastPage' => BASE_URL.'/calendar/showMyCalendar/']);

        $externalCalendars = $this->calendarService->getMyExternalCalendars(session('userdata.id'));
        $externalCalendars = ExternalCalendarsFilter::dispatch(calendars: $externalCalendars ?: []);
        $this->tpl->assign('externalCalendars', $externalCalendars);

        return $this->tpl->display('calendar.showMyCalendar');
    }
}

<?php

namespace Leantime\Domain\Calendar\Controllers;

use Carbon\CarbonImmutable;
use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\Controller;
use Leantime\Domain\Calendar\Permissions\CalendarPermissions;
use Leantime\Domain\Calendar\Services\Calendar as CalendarService;
use Leantime\Domain\Calendar\Support\FullCalendarSources;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET /calendar/entries?from=…&until=…[&hideDone=1]: the signed-in user's entries between two dates,
 * as JSON for the calendars on the page (calendarController.js, entrySource).
 */
class Entries extends Controller
{
    private CalendarService $calendarService;

    public function init(CalendarService $calendarService): void
    {
        $this->calendarService = $calendarService;
    }

    /**
     * @param  array<string, mixed>  $params  from and until (ISO 8601), hideDone
     */
    #[RequiresPermission(CalendarPermissions::VIEW)]
    public function get(array $params): Response
    {
        try {
            $from = CarbonImmutable::createFromFormat(DATE_RFC3339_EXTENDED, (string) ($params['from'] ?? ''));
            $until = CarbonImmutable::createFromFormat(DATE_RFC3339_EXTENDED, (string) ($params['until'] ?? ''));
        } catch (\Exception) {
            return $this->tpl->displayJson(['error' => 'from and until must be dates like 2026-12-01T00:00:00.000Z'], Response::HTTP_BAD_REQUEST);
        }

        $entries = $this->calendarService->getCalendar(
            (int) session('userdata.id'),
            $from,
            $until,
            includeDoneTickets: empty($params['hideDone'])
        );

        return $this->tpl->displayJson(FullCalendarSources::events($entries));
    }
}

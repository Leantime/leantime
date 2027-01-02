<?php

namespace Leantime\Domain\Widgets\Hxcontrollers;

use Leantime\Core\Controller\HxComponent;
use Leantime\Domain\Api\Services\Api as ApiService;
use Leantime\Domain\Calendar\Events\CalendarDisplayUpdated;
use Leantime\Domain\Calendar\Services\Calendar as CalendarService;
use Leantime\Domain\Calendar\Support\FullCalendarSources;
use Symfony\Component\HttpFoundation\Response;

class Calendar extends HxComponent
{
    /**
     * Per-user toggle (stored with the other submenu toggles) holding 'hide' when done
     * To-Dos should be left out of the dashboard calendar. Unset = show them (#3236).
     */
    public const HIDE_DONE_TOGGLE = 'dashboardCalendarHideDone';

    public static string $swap = 'innerHTML';

    protected static string $view = 'widgets::partials.calendar';

    private CalendarService $calendarService;

    private ApiService $apiService;

    public static function route(): string
    {
        return 'widgets/calendar';
    }

    /**
     * A to-do changed somewhere on the page (My To-Dos, a dialog): show its new dates here too.
     */
    public static function listensTo(): array
    {
        return [
            \Leantime\Domain\Tickets\Events\TicketCreated::class,
            \Leantime\Domain\Tickets\Events\TicketUpdated::class,
            \Leantime\Domain\Tickets\Events\TicketDeleted::class,
        ];
    }

    /**
     * Initializes dependencies.
     */
    public function init(CalendarService $calendarService, ApiService $apiService): void
    {
        $this->calendarService = $calendarService;
        $this->apiService = $apiService;
    }

    /**
     * Render the calendar widget for the session user.
     */
    public function get(): void
    {
        $userId = (int) session('userdata.id');
        $hideDoneTickets = $this->hideDoneTickets();

        $this->tpl->assign('hideDoneTickets', $hideDoneTickets);
        $this->tpl->assign('externalCalendars', $this->calendarService->getMyExternalCalendars($userId));
        $firstDates = FullCalendarSources::firstDates();
        $this->tpl->assign('calendarEntries', FullCalendarSources::entries(
            $this->calendarService->getCalendar($userId, ...$firstDates, includeDoneTickets: ! $hideDoneTickets),
            $firstDates,
            $hideDoneTickets
        ));
    }

    /**
     * Flip the "hide done To-Dos" preference and re-render the widget.
     *
     * POST only: the Frontcontroller also dispatches GET to custom actions and the origin check
     * skips GET, so a GET (link, prefetch, cross-site image) must never change the preference.
     *
     * @return Response|null 405 for any other method; null renders the widget view
     */
    public function toggleDone(): ?Response
    {
        if (! $this->incomingRequest->isMethod('POST')) {
            return $this->tpl->emptyResponse(Response::HTTP_METHOD_NOT_ALLOWED);
        }

        $newState = $this->hideDoneTickets() ? 'show' : 'hide';
        $this->apiService->setSubmenuState(self::HIDE_DONE_TOGGLE, $newState);
        CalendarDisplayUpdated::dispatch(userId: (int) session('userdata.id'));

        $this->get();

        return null;
    }

    /**
     * Whether the session user chose to hide done To-Dos in the widget.
     */
    private function hideDoneTickets(): bool
    {
        return $this->tpl->getToggleState(self::HIDE_DONE_TOGGLE) === 'hide';
    }
}

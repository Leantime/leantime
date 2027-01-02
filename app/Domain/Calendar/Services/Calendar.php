<?php

namespace Leantime\Domain\Calendar\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Configuration\Environment;
use Leantime\Core\Domains\BaseService;
use Leantime\Core\Exceptions\MissingParameterException;
use Leantime\Core\Exceptions\NotFoundException;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Core\Language as LanguageCore;
use Leantime\Core\Support\OutboundHttpClient;
use Leantime\Domain\Calendar\Events\CalendarConnected;
use Leantime\Domain\Calendar\Events\CalendarEventCreated;
use Leantime\Domain\Calendar\Events\CalendarEventDeleted;
use Leantime\Domain\Calendar\Events\CalendarEventUpdated;
use Leantime\Domain\Calendar\Permissions\CalendarPermissions;
use Leantime\Domain\Calendar\Repositories\Calendar as CalendarRepository;
use Leantime\Domain\Calendar\Support\FullCalendarSources;
use Leantime\Domain\Setting\Repositories\Setting;
use Leantime\Domain\Tickets\Services\Tickets;
use Leantime\Domain\Tickets\Support\WorkStart;
use Leantime\Domain\Users\Services\Users;
use Ramsey\Uuid\Uuid;
use Spatie\IcalendarGenerator\Components\Calendar as IcalCalendar;
use Spatie\IcalendarGenerator\Components\Event as IcalEvent;
use Spatie\IcalendarGenerator\Enums\Display;

/**
 * Calendar service: personal events, external-calendar subscriptions, and the public iCal feed.
 *
 * Authorization: the @api methods carry a dispatch #[RequiresPermission(calendar.*)] capability gate
 * (project-scoped, session project — readonly+ to view, editor+ to create/edit/delete). OWNERSHIP is
 * separate and user-based: reads that aren't already userId-scoped by the repository self-authorize
 * in-body (row.userId === currentUserId() OR can(MANAGE)); the userId PARAMS on the external-calendar
 * reads are ignored in favor of the session user (closing the RPC param-spoof). The iCal feed methods
 * are NOT @api — they are served by the public, hash-authenticated /calendar/ical route.
 */
class Calendar extends BaseService
{
    /** A valid, event-less calendar: served when a feed is unavailable so the client parser never sees an empty body. */
    public const EMPTY_ICAL_CALENDAR = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Leantime//External Calendar//EN\r\nEND:VCALENDAR\r\n";

    /**
     * Per-person setting, under `usersettings.{userId}.`: show date-only plans (Planned days with
     * no time) on the calendar. On by default, as all-day items; stored as '0' when someone turns
     * it off. Time-boxed to-dos always show.
     */
    public const SHOW_PLANNED_DAYS_SETTING = 'calendar.showPlannedDays';

    private readonly CalendarRepository $calendarRepo;

    private LanguageCore $language;

    private Setting $settingsRepo;

    private readonly Environment $config;

    private readonly OutboundHttpClient $outboundHttpClient;

    public function __construct(
        CalendarRepository $calendarRepo,
        LanguageCore $language,
        Setting $settingsRepo,
        Environment $config,
        OutboundHttpClient $outboundHttpClient,
    ) {
        $this->calendarRepo = $calendarRepo;
        $this->language = $language;
        $this->settingsRepo = $settingsRepo;
        $this->config = $config;
        $this->outboundHttpClient = $outboundHttpClient;
    }

    /**
     * Deletes a Google Calendar.
     *
     * @param  int  $id  The ID of the Google Calendar to delete.
     * @return bool Returns true if the Google Calendar was successfully deleted, false otherwise.
     *
     * @api
     */
    #[RequiresPermission(CalendarPermissions::DELETE)]
    public function deleteGCal(int $id): bool
    {
        return $this->calendarRepo->deleteGCal($id);
    }

    /**
     * Columns of a calendar event a patch may change. Everything else (id, userId, ...) is
     * dropped, so a patch can neither re-target another row nor reassign the event's owner.
     */
    private const PATCHABLE_EVENT_COLUMNS = ['dateFrom', 'dateTo', 'description', 'allDay'];

    /** planInFreeTime() plans at most this many days after its start; a later end is moved back. */
    public const MAX_PLAN_DAYS = 60;

    /**
     * Patches calendar event.
     *
     * @param  int  $id  Id of the event to update (only events; tickets are updated via the ticket API).
     * @param  array  $params  Key/value array of columns to update (limited to PATCHABLE_EVENT_COLUMNS).
     * @return bool true on success, false on failure
     *
     * @api
     */
    #[RequiresPermission(CalendarPermissions::EDIT)]
    public function patch(int $id, array $params): bool
    {
        $params = array_intersect_key($params, array_flip(self::PATCHABLE_EVENT_COLUMNS));

        if ($params === []) {
            return false;
        }

        if ($this->calendarRepo->getEvent($id) === false) {
            return false;
        }

        // The event's owner can always change it; a cross-user override needs calendar.manage (admin+).
        if (! $this->userIsAllowedToUpdate($id)) {
            return false;
        }

        $patched = $this->calendarRepo->patch($id, $params);

        if ($patched) {
            CalendarEventUpdated::dispatch(eventId: $id);
        }

        return $patched;
    }

    /**
     * Whether the current user may change the given event. The event's owner always may; a
     * cross-user override requires calendar.manage (admin+ — replaces the legacy
     * Auth::userIsAtLeast(admin) check, preserving the same admin-only override).
     *
     * @param  int  $eventId  Id of event to be checked
     * @return bool true when allowed, false otherwise
     */
    private function userIsAllowedToUpdate(int $eventId): bool
    {
        if ($this->can(CalendarPermissions::MANAGE)) {
            return true;
        }

        $event = $this->calendarRepo->getEvent($eventId);

        return $event && (int) ($event['userId'] ?? 0) === $this->currentUserId();
    }

    /**
     * Adds a new event to the user's calendar.
     *
     * @param  array  $values  description (the event's title; `title` is accepted for it), dateFrom,
     *                         dateTo, optional timeFrom, timeTo and allDay.
     * @return int|false The new event's id, or false when the title is empty (a blank form field
     *                   arrives as null) or the save fails
     *
     * @throws MissingParameterException When the title, dateFrom or dateTo is left out.
     *
     * @api
     */
    #[RequiresPermission(CalendarPermissions::CREATE)]
    public function addEvent(array $values): int|false
    {
        // The event's title is stored as its description; API callers often send it as "title".
        if (! array_key_exists('description', $values) && array_key_exists('title', $values)) {
            $values['description'] = $values['title'];
        }

        // Only a field that was left out is refused here. A blank form field arrives as null
        // (ConvertEmptyStringsToNull) and keeps the web form's own messages.
        foreach (['description' => 'title (description)', 'dateFrom' => 'dateFrom', 'dateTo' => 'dateTo'] as $field => $name) {
            if (! array_key_exists($field, $values)) {
                throw new MissingParameterException("The event's {$name} is a required field.");
            }
        }

        $values['allDay'] = $values['allDay'] ?? false;

        if (isset($values['dateFrom'])) {
            try {
                $values['dateFrom'] = dtHelper()->parseUserDateTime(
                    $values['dateFrom'],
                    $values['timeFrom'] ?? null
                )->formatDateTimeForDb();
            } catch (\Exception) {
                // Silent exception handling
            }
        }

        if (isset($values['dateTo'])) {
            try {
                $values['dateTo'] = dtHelper()->parseUserDateTime(
                    $values['dateTo'],
                    $values['timeTo'] ?? null
                )->formatDateTimeForDb();
            } catch (\Exception) {
                // Silent exception handling
            }
        }

        if ((string) $values['description'] !== '') {
            $result = $this->calendarRepo->addEvent($values);

            if ($result !== false && (int) $result > 0) {
                CalendarEventCreated::dispatch(
                    eventId: (int) $result,
                    allDay: filter_var($values['allDay'], FILTER_VALIDATE_BOOLEAN),
                );
            }

            return $result;
        } else {
            return false;
        }
    }

    /**
     * Returns a single event, fail-closed to its owner. The repository fetches by bare id, so
     * without this check any user could read any event by id over RPC; calendar.manage (admin+)
     * is the cross-user override. Soft-denies (returns false) for a foreign event.
     *
     * @api
     */
    #[RequiresPermission(CalendarPermissions::VIEW)]
    public function getEvent(int $eventId): mixed
    {
        $event = $this->calendarRepo->getEvent($eventId);

        if ($event === false || $event === null) {
            return $event;
        }

        if ((int) ($event['userId'] ?? 0) !== $this->currentUserId() && ! $this->can(CalendarPermissions::MANAGE)) {
            return false;
        }

        return $event;
    }

    /**
     * Edits an event on the user's calendar.
     * Important: Time needs to come in as user formatted time value.
     *
     * Fields left out (description, dateFrom, dateTo) keep their stored value. allDay is read as
     * a true/false value ("on", "true", true / "false", false); left out it means not all day, as
     * an unticked checkbox sends nothing, and null keeps the stored setting.
     *
     * @param  array  $values  Event values: id (required), description, dateFrom, dateTo, timeFrom, timeTo, allDay.
     * @return bool returns true on success, false on failure
     *
     * @api
     */
    #[RequiresPermission(CalendarPermissions::EDIT)]
    public function editEvent(array $values): bool
    {
        if (isset($values['id'])) {
            $id = $values['id'];

            $row = $this->calendarRepo->getEvent($id);

            // The repository only updates the session user's own events.
            if ($row === false || (int) ($row['userId'] ?? 0) !== $this->currentUserId()) {
                return false;
            }

            if (array_key_exists('allDay', $values) && $values['allDay'] === null) {
                $allDay = filter_var($row['allDay'] ?? false, FILTER_VALIDATE_BOOLEAN);
            } else {
                $allDay = filter_var($values['allDay'] ?? false, FILTER_VALIDATE_BOOLEAN);
            }

            $values['allDay'] = $allDay ? 'true' : 'false';

            if (isset($values['dateFrom'])) {
                try {
                    $timeFrom = $values['timeFrom'] ?? null;
                    $values['dateFrom'] = dtHelper()->parseUserDateTime(
                        $values['dateFrom'],
                        $timeFrom
                    )->formatDateTimeForDb();
                } catch (\Exception) {
                    // Silent exception handling
                }
            }

            if (isset($values['dateTo'])) {
                try {
                    $timeTo = $values['timeTo'] ?? null;
                    $values['dateTo'] = dtHelper()->parseUserDateTime(
                        $values['dateTo'],
                        $timeTo
                    )->formatDateTimeForDb();
                } catch (\Exception) {
                    // Silent exception handling
                }
            }

            // An event needs a title, so sending an empty one is refused. Leaving it out keeps the
            // stored one, even an empty one from an older event, so its dates can still change.
            $clearsTitle = array_key_exists('description', $values) && $values['description'] !== null && trim((string) $values['description']) === '';

            // Partial updates (JSON-RPC, MCP) keep what they don't send. The stored dates are
            // already in database format, so they're filled in after the conversion above.
            foreach (['description', 'dateFrom', 'dateTo'] as $field) {
                if (! array_key_exists($field, $values) || $values[$field] === null) {
                    $values[$field] = $row[$field] ?? '';
                }
            }

            // A partial update can move the start past the stored end (or the end before the start).
            if ($values['dateFrom'] !== '' && $values['dateTo'] !== '' && strcmp((string) $values['dateTo'], (string) $values['dateFrom']) < 0) {
                return false;
            }

            if ($clearsTitle) {
                return false;
            }

            $this->calendarRepo->editEvent($values, $id);

            CalendarEventUpdated::dispatch(eventId: (int) $id);

            return true;
        }

        return false;
    }

    /**
     * deletes an event on the user's calendar
     *
     *
     *
     * @return int|false returns the id on success, false on failure
     *
     * @api
     */
    #[RequiresPermission(CalendarPermissions::DELETE)]
    public function delEvent(int $id): int|false
    {
        $deleted = $this->calendarRepo->delPersonalEvent($id);

        if ($deleted) {
            CalendarEventDeleted::dispatch(eventId: $id);
        }

        return $deleted;
    }

    /**
     * Returns one external-calendar subscription, scoped to the SESSION user. The $userId argument
     * is retained for signature/RPC compatibility but IGNORED for authorization — otherwise an RPC
     * caller could read another user's subscription by passing a foreign id.
     *
     * @return array|false
     *
     * @api
     */
    #[RequiresPermission(CalendarPermissions::VIEW)]
    public function getExternalCalendar(int $id, int $userId): bool|array
    {
        return $this->calendarRepo->getExternalCalendar($id, $this->currentUserId() ?? 0);
    }

    /**
     * Returns the raw iCal content for an external calendar, using a
     * session-based cache with a 30 minute time to live.
     *
     * Looks up the cached content for the given calendar in the session and
     * returns it when still fresh. Otherwise it resolves the external
     * calendar's URL, fetches its content (with SSRF protection via
     * {@see loadIcalUrl()}), stores it in the session cache and returns it.
     * Any fetch failure (or a body that is not iCal) is logged and resolves to an
     * empty calendar, which the browser's iCal parser accepts.
     *
     * @param  int  $calId  The external calendar id.
     * @param  int  $userId  Retained for signature compatibility; the underlying read is pinned to
     *                       the session user via getExternalCalendar().
     * @return string The iCal content, or an empty calendar when unavailable.
     *
     * @api
     */
    #[RequiresPermission(CalendarPermissions::VIEW)]
    public function getCachedExternalCalendarContent(int $calId, int $userId): string
    {
        $cacheTime = 60 * 30; // 30min

        if (! session()->exists('calendarCache')) {
            session(['calendarCache' => []]);
        }

        $isCacheFresh = session()->exists('calendarCache.'.$calId)
            && session()->exists('calendarCache.'.$calId.'.lastUpdate')
            && session('calendarCache.'.$calId.'.lastUpdate') > time() - $cacheTime;

        if ($isCacheFresh) {
            return (string) session('calendarCache.'.$calId.'.content');
        }

        $cal = $this->getExternalCalendar($calId, $userId);

        if (! isset($cal['url'])) {
            return self::EMPTY_ICAL_CALENDAR;
        }

        try {
            // loadIcalUrl includes SSRF protection.
            $content = self::normalizeIcalContent($this->loadIcalUrl($cal['url']));
        } catch (\Exception $e) {
            // The message can carry the feed URL, and private iCal URLs embed an access token.
            Log::warning('External calendar '.$calId.' could not be loaded ('.$e::class.').');

            return self::EMPTY_ICAL_CALENDAR;
        }

        // A feed that isn't iCal (an HTML login/error page, e.g. a non-public Google Calendar
        // address) crashed the browser's iCal parser and hid every event without any log (#3165).
        if (! self::looksLikeIcalCalendar($content)) {
            Log::warning('External calendar '.$calId.' did not return iCal data (check that the address is the public/secret iCal address).');

            return self::EMPTY_ICAL_CALENDAR;
        }

        session(['calendarCache.'.$calId.'.lastUpdate' => time()]);
        session(['calendarCache.'.$calId.'.content' => $content]);

        return $content;
    }

    /**
     * Whether a (normalized) feed body is a complete iCal calendar: it must start with
     * BEGIN:VCALENDAR and end with END:VCALENDAR, so HTML pages and truncated downloads are
     * rejected instead of being cached and handed to the browser parser.
     *
     * @param  string  $content  Feed body after {@see normalizeIcalContent()}.
     */
    public static function looksLikeIcalCalendar(string $content): bool
    {
        // RFC 5545 property names and values like VCALENDAR are case-insensitive.
        $upperContent = strtoupper(rtrim($content));

        return str_starts_with($upperContent, 'BEGIN:VCALENDAR')
            && str_ends_with($upperContent, 'END:VCALENDAR');
    }

    /**
     * Strip what the browser's iCal parser chokes on but servers commonly send: a UTF-8 byte
     * order mark and leading whitespace before BEGIN:VCALENDAR.
     *
     * @param  string  $content  Raw feed body.
     * @return string The feed body, starting at its first line.
     */
    public static function normalizeIcalContent(string $content): string
    {
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }

        return ltrim($content);
    }

    /**
     * Edits an external-calendar subscription. The repository scopes the update to the session
     * user (WHERE userId = session), so a foreign id is a no-op.
     *
     * @api
     */
    #[RequiresPermission(CalendarPermissions::EDIT)]
    public function editExternalCalendar(array $values, int $id): void
    {
        $this->calendarRepo->editGUrl($values, $id);
    }

    /**
     * Whether your calendar shows date-only plans (Planned days with no time). On by default.
     *
     * @return bool False when you turned "Show planned days on my calendar" off.
     *
     * @api
     */
    #[RequiresPermission(CalendarPermissions::VIEW)]
    public function getShowPlannedDays(): bool
    {
        return $this->showsPlannedDays((int) session('userdata.id'));
    }

    /**
     * Turns "Show planned days on my calendar" on or off for you. Applies to the Leantime
     * calendar, the dashboard calendar, the mobile calendar and your iCal feed.
     *
     * @param  bool  $show  True to show date-only plans as all-day items.
     * @return bool The setting as saved.
     *
     * @api
     */
    #[RequiresPermission(CalendarPermissions::VIEW)]
    public function saveShowPlannedDays(bool $show): bool
    {
        $userId = (int) session('userdata.id');
        $key = 'usersettings.'.$userId.'.'.self::SHOW_PLANNED_DAYS_SETTING;

        // On is the default, so only "off" is stored.
        if ($show) {
            $this->settingsRepo->deleteSetting($key);
        } else {
            $this->settingsRepo->saveSetting($key, '0');
        }

        return $show;
    }

    /**
     * Whether a person's calendar shows date-only plans. Private, so it isn't reachable over
     * JSON-RPC with someone else's id.
     *
     * @param  int  $userId  The calendar's owner.
     */
    private function showsPlannedDays(int $userId): bool
    {
        if ($userId <= 0) {
            return true;
        }

        return (string) $this->settingsRepo->getSetting('usersettings.'.$userId.'.'.self::SHOW_PLANNED_DAYS_SETTING) !== '0';
    }

    /**
     * Retrieves all external calendars for a given user.
     *
     * @param  int  $userId  Retained for signature/RPC compatibility but IGNORED — the list is
     *                       always scoped to the SESSION user, closing the cross-user param spoof.
     * @return array|false The external calendars or false if none found
     *
     * @api
     */
    #[RequiresPermission(CalendarPermissions::VIEW)]
    public function getMyExternalCalendars(int $userId): array|false
    {
        return $this->calendarRepo->getMyExternalCalendars($this->currentUserId() ?? 0);
    }

    /**
     * Adds a new external calendar URL.
     *
     * @param  array  $values  The calendar values (url, name, colorClass)
     *
     * @api
     */
    #[RequiresPermission(CalendarPermissions::CREATE)]
    public function addExternalCalendarUrl(array $values): void
    {
        $this->calendarRepo->addGUrl($values);

        CalendarConnected::dispatch(kind: 'external_calendar');
    }

    /**
     * Retrieves iCal calendar by user hash and calendar hash.
     *
     * @param  string  $userHash  The hash of the user.
     * @param  string  $calHash  The hash of the calendar.
     * @return IcalCalendar The iCal calendar generated from the calendar events.
     *
     * @throws MissingParameterException If either user hash or calendar hash is empty.
     * @throws NotFoundException If the hashes don't match a user's iCal feed.
     *
     * Not @api: served by the PUBLIC, hash-authenticated /calendar/ical route (no session). The
     * userHash+calHash secrets ARE the credential; exposing it over JSON-RPC would let a caller
     * brute-force feeds. The Ical controller calls it internally.
     */
    public function getIcalByHash(string $userHash, string $calHash): IcalCalendar
    {

        if (empty($userHash) || empty($calHash)) {
            throw new MissingParameterException('userHash and calendar hash are required');
        }

        $calendarEvents = $this->calendarRepo->getCalendarBySecretHash($userHash, $calHash);

        // false = the hashes don't match a feed. An empty array is a valid feed with no events
        // yet and is served as an empty calendar, so calendar apps keep the subscription.
        if ($calendarEvents === false) {
            throw new NotFoundException('Calendar could not be retrieved');
        }

        // The feed is fetched without a login, so the owner's timezone comes from the session
        // value the repository sets for the feed owner — not the request's (default) timezone.
        $ownerTimezone = (string) (session('usersettings.timezone') ?: 'UTC');

        $eventObjects = [];
        // Create array of event objects for ical generator
        foreach ($calendarEvents as $event) {

            try {

                $description = str_replace("\r\n", '\\n', strip_tags($event['description']));

                // Timed events go out in UTC ("...Z"). A TZID-qualified local time is read as a
                // floating wall-clock time by consumers that don't resolve VTIMEZONE (including
                // Leantime's own calendar import), which shifted events by the zone offset
                // (#3114). All-day events need the owner's calendar date, so they keep the
                // owner's timezone.
                $isAllDay = $event['allDay'] === true;
                $eventTimezone = $isAllDay ? $ownerTimezone : 'UTC';
                $startsAt = dtHelper()->parseDbDateTime($event['dateFrom'])->setTimezone($eventTimezone);
                $endsAt = dtHelper()->parseDbDateTime($event['dateTo'])->setTimezone($eventTimezone);

                // An all-day DTEND is exclusive and must come after DTSTART (RFC 5545). A planned
                // day has no Work End, so it would go out with DTEND equal to DTSTART: send the
                // next day instead.
                if ($isAllDay && $endsAt->lessThanOrEqualTo($startsAt)) {
                    $endsAt = $startsAt->addDay();
                }

                $currentEvent = IcalEvent::create()
                    ->image(BASE_URL.'/dist/images/favicon.png', 'image/png', Display::badge())
                    ->startsAt($startsAt)
                    ->endsAt($endsAt)
                    ->name($event['title'])
                    ->description($description)
                    ->uniqueIdentifier($event['id'])
                    ->url($event['url'] ?? '');

                if ($isAllDay) {
                    $currentEvent->fullDay();
                }

                if ($event['eventType'] == 'ticket' && $event['dateContext'] == 'due') {
                    $currentEvent->alertMinutesBefore(30, $this->language->__('text.ical.todo_is_due'));
                }

                // A planned day (date-only Work Start) has no start time to be alerted about. A
                // time box spanning whole days is all-day too, and keeps its alarm.
                if ($event['eventType'] == 'ticket' && $event['dateContext'] == 'edit' && empty($event['plannedDay'])) {
                    $currentEvent->alertMinutesBefore(5, $this->language->__('text.ical.todo_start_alert'));
                }

                $eventObjects[] = $currentEvent;

            } catch (\Exception $e) {
                // Do not include event in ical
                Log::error($e);
            }
        }

        $icalCalendar = IcalCalendar::create($this->language->__('text.ical_title'))->event($eventObjects);

        return $icalCalendar;
    }

    /**
     * Internal: builds the calendar feed (personal events + ticket due/edit events) for a GIVEN
     * user id. Deliberately NOT @api — it trusts the $userId param. The web caller passes the
     * session id; RPC callers must use {@see getMyCalendar()}, which pins to the session user.
     * Reading a calendar needs calendar.view, as getMyCalendar() does (MCP tools call this method).
     *
     * @param  int  $userId  The user whose calendar to build
     * @param  null|string|CarbonImmutable  $from  Optional start of the window
     * @param  null|string|CarbonImmutable  $until  Optional end of the window
     * @param  bool  $includeDoneTickets  Include To-Dos in a DONE status (dashboard widget can hide them)
     * @return array<int, array<string, mixed>> FullCalendar-shaped event arrays
     */
    #[RequiresPermission(CalendarPermissions::VIEW)]
    public function getCalendar(int $userId, null|string|CarbonImmutable $from = null, null|string|CarbonImmutable $until = null, bool $includeDoneTickets = true): array
    {
        // Convert date parameters to Carbon instances if they're strings
        if (is_string($from)) {
            $from = CarbonImmutable::parse($from, dtHelper()->userNow()->getTimezone());
        }
        if (is_string($until)) {
            $until = CarbonImmutable::parse($until, dtHelper()->userNow()->getTimezone());
        }

        // Get tickets and filter by date range
        $ticketService = app()->make(Tickets::class);
        $dbTickets = $ticketService->getOpenUserTicketsThisWeekAndLater($userId, '', $includeDoneTickets, onCalendar: [
            'from' => $from?->formatDateTimeForDb(),
            'until' => $until?->formatDateTimeForDb(),
        ]);

        $tickets = [];
        if (isset($dbTickets['thisWeek']['tickets'])) {
            $tickets = array_merge($tickets, $dbTickets['thisWeek']['tickets']);
        }

        if (isset($dbTickets['later']['tickets'])) {
            $tickets = array_merge($tickets, $dbTickets['later']['tickets']);
        }

        if (isset($dbTickets['overdue']['tickets'])) {
            $tickets = array_merge($tickets, $dbTickets['overdue']['tickets']);
        }

        $dbUserEvents = $this->calendarRepo->getAll($userId, $from, $until);

        $timezone = dtHelper()->userNow()->getTimezone()->getName();
        $showPlannedDays = $this->showsPlannedDays($userId);

        $newValues = [];
        foreach ($dbUserEvents as $value) {
            $allDay = filter_var($value['allDay'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            // An event saved without an end stays on the calendar, ending when it starts.
            $end = dtHelper()->isValidDateString($value['dateTo'] ?? '') ? $value['dateTo'] : ($value['dateFrom'] ?? '');

            // Filter events by date range if specified. Use dtHelper()
            // rather than CarbonImmutable::parse directly so the
            // existing isValidDateString() guard catches MySQL zero-date
            // sentinel (`0000-00-00 00:00:00`), epoch sentinel
            // (`1969-12-31 00:00:00`), and empty values BEFORE parsing,
            // and so the parse itself respects Leantime's DB timezone.
            // Without this, one bad row took down the entire getCalendar
            // response with a -32000 server error.
            if ($from || $until) {
                try {
                    $eventStart = dtHelper()->parseDbDateTime($value['dateFrom'] ?? '');
                    $eventEnd = dtHelper()->parseDbDateTime($end);
                } catch (\Exception) {
                    // Invalid stored date — skip this event rather than
                    // killing the feed. SQL audit + cleanup of zero-date
                    // rows is a separate operations task.
                    continue;
                }

                if ($from && $eventEnd < $from) {
                    continue;
                }
                if ($until && $eventStart > $until) {
                    continue;
                }
            }

            $newValues[] = [
                'title' => $value['description'],
                'allDay' => $allDay,
                'description' => '',
                'dateFrom' => $value['dateFrom'],
                'dateTo' => $end,
                'id' => $value['id'],
                'projectId' => '',
                'eventType' => 'calendar',
                'dateContext' => 'plan',
                'backgroundColor' => 'var(--accent1)',
                'borderColor' => 'var(--accent1)',
                'url' => BASE_URL.'/calendar/showMyCalendar/#/calendar/editEvent/'.$value['id'],
            ];
        }

        if (count($tickets)) {
            $statusLabelsArray = [];

            foreach ($tickets as $ticket) {
                $statusLabelsArray[$ticket['projectId']] ??= $ticketService->getStatusLabels(
                    $ticket['projectId']
                );

                if (isset($statusLabelsArray[$ticket['projectId']][$ticket['status']])) {
                    $statusName = $statusLabelsArray[$ticket['projectId']][$ticket['status']]['name'];
                    $statusColor = $this->calendarRepo->classColorMap[$statusLabelsArray[$ticket['projectId']][$ticket['status']]['class']];
                } else {
                    $statusName = '';
                    $statusColor = 'var(--grey)';
                }

                $backgroundColor = 'var(--accent2)';

                // The due date and the planned time are two entries, each with its own dates: one can
                // be in the window without the other.
                $dueDate = dtHelper()->isValidDateString($ticket['dateToFinish'])
                    ? dtHelper()->parseDbDateTime($ticket['dateToFinish'])
                    : null;

                if ($dueDate !== null && ! ($from && $dueDate < $from) && ! ($until && $dueDate > $until)) {

                    $context = '❕ '.$this->language->__('label.due_todo');

                    // Detect if the due date has no specific time set (stored as end-of-day 23:59:59).
                    // If so, treat it as an all-day event to avoid timezone boundary issues
                    // that cause the event to appear on two days in the calendar.
                    $isEndOfDay = $dueDate->setTimezone($timezone)->format('H:i:s') === '23:59:59'; // the person's day
                    $allDay = $isEndOfDay;

                    $newValues[] = $this->mapEventData(
                        title: $context.$ticket['headline'].' ('.$statusName.')',
                        description: $ticket['description'],
                        allDay: $allDay,
                        id: $ticket['id'],
                        projectId: $ticket['projectId'],
                        eventType: 'ticket',
                        dateContext: 'due',
                        backgroundColor: $backgroundColor,
                        borderColor: $statusColor,
                        dateFrom: $ticket['dateToFinish'],
                        dateTo: $ticket['dateToFinish'],
                        projectName: $ticket['projectName'] ?? null,
                        headline: $ticket['headline'],
                    );
                }

                if (dtHelper()->isValidDateString($ticket['editFrom'])) {

                    // A date-only Work Start is a plan for the day, not a time box. It shows as
                    // all-day rather than as a zero-length event at midnight, unless the person
                    // turned "Show planned days" off.
                    $isPlannedDay = WorkStart::isDateOnly($ticket['editFrom'], $ticket['editTo'] ?? null, $timezone);
                    if ($isPlannedDay && ! $showPlannedDays) {
                        continue;
                    }

                    // Guard editTo the same way editFrom is guarded: a ticket can
                    // have a planned start but no (or a sentinel) end date, and
                    // parseDbDateTime() throws on empty/zero-date values — which
                    // previously took down the whole calendar feed with a 500.
                    $dateFrom = dtHelper()->parseDbDateTime($ticket['editFrom']);
                    $hasValidEditTo = dtHelper()->isValidDateString($ticket['editTo'] ?? '');
                    $dateTo = $hasValidEditTo
                        ? dtHelper()->parseDbDateTime($ticket['editTo'])
                        : $dateFrom;

                    // Planned time that runs into or out of the window is on the calendar, too.
                    if (($from && max($dateFrom, $dateTo) < $from) || ($until && $dateFrom > $until)) {
                        continue;
                    }

                    $allDay = $isPlannedDay || $dateFrom->diffInDays($dateTo) >= 1;

                    $context = $isPlannedDay
                        ? $this->language->__('label.planned_day_prefix')
                        : $this->language->__('label.planned_edit');

                    $newValues[] = $this->mapEventData(
                        title: $context.$ticket['headline'].' ('.$statusName.')',
                        description: $ticket['description'],
                        allDay: $allDay,
                        id: $ticket['id'],
                        projectId: $ticket['projectId'],
                        eventType: 'ticket',
                        dateContext: 'edit',
                        backgroundColor: $backgroundColor,
                        borderColor: $statusColor,
                        dateFrom: $ticket['editFrom'],
                        dateTo: $hasValidEditTo ? $ticket['editTo'] : $ticket['editFrom'],
                        projectName: $ticket['projectName'] ?? null,
                        headline: $ticket['headline'],
                    );
                }
            }
        }

        return $newValues;
    }

    /**
     * Session-scoped calendar feed (personal events + ticket due/edit events) for the
     * authenticated user. Mobile's calendar tab calls this; the optional from/until window lets
     * it fetch just the visible month.
     *
     * getCalendar() itself is internal-only — it trusts an arbitrary $userId — so this wrapper is
     * the API entry point and pins the read to the session user (no spoofable param).
     *
     * @param  null|string|CarbonImmutable  $from  Optional ISO start of the window
     * @param  null|string|CarbonImmutable  $until  Optional ISO end of the window
     * @return array<int, array<string, mixed>> FullCalendar-shaped event arrays
     *
     * @api
     */
    #[RequiresPermission(CalendarPermissions::VIEW)]
    public function getMyCalendar(null|string|CarbonImmutable $from = null, null|string|CarbonImmutable $until = null): array
    {
        $userId = $this->currentUserId() ?? 0;
        if ($userId === 0) {
            return [];
        }

        return $this->getCalendar($userId, $from, $until);
    }

    /**
     * The signed-in user's calendar between two dates, as FullCalendar events. For the calendars on
     * the page (calendarController.js, entrySource); getMyCalendar() has the entries themselves.
     *
     * @param  string  $from  First moment, ISO 8601.
     * @param  string  $until  Last moment, ISO 8601.
     * @param  bool  $hideDone  Whether to leave out done to-dos.
     * @return array<int, array<string, mixed>> See {@see FullCalendarSources::events()}.
     *
     * @api
     */
    #[RequiresPermission(CalendarPermissions::VIEW)]
    public function getMyCalendarView(string $from, string $until, bool $hideDone = false): array
    {
        $userId = $this->currentUserId() ?? 0;
        if ($userId === 0) {
            return [];
        }

        return FullCalendarSources::events($this->getCalendar($userId, $from, $until, includeDoneTickets: ! $hideDone));
    }

    /**
     * Fits items into the authenticated user's free time, starting at $from, working hours only.
     * It only plans: nothing is written. MCP's breakdownTask and scheduleDay use it, then save
     * the times themselves.
     *
     * With $keepOrder the items are a sequence (the steps of one task): each one starts after the
     * one before it ends, and a step that doesn't fit in what's left of a day moves to the next
     * day with every step after it. Without it the items are independent (a day plan): higher
     * priority first, then longer first, each in the first free slot it fits.
     *
     * Busy time is the user's calendar (events, scheduled to-dos) in that window. The window is at
     * most MAX_PLAN_DAYS (60) days: a later $until is moved back to 60 days after $from. An item
     * longer than the working day is reported as unscheduled straight away.
     *
     * Days and working hours are on the user's own clock (their timezone setting), daylight saving
     * included. Working hours left out come from the user's profile (My Profile, work hours). Without
     * profile hours, or with hours that run past midnight, the planner uses 09:00 to 18:00. The
     * result's 'workday' says which hours were used and where they came from.
     *
     * @param  array<int, mixed>  $items  Arrays, each with 'duration' in minutes (default 30) and, without
     *                                    $keepOrder, an optional 'priority' (higher first, default 3).
     *                                    Other keys are passed through.
     * @param  CarbonImmutable|string  $from  Earliest start, user timezone ISO 8601. Its time counts: 14:00 starts at 14:00.
     * @param  CarbonImmutable|string|null  $until  Last day to use (its date counts, not its time). Defaults to 7 days after $from; at most 60 days after it.
     * @param  bool  $keepOrder  Keep the items in the given order (see above).
     * @param  string|null  $workdayStart  Start of working hours, HH:MM (24-hour). Null or '': from the profile.
     * @param  string|null  $workdayEnd  End of working hours, HH:MM (24-hour), after $workdayStart. Null or '': from the profile.
     * @return array{scheduled: array<int, array<string, mixed>>, unscheduled: array<int, array<string, mixed>>, workday: array{start: string, end: string, note: string}}
     *                                                                                                                                                                     Scheduled items gain 'dateFrom' and 'dateTo' (ISO 8601, in $from's timezone).
     *                                                                                                                                                                     'workday' holds the hours used and a sentence saying where they came from.
     *
     * @throws ValidationException When a duration isn't a whole number of minutes, or the working hours aren't HH:MM with the end after the start.
     *
     * @api
     */
    #[RequiresPermission(CalendarPermissions::VIEW)]
    public function planInFreeTime(
        array $items,
        CarbonImmutable|string $from,
        CarbonImmutable|string|null $until = null,
        bool $keepOrder = false,
        ?string $workdayStart = null,
        ?string $workdayEnd = null,
    ): array {
        $from = is_string($from) ? dtHelper()->parseUserDateTime($from) : $from;
        $until = is_string($until) && $until !== '' ? dtHelper()->parseUserDateTime($until) : ($until instanceof CarbonImmutable ? $until : $from->addDays(7));

        // Plan on the person's own clock, so each day's working hours follow it across a daylight
        // saving change (an ISO 8601 date carries a fixed offset). Times come back in $from's timezone.
        $outputTimezone = $from->getTimezone();
        $planTimezone = session('usersettings.timezone') ?: $outputTimezone;
        $from = $from->setTimezone($planTimezone);
        // $until names the last day, whatever its time or offset: that whole day on the person's clock.
        $until = CarbonImmutable::parse($until->format('Y-m-d'), $planTimezone)->endOfDay();
        // Each day costs two calendar reads, so the window is capped.
        $until = min($until, $from->addDays(self::MAX_PLAN_DAYS));
        $iso = fn (CarbonImmutable $time): string => $time->setTimezone($outputTimezone)->toIso8601String();

        $workday = $this->workdayHours($workdayStart, $workdayEnd);
        $workdayStart = $workday['start'];
        $workdayEnd = $workday['end'];
        $workdayMinutes = $this->workdayMinutes($workdayStart, $workdayEnd);

        $pending = array_values($items);

        // A zero, negative, fractional or non-numeric duration would move a slot or the cursor
        // backwards, or be cut short.
        $invalid = array_keys(array_filter($pending, fn ($item): bool => ! is_array($item)
            || (array_key_exists('duration', $item) && (filter_var($item['duration'], FILTER_VALIDATE_INT) === false || (int) $item['duration'] <= 0))));
        if ($invalid !== []) {
            $message = 'Each item needs a duration of at least 1 whole minute (item '.implode(', ', array_map(fn (int $i): int => $i + 1, $invalid)).').';

            throw new ValidationException(['duration' => [$message]], $message);
        }

        // An item longer than the working day never fits. Independent items report it now rather
        // than looking for a day it fits in; a sequence stops at it below.
        $tooLong = [];
        if (! $keepOrder) {
            $tooLong = array_values(array_filter($pending, fn (array $item): bool => (int) ($item['duration'] ?? 30) > $workdayMinutes));
            $pending = array_values(array_filter($pending, fn (array $item): bool => (int) ($item['duration'] ?? 30) <= $workdayMinutes));
        }

        if (! $keepOrder) {
            // Stable sort: equal items keep their given order.
            usort($pending, fn (array $a, array $b): int => [(int) ($b['priority'] ?? 3), (int) ($b['duration'] ?? 30)] <=> [(int) ($a['priority'] ?? 3), (int) ($a['duration'] ?? 30)]);
        }

        $scheduled = [];

        for ($day = $from->startOfDay(); $day <= $until && $pending !== []; $day = $day->addDay()) {
            $workStart = $this->timeOn($day, $workdayStart);
            $workEnd = $this->timeOn($day, $workdayEnd);
            $cursor = max($workStart, $from);

            if ($cursor >= $workEnd) {
                continue;
            }

            $slots = $this->freeSlots($cursor, $workEnd);

            if ($keepOrder) {
                // A step longer than a whole working day can never be placed, and the steps after
                // it must not go ahead of it: stop here and report them all. The working day is
                // measured on the clock, so a day shortened by a daylight saving change doesn't
                // stop a step that fits on the days after it.
                if ((int) ($pending[0]['duration'] ?? 30) > $workdayMinutes) {
                    break;
                }

                while ($pending !== []) {
                    $minutes = (int) ($pending[0]['duration'] ?? 30);
                    $placed = null;

                    foreach ($slots as $slot) {
                        $start = max($slot['start'], $cursor);
                        if ($slot['end']->getTimestamp() - $start->getTimestamp() >= $minutes * 60) {
                            $placed = $start;
                            break;
                        }
                    }

                    if ($placed === null) {
                        break;
                    }

                    $cursor = $placed->addMinutes($minutes);
                    // The planned times win over any dateFrom/dateTo the item came with.
                    $scheduled[] = ['dateFrom' => $iso($placed), 'dateTo' => $iso($cursor)] + array_shift($pending);
                }

                continue;
            }

            $left = [];
            foreach ($pending as $item) {
                $minutes = (int) ($item['duration'] ?? 30);
                $placed = false;

                foreach ($slots as $key => $slot) {
                    if ($slot['end']->getTimestamp() - $slot['start']->getTimestamp() >= $minutes * 60) {
                        $end = $slot['start']->addMinutes($minutes);
                        $scheduled[] = ['dateFrom' => $iso($slot['start']), 'dateTo' => $iso($end)] + $item;
                        $slots[$key]['start'] = $end;

                        // Leftovers under 15 minutes aren't worth offering.
                        if ($slots[$key]['end']->getTimestamp() - $end->getTimestamp() < 900) {
                            unset($slots[$key]);
                        }

                        $placed = true;
                        break;
                    }
                }

                if (! $placed) {
                    $left[] = $item;
                }
            }
            $pending = $left;
        }

        return ['scheduled' => $scheduled, 'unscheduled' => array_merge($pending, $tooLong), 'workday' => $workday];
    }

    /**
     * The working hours to plan in: the ones given, and for any left out the user's profile hours.
     * Without profile hours, or with profile hours that end on the next day (a night shift), that
     * part is 09:00 to 18:00: a plan stays within one day. 'note' says which hours were used and
     * where they came from, for the person.
     *
     * @return array{start: string, end: string, note: string}
     */
    private function workdayHours(?string $start, ?string $end): array
    {
        $start = $start === '' ? null : $start;
        $end = $end === '' ? null : $end;

        if ($start !== null && $end !== null) {
            return ['start' => $start, 'end' => $end, 'note' => "Working hours used: {$start} to {$end}."];
        }

        $profile = $this->profileWorkday();
        $used = ['start' => $start ?? $profile['start'], 'end' => $end ?? $profile['end']];
        $hours = "{$used['start']} to {$used['end']}";

        $note = match (true) {
            $start !== null || $end !== null => $profile['source'] === 'profile'
                ? "Working hours used: {$hours}. The one not given is from the person's profile."
                : "Working hours used: {$hours}. The one not given is the default.",
            $profile['source'] === 'profile' => "Working hours used: {$hours}, from the person's profile.",
            $profile['source'] === 'overnight' => "Working hours used: {$hours}. The person's profile hours, {$profile['profileHours']}, run past midnight, and a plan stays within one day.",
            default => "Working hours used: {$hours}. The person has no work hours in their profile.",
        };

        return $used + ['note' => $note];
    }

    /**
     * The user's work hours from their profile as HH:MM, or 09:00 to 18:00 when there are none or
     * they run past midnight. 'source' is profile, none or overnight; 'profileHours' names the
     * profile's hours when they run past midnight.
     *
     * @return array{start: string, end: string, source: string, profileHours: string}
     */
    private function profileWorkday(): array
    {
        $default = ['start' => '09:00', 'end' => '18:00', 'source' => 'none', 'profileHours' => ''];
        $hours = app()->make(Users::class)->getMyWorkHours();

        if ($hours === null) {
            return $default;
        }

        [$startHour, $endHour] = [$hours['workStart'], $hours['workEnd']];
        $start = sprintf('%02d:00', $startHour);
        $end = sprintf('%02d:00', $endHour);

        if ($endHour < $startHour) {
            return ['source' => 'overnight', 'profileHours' => "{$start} to {$end}"] + $default;
        }

        return ['start' => $start, 'end' => $end, 'source' => 'profile', 'profileHours' => ''];
    }

    /**
     * Minutes between the start and end of the working day.
     *
     * @throws ValidationException When either isn't HH:MM (24-hour) or the end isn't after the start.
     */
    private function workdayMinutes(string $workdayStart, string $workdayEnd): int
    {
        $minutes = [];
        foreach ([$workdayStart, $workdayEnd] as $time) {
            if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $time, $match) !== 1) {
                $message = "Working hours must be HH:MM, 24-hour (for example 09:00); got \"{$time}\".";

                throw new ValidationException(['workday' => [$message]], $message);
            }
            $minutes[] = (int) $match[1] * 60 + (int) $match[2];
        }

        if ($minutes[1] <= $minutes[0]) {
            $message = "The working day must end after it starts ({$workdayStart} to {$workdayEnd}).";

            throw new ValidationException(['workday' => [$message]], $message);
        }

        return $minutes[1] - $minutes[0];
    }

    /**
     * The given HH:MM on $day, in $day's timezone.
     */
    private function timeOn(CarbonImmutable $day, string $time): CarbonImmutable
    {
        $parts = explode(':', $time);

        return $day->setTime((int) $parts[0], (int) ($parts[1] ?? 0));
    }

    /**
     * The authenticated user's free time between $start and $end (same day): the gaps between
     * their calendar entries and scheduled to-dos, sorted.
     *
     * @return array<int, array{start: CarbonImmutable, end: CarbonImmutable}>
     */
    private function freeSlots(CarbonImmutable $start, CarbonImmutable $end): array
    {
        $dayFrom = $start->startOfDay();
        $dayTo = $start->endOfDay();
        $busy = [];

        foreach ($this->getMyCalendar($dayFrom, $dayTo) as $entry) {
            try {
                $busy[] = ['start' => dtHelper()->parseDbDateTime($entry['dateFrom'] ?? ''), 'end' => dtHelper()->parseDbDateTime($entry['dateTo'] ?? '')];
            } catch (\Exception) {
                continue;
            }
        }

        // Scheduled to-dos are read on their own too: the calendar feed leaves out a time box that
        // crosses midnight or whose to-do is due outside this day. Overlaps merge below.
        $tasks = app()->make(Tickets::class)->getScheduledTasks($dayFrom, $dayTo, $this->currentUserId());
        foreach ($tasks['totalTasks'] ?? [] as $task) {
            if (! empty($task['editFrom']) && ! empty($task['editTo'])) {
                $busy[] = ['start' => dtHelper()->parseDbDateTime($task['editFrom']), 'end' => dtHelper()->parseDbDateTime($task['editTo'])];
            }
        }

        // Stored times are UTC: show the plan in the timezone it was asked in.
        $busy = array_map(fn (array $period): array => [
            'start' => $period['start']->setTimezone($start->getTimezone()),
            'end' => $period['end']->setTimezone($start->getTimezone()),
        ], $busy);
        usort($busy, fn (array $a, array $b): int => $a['start'] <=> $b['start']);

        $slots = [];
        $cursor = $start;

        foreach ($busy as $period) {
            if ($period['end'] <= $cursor || $period['start'] >= $end) {
                continue;
            }

            if ($period['start'] > $cursor) {
                $slots[] = ['start' => $cursor, 'end' => min($period['start'], $end)];
            }

            $cursor = max($cursor, $period['end']);
        }

        if ($cursor < $end) {
            $slots[] = ['start' => $cursor, 'end' => $end];
        }

        return $slots;
    }

    /**
     * The authenticated user's personal iCal subscription URL (hash-authenticated feed). Already
     * session-scoped — it takes no userId. Mobile surfaces this so the user can subscribe their
     * device calendar.
     *
     * @return string The full iCal feed URL
     *
     * @throws MissingParameterException When the user has no iCal feed configured (maps to RPC -32602)
     *
     * @api
     */
    #[RequiresPermission(CalendarPermissions::VIEW)]
    public function getICalUrl(): string
    {
        $userId = -1;
        if (! empty(session('userdata.id'))) {
            $userId = session('userdata.id');
        }

        $userHash = hash('sha1', $userId.$this->config->sessionPassword);
        $icalHash = $this->settingsRepo->getSetting('usersettings.'.$userId.'.icalSecret');

        if (empty($icalHash)) {
            throw new MissingParameterException('User has no iCal feed configured');
        }

        return BASE_URL.'/calendar/ical/'.$icalHash.'_'.$userHash;
    }

    /**
     * Resolves an iCal request token into the iCal calendar.
     *
     * The token follows the same `{icalHash}_{userHash}` format produced by
     * {@see getICalUrl()}. It may arrive either as the request id (the raw
     * `{icalHash}_{userHash}` string) or embedded as the third dot-separated
     * segment of the frontcontroller `act` value
     * (`calendar.ical.{icalHash}_{userHash}`).
     *
     * @param  string  $token  The raw id token, may be empty.
     * @param  string  $act  The frontcontroller act string, may be empty.
     * @return IcalCalendar The iCal calendar for the resolved hashes.
     *
     * @throws MissingParameterException If the token does not contain both hashes.
     * @throws \Exception If the calendar could not be retrieved.
     *
     * Not @api: the entry point for the PUBLIC, hash-authenticated /calendar/ical route (no
     * session) — the Ical controller calls it directly. Not exposed via JSON-RPC (delegates to
     * getIcalByHash, where the hashes are the credential).
     */
    public function getIcalByRequestToken(string $token, string $act = ''): IcalCalendar
    {
        $actParts = explode('.', $act);

        if (count($actParts) === 3) {
            $rawToken = $actParts[2];
        } else {
            $rawToken = $token;
        }

        $idParts = explode('_', $rawToken);

        if (count($idParts) !== 2) {
            throw new MissingParameterException('iCal token must contain both an iCal hash and a user hash');
        }

        // idParts[0] = iCal hash (calHash), idParts[1] = user hash.
        return $this->getIcalByHash($idParts[1], $idParts[0]);
    }

    /**
     * External-calendar events (from the user's subscribed iCal feeds) for the authenticated user.
     * Already session-scoped — it keys off session('userdata.id') with no spoofable param. Mobile
     * merges these into its calendar view.
     *
     * @param  null|string|CarbonImmutable  $from  Optional ISO start of the window
     * @param  null|string|CarbonImmutable  $until  Optional ISO end of the window
     * @return array<int, array<string, mixed>> Array of external calendar events
     *
     * @api
     */
    #[RequiresPermission(CalendarPermissions::VIEW)]
    public function getExternalCalendarEvents(null|string|CarbonImmutable $from = null, null|string|CarbonImmutable $until = null): array
    {
        $cacheKey = 'calendar.external.'.session('userdata.id');
        $cached = Cache::get($cacheKey);
        if (is_array($cached) && $cached !== []) {
            return $cached;
        }

        // Get all external calendars for the user
        $externalCalendars = $this->calendarRepo->getMyExternalCalendars(session('userdata.id'));

        if (empty($externalCalendars)) {
            return [];
        }

        $allEvents = [];

        // Convert date parameters to Carbon instances if they're strings
        try {
            if (is_string($from)) {
                $from = CarbonImmutable::parse($from, dtHelper()->userNow()->getTimezone());
            }
            if (is_string($until)) {
                $until = CarbonImmutable::parse($until, dtHelper()->userNow()->getTimezone());
            }
        } catch (\Exception $e) {
            Log::error('Error converting date parameters to Carbon instances: '.$e->getMessage());
            Log::error($e);

            return [];
        }

        foreach ($externalCalendars as $calendar) {
            try {
                // Load the iCal data using existing functionality
                $icalContent = $this->loadIcalUrl($calendar['url']);

                // Parse the iCal data into events
                $parser = new \ICal\ICal;
                $parser->initString($icalContent);

                $events = $parser->events();

                // Filter events by date range if specified
                if ($from || $until) {
                    $userTimezone = dtHelper()->userNow()->getTimezone(); // floating (no TZ) iCal times are local
                    $events = array_filter($events, function ($event) use ($from, $until, $userTimezone): bool {
                        $eventStart = CarbonImmutable::parse($event->dtstart, $userTimezone);
                        $eventEnd = isset($event->dtend) ? CarbonImmutable::parse($event->dtend, $userTimezone) : $eventStart;

                        if ($from && $eventEnd < $from) {
                            return false;
                        }
                        if ($until && $eventStart > $until) {
                            return false;
                        }

                        return true;
                    });
                }

                // Transform each event into our standard format
                foreach ($events as $event) {

                    if (Str::endsWith($event->dtstart, 'Z')) {
                        $dtstart = dtHelper()->parseDbDateTime($event->dtstart)->formatDateTimeForDb();
                    } else {
                        $dtstart = dtHelper()->parseUserDateTime($event->dtstart)->formatDateTimeForDb();
                    }

                    if (Str::endsWith($event->dtend, 'Z')) {
                        $dtend = dtHelper()->parseDbDateTime($event->dtend)->formatDateTimeForDb();
                    } else {
                        $dtend = dtHelper()->parseUserDateTime($event->dtend)->formatDateTimeForDb();
                    }

                    $allEvents[] = [
                        'title' => $event->summary,
                        'description' => $event->description ?? '',
                        'dateFrom' => $dtstart,
                        'dateTo' => $dtend,
                        'allDay' => isset($event->dtstart_array[3]) ? false : true,
                        'id' => $event->uid,
                        'projectId' => '',
                        'eventType' => 'external',
                        'dateContext' => 'plan',
                        'backgroundColor' => $calendar['colorClass'],
                        'borderColor' => $calendar['colorClass'],
                        'url' => $event->url ?? '',
                        'source' => $calendar['name'],
                    ];
                }

            } catch (\Exception $e) {
                // Log error but continue with other calendars
                Log::error("Error fetching calendar {$calendar['name']}: ".$e->getMessage());

                continue;
            }
        }

        Cache::put('calendar.external.'.session('userdata.id'), $allEvents, 240);

        return $allEvents;
    }

    /**
     * Load an iCal URL and return its contents.
     *
     * The fetch goes through {@see OutboundHttpClient}: the URL (and every redirect hop) is checked
     * by the SSRF guard, the connection is pinned to the validated address so the host can't be
     * re-resolved to an internal one, and connect/total timeouts bound the request.
     *
     * @param  string  $url  The URL of the iCal feed.
     * @return string The iCal content.
     *
     * @throws \Exception If the URL is unsafe or there is an error loading the URL.
     */
    public function loadIcalUrl(string $url): string
    {
        if (str_contains($url, 'webcal://')) {
            $url = str_replace('webcal://', 'https://', $url);
        }

        try {
            $response = $this->outboundHttpClient->get($url, [
                'headers' => [
                    'Accept' => 'text/calendar',
                    'User-Agent' => 'Leantime Calendar Integration v'.$this->config->appVersion,
                ],
            ]);
        } catch (\InvalidArgumentException) {
            throw new \Exception('Refused to fetch iCal feed: URL failed SSRF safety check');
        } catch (\Throwable $e) {
            throw new \Exception('Error loading iCal feed: '.$e->getMessage());
        }

        if ($response->getStatusCode() == 200) {
            return (string) $response->getBody();
        }

        throw new \Exception('Failed to load iCal feed: HTTP '.$response->getStatusCode());
    }

    public function generateIcalHash()
    {

        if (empty(session('userdata.id'))) {
            throw new \Exception('Session id is not set.');
        }

        $uuid = Uuid::uuid4();
        $icalHash = $uuid->toString();

        $this->settingsRepo->saveSetting('usersettings.'.session('userdata.id').'.icalSecret', $icalHash);

        CalendarConnected::dispatch(kind: 'ical_feed');

    }

    /**
     * Generates an event array for fullcalendar.io frontend.
     *
     * A to-do's event carries its project's name (`projectName`), which the calendars show on its
     * own line above the title; personal events have none. `headline` is the to-do's name alone, for
     * the month views: `title` also says what the date is and which status the to-do has.
     */
    private function mapEventData(
        string $title,
        ?string $description,
        bool $allDay,
        ?int $id,
        ?int $projectId,
        string $eventType,
        string $dateContext,
        ?string $backgroundColor,
        ?string $borderColor,
        ?string $dateFrom,
        ?string $dateTo,
        ?string $projectName = null,
        ?string $headline = null,
    ): array {
        // Ticket records in MySQL can legitimately have NULL for any of
        // the user-facing optional fields here (description, dates, colours)
        // AND for the foreign-key-style id columns (orphaned tickets, soft-
        // deleted projects, etc.). PHP 8's strict-type declarations rejected
        // those with a hard 500. Widening the genuinely-nullable params to
        // accept null and coercing to safe defaults (empty string / 0)
        // in the output preserves the payload shape for calendar
        // consumers — both mobile and web expect strings + numeric ids
        // — without rewriting every call site or pre-filtering at the
        // query layer.
        return [
            'title' => $title,
            'allDay' => $allDay,
            'description' => $description ?? '',
            'dateFrom' => $dateFrom ?? '',
            'dateTo' => $dateTo ?? '',
            'id' => $id ?? 0,
            'projectId' => $projectId ?? 0,
            'projectName' => $projectName ?? '',
            'headline' => $headline ?? '',
            'eventType' => $eventType,
            'dateContext' => $dateContext,
            'backgroundColor' => $backgroundColor ?? '',
            'borderColor' => $borderColor ?? '',
            'url' => BASE_URL.'/dashboard/home/#/tickets/showTicket/'.($id ?? 0),
        ];
    }
}

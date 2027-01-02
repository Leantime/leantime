<?php

namespace Unit\app\Domain\Calendar\Services;

use GuzzleHttp\Psr7\Response;
use Leantime\Core\Configuration\Environment;
use Leantime\Core\Exceptions\MissingParameterException;
use Leantime\Core\Language;
use Leantime\Core\Support\OutboundHttpClient;
use Leantime\Domain\Calendar\Repositories\Calendar as CalendarRepository;
use Leantime\Domain\Menu\Repositories\Menu;
use Leantime\Domain\Setting\Repositories\Setting;
use Leantime\Domain\Tickets\Services\Tickets;
use Spatie\IcalendarGenerator\Components\Calendar as IcalCalendar;
use Unit\TestCase;

final class CalendarServiceTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    protected $calendarRepository;

    protected $language;

    protected $settingsRepository;

    protected $config;

    protected $calendar;

    /**
     * The test object
     *
     * @var Menu
     */
    protected $menu;

    protected function setUp(): void
    {

        parent::setUp();

        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }

        $this->calendarRepository = $this->make(CalendarRepository::class);
        $this->language = $this->make(Language::class);
        $this->settingsRepository = $this->make(Setting::class, [
            'getSetting' => 'secret',
        ]);
        $this->config = $this->make(Environment::class, [
            'sessionPassword' => '123abc',
        ]);

        // Load class to be tested
        $this->calendar = new \Leantime\Domain\Calendar\Services\Calendar(
            calendarRepo: $this->calendarRepository,
            language: $this->language,
            settingsRepo: $this->settingsRepository,
            config: $this->config,
            outboundHttpClient: $this->make(\Leantime\Core\Support\OutboundHttpClient::class)

        );

    }

    protected function _after()
    {
        $this->calendar = null;
    }

    // Write tests below

    /**
     * Test GetMenuTypes method
     */
    public function test_get_i_cal_url()
    {

        // Sha is generated from id -1 and sessionpassword 123abc
        $sha = 'ba62fbd0d08f6607d6b3213dcccc1b50f4d82f19';
        $url = $this->calendar->getICalUrl(1);

        $this->assertEquals(BASE_URL.'/calendar/ical/secret_'.$sha, $url, 'hash is not correct');

    }

    /**
     * A token that does not split into exactly two hashes must throw.
     */
    public function test_get_ical_by_request_token_rejects_malformed_token()
    {
        $this->expectException(MissingParameterException::class);

        // No underscore -> only one part -> invalid.
        $this->calendar->getIcalByRequestToken('notavalidtoken');
    }

    /**
     * A token taken from the request id (no 3-part act) must parse into
     * userHash/calHash and route them to the repository correctly.
     */
    public function test_get_ical_by_request_token_parses_id_token_and_routes_hashes()
    {
        $capturedUserHash = null;
        $capturedCalHash = null;

        $calendarRepo = $this->make(CalendarRepository::class, [
            'getCalendarBySecretHash' => function (string $userHash, string $calHash) use (&$capturedUserHash, &$capturedCalHash): array {
                $capturedUserHash = $userHash;
                $capturedCalHash = $calHash;

                return [
                    [
                        'id' => 1,
                        'title' => 'Event',
                        'description' => 'desc',
                        'dateFrom' => '2025-04-16 10:00:00',
                        'dateTo' => '2025-04-16 11:00:00',
                        'allDay' => false,
                        'eventType' => 'calendar',
                        'dateContext' => 'plan',
                        'url' => '',
                    ],
                ];
            },
        ]);

        $service = new \Leantime\Domain\Calendar\Services\Calendar(
            calendarRepo: $calendarRepo,
            language: $this->language,
            settingsRepo: $this->settingsRepository,
            config: $this->config,
            outboundHttpClient: $this->make(\Leantime\Core\Support\OutboundHttpClient::class)
        );

        // Token format is {icalHash}_{userHash}.
        $result = $service->getIcalByRequestToken('calhash123_userhash456');

        $this->assertInstanceOf(IcalCalendar::class, $result);
        $this->assertEquals('userhash456', $capturedUserHash, 'user hash should come from the second token segment');
        $this->assertEquals('calhash123', $capturedCalHash, 'cal hash should come from the first token segment');
    }

    /**
     * When the frontcontroller act value carries the token as its third
     * dot-separated segment it must take precedence over the id token.
     */
    public function test_get_ical_by_request_token_prefers_act_segment()
    {
        $capturedUserHash = null;
        $capturedCalHash = null;

        $calendarRepo = $this->make(CalendarRepository::class, [
            'getCalendarBySecretHash' => function (string $userHash, string $calHash) use (&$capturedUserHash, &$capturedCalHash): array {
                $capturedUserHash = $userHash;
                $capturedCalHash = $calHash;

                return [
                    [
                        'id' => 1,
                        'title' => 'Event',
                        'description' => 'desc',
                        'dateFrom' => '2025-04-16 10:00:00',
                        'dateTo' => '2025-04-16 11:00:00',
                        'allDay' => false,
                        'eventType' => 'calendar',
                        'dateContext' => 'plan',
                        'url' => '',
                    ],
                ];
            },
        ]);

        $service = new \Leantime\Domain\Calendar\Services\Calendar(
            calendarRepo: $calendarRepo,
            language: $this->language,
            settingsRepo: $this->settingsRepository,
            config: $this->config,
            outboundHttpClient: $this->make(\Leantime\Core\Support\OutboundHttpClient::class)
        );

        // act = calendar.ical.{icalHash}_{userHash}; id token is ignored.
        $result = $service->getIcalByRequestToken('ignored', 'calendar.ical.actcal_actuser');

        $this->assertInstanceOf(IcalCalendar::class, $result);
        $this->assertEquals('actuser', $capturedUserHash, 'user hash should come from the act segment');
        $this->assertEquals('actcal', $capturedCalHash, 'cal hash should come from the act segment');
    }

    // ---- permission-engine authorization ---------------------------------

    /** Builds the service with a stubbed repo + PermissionService, as the session user (id 1). */
    private function makeServiceWithPermissions(
        CalendarRepository $repo,
        \Leantime\Core\Auth\Permissions\PermissionService $perms
    ): \Leantime\Domain\Calendar\Services\Calendar {
        session(['userdata.id' => 1]);

        $service = new \Leantime\Domain\Calendar\Services\Calendar(
            calendarRepo: $repo,
            language: $this->language,
            settingsRepo: $this->settingsRepository,
            config: $this->config,
            outboundHttpClient: $this->make(\Leantime\Core\Support\OutboundHttpClient::class)
        );
        $service->setPermissionService($perms);

        return $service;
    }

    /** PermissionService stub: currentUserCan returns the given value for every key. */
    private function permissions(bool $allow): \Leantime\Core\Auth\Permissions\PermissionService
    {
        return $this->make(\Leantime\Core\Auth\Permissions\PermissionService::class, [
            'currentUserCan' => fn (): bool => $allow,
            'authorize' => fn (): null => null,
        ]);
    }

    public function test_patch_only_forwards_allowlisted_event_columns(): void
    {
        $patched = null;
        $repo = $this->make(CalendarRepository::class, [
            'getEvent' => fn (): array => ['id' => 5, 'userId' => 1],
            'patch' => function ($id, $params) use (&$patched): bool {
                $patched = [$id, $params];

                return true;
            },
        ]);
        $service = $this->makeServiceWithPermissions($repo, $this->permissions(false));

        $this->assertTrue($service->patch(5, ['id' => 99, 'userId' => 2, 'dateFrom' => '2026-01-01 10:00:00', 'act' => 'x']));
        $this->assertSame([5, ['dateFrom' => '2026-01-01 10:00:00']], $patched, 'id/userId must never reach the repository');
    }

    public function test_get_event_returns_own_event(): void
    {
        $repo = $this->make(CalendarRepository::class, [
            'getEvent' => fn (): array => ['id' => 5, 'userId' => 1, 'description' => 'mine'],
        ]);
        // can(MANAGE) = false, but the session user (1) owns the event.
        $service = $this->makeServiceWithPermissions($repo, $this->permissions(false));

        $this->assertSame(1, $service->getEvent(5)['userId']);
    }

    public function test_get_event_soft_denies_foreign_event_without_manage(): void
    {
        $repo = $this->make(CalendarRepository::class, [
            'getEvent' => fn (): array => ['id' => 5, 'userId' => 2, 'description' => 'someone else'],
        ]);
        // Event owned by user 2; session user 1 lacks calendar.manage → soft-deny.
        $service = $this->makeServiceWithPermissions($repo, $this->permissions(false));

        $this->assertFalse($service->getEvent(5));
    }

    public function test_get_event_allows_foreign_event_with_manage(): void
    {
        $repo = $this->make(CalendarRepository::class, [
            'getEvent' => fn (): array => ['id' => 5, 'userId' => 2, 'description' => 'someone else'],
        ]);
        // calendar.manage (admin+) is the cross-user override.
        $service = $this->makeServiceWithPermissions($repo, $this->permissions(true));

        $this->assertSame(2, $service->getEvent(5)['userId']);
    }

    public function test_get_external_calendar_ignores_passed_userid_and_uses_session(): void
    {
        $capturedUserId = null;
        $repo = $this->make(CalendarRepository::class, [
            'getExternalCalendar' => function ($id, $userId) use (&$capturedUserId): array {
                $capturedUserId = $userId;

                return ['id' => $id, 'url' => 'https://example.com/cal.ics'];
            },
        ]);
        $service = $this->makeServiceWithPermissions($repo, $this->permissions(true));

        // Caller passes a FOREIGN userId (99); the service must query as the session user (1).
        $service->getExternalCalendar(7, 99);

        $this->assertSame(1, $capturedUserId, 'external calendar lookup must use the session user, not the passed id');
    }

    public function test_get_my_external_calendars_ignores_passed_userid_and_uses_session(): void
    {
        $capturedUserId = null;
        $repo = $this->make(CalendarRepository::class, [
            'getMyExternalCalendars' => function ($userId) use (&$capturedUserId): array {
                $capturedUserId = $userId;

                return [];
            },
        ]);
        $service = $this->makeServiceWithPermissions($repo, $this->permissions(true));

        $service->getMyExternalCalendars(99);

        $this->assertSame(1, $capturedUserId, 'calendar list must use the session user, not the passed id');
    }

    public function test_rpc_surface_is_locked(): void
    {
        $reflect = fn (string $m): string|false => (new \ReflectionMethod(\Leantime\Domain\Calendar\Services\Calendar::class, $m))->getDocComment();
        $isApi = fn (string $m): bool => ($d = $reflect($m)) !== false && preg_match('/^\s*\*\s*@api\b/m', $d) === 1;
        $gate = function (string $m): ?string {
            $attrs = (new \ReflectionMethod(\Leantime\Domain\Calendar\Services\Calendar::class, $m))
                ->getAttributes(\Leantime\Core\Auth\Permissions\RequiresPermission::class);

            return $attrs === [] ? null : $attrs[0]->newInstance()->permission;
        };

        // The iCal feed methods are served by the public hash-authed route — never RPC-callable.
        $this->assertFalse($isApi('getIcalByHash'), 'getIcalByHash must not be @api');
        $this->assertFalse($isApi('getIcalByRequestToken'), 'getIcalByRequestToken must not be @api');

        // Every @api method carries a calendar.* dispatch gate.
        $expected = [
            'getEvent' => 'calendar.view',
            'getExternalCalendar' => 'calendar.view',
            'getMyExternalCalendars' => 'calendar.view',
            'getCachedExternalCalendarContent' => 'calendar.view',
            'addEvent' => 'calendar.create',
            'addExternalCalendarUrl' => 'calendar.create',
            'editEvent' => 'calendar.edit',
            'editExternalCalendar' => 'calendar.edit',
            'patch' => 'calendar.edit',
            'delEvent' => 'calendar.delete',
            'deleteGCal' => 'calendar.delete',
            'getShowPlannedDays' => 'calendar.view',
            'saveShowPlannedDays' => 'calendar.view',
        ];
        foreach ($expected as $method => $permission) {
            $this->assertTrue($isApi($method), "$method should stay @api");
            $this->assertSame($permission, $gate($method), "$method must carry the $permission gate");
        }
    }

    // ---- calendar feed robustness ----------------------------------------

    /**
     * Regression for #3536: a ticket with a valid planned start (editFrom) but an
     * empty/sentinel editTo used to throw in parseDbDateTime(), 500-ing the whole
     * "My Work" calendar feed and leaving the dashboard widget loading forever.
     * editTo must now be guarded and fall back to editFrom.
     */
    public function test_get_calendar_survives_ticket_with_empty_edit_to(): void
    {
        $repo = $this->make(CalendarRepository::class, [
            'getAll' => fn (): array => [],
        ]);

        $ticket = [
            'id' => 10,
            'headline' => 'Planned task',
            'description' => '',
            'projectId' => 3,
            'status' => 3,
            'dateToFinish' => '',                 // invalid -> due-date block is skipped
            'editFrom' => '2026-06-18 09:00:00',  // valid planned start
            'editTo' => '',                       // empty end date -> previously threw
        ];

        $tickets = $this->make(Tickets::class, [
            'getOpenUserTicketsThisWeekAndLater' => fn (): array => ['thisWeek' => ['tickets' => [$ticket]]],
            'getStatusLabels' => fn (): array => [],
        ]);
        app()->instance(Tickets::class, $tickets);

        $service = new \Leantime\Domain\Calendar\Services\Calendar(
            calendarRepo: $repo,
            language: $this->language,
            settingsRepo: $this->settingsRepository,
            config: $this->config,
            outboundHttpClient: $this->make(\Leantime\Core\Support\OutboundHttpClient::class)
        );

        $events = $service->getCalendar(1);

        $editEvents = array_values(array_filter(
            $events,
            fn (array $event): bool => ($event['dateContext'] ?? null) === 'edit'
        ));

        $this->assertCount(1, $editEvents, 'the planned-edit event should still be produced (no exception)');
        $this->assertSame('2026-06-18 09:00:00', $editEvents[0]['dateFrom']);
        $this->assertSame(
            '2026-06-18 09:00:00',
            $editEvents[0]['dateTo'],
            'editTo should fall back to editFrom when empty'
        );
    }

    /**
     * A date-only Work Start is a planned day. It shows as all-day (not a zero-length event at
     * midnight) by default, and is left out when the person turns "Show planned days" off.
     * Time-boxed Work Starts always show.
     */
    public function test_get_calendar_shows_planned_days_all_day_unless_hidden(): void
    {
        session(['usersettings.timezone' => 'America/Los_Angeles']);
        app()->forgetInstance(\Leantime\Core\Support\DateTimeHelper::class);

        $plannedDay = [
            'id' => 21, 'headline' => 'Draft the survey', 'description' => '', 'projectId' => 3, 'projectName' => 'Food Pantry', 'status' => 3,
            'dateToFinish' => '',
            'editFrom' => '2026-11-24 08:00:00', // midnight in Los Angeles
            'editTo' => null,
        ];
        $timeBoxed = [
            'id' => 22, 'headline' => 'Coaching call', 'description' => '', 'projectId' => 3, 'status' => 3,
            'dateToFinish' => '',
            'editFrom' => '2026-11-24 22:00:00', // 14:00 in Los Angeles
            'editTo' => '2026-11-24 23:30:00',
        ];

        app()->instance(Tickets::class, $this->make(Tickets::class, [
            'getOpenUserTicketsThisWeekAndLater' => fn (): array => ['thisWeek' => ['tickets' => [$plannedDay, $timeBoxed]]],
            'getStatusLabels' => fn (): array => [],
        ]));

        $editEvents = function (string $setting): array {
            $service = new \Leantime\Domain\Calendar\Services\Calendar(
                calendarRepo: $this->make(CalendarRepository::class, ['getAll' => fn (): array => []]),
                language: $this->language,
                settingsRepo: $this->make(Setting::class, ['getSetting' => $setting]),
                config: $this->config,
                outboundHttpClient: $this->make(\Leantime\Core\Support\OutboundHttpClient::class)
            );

            $events = array_values(array_filter($service->getCalendar(1), fn (array $e): bool => ($e['dateContext'] ?? null) === 'edit'));

            return array_combine(array_column($events, 'id'), $events);
        };

        $shown = $editEvents('');
        $this->assertSame([21, 22], array_keys($shown), 'planned days show by default');
        $this->assertTrue($shown[21]['allDay'], 'a planned day shows as all-day, not at midnight');
        $this->assertFalse($shown[22]['allDay']);
        $this->assertSame('Food Pantry', $shown[21]['projectName'], 'a to-do event carries its project, shown on its own line');
        $this->assertSame('', $shown[22]['projectName'], 'no project name in the row: empty, never missing');
        $this->assertStringNotContainsString('Food Pantry', $shown[21]['title'], 'the title itself stays as it was');
        $this->assertSame('Draft the survey', $shown[21]['headline'], 'the name alone, for the month views');
        $this->assertStringContainsString('Draft the survey (', $shown[21]['title'], 'calendar apps read the title: it keeps the status');

        $hidden = $editEvents('0');
        $this->assertSame([22], array_keys($hidden), 'turned off, only the time box shows');
        $this->assertFalse($hidden[22]['allDay']);

        app()->forgetInstance(\Leantime\Core\Support\DateTimeHelper::class);
    }

    /**
     * With dates, the due date and the planned time are looked at one by one: a to-do due next month
     * keeps the hours planned for it this month, and planned time that runs past midnight shows on
     * both days.
     */
    public function test_get_calendar_with_dates_keeps_each_entry_inside_them(): void
    {
        $todo = fn (int $id, string $due, ?string $from, ?string $to): array => [
            'id' => $id, 'headline' => 'To-do '.$id, 'description' => '', 'projectId' => 3, 'status' => 3,
            'dateToFinish' => $due, 'editFrom' => $from, 'editTo' => $to,
        ];
        $asked = null;
        app()->instance(Tickets::class, $this->make(Tickets::class, [
            'getOpenUserTicketsThisWeekAndLater' => function ($userId, $projectId = null, bool $includeDoneTickets = false, bool $includeMilestones = false, ?int $limit = null, ?int $offset = null, ?string $group = null, ?array $onCalendar = null) use (&$asked, $todo): array {
                $asked = $onCalendar;

                return ['later' => ['tickets' => [
                    $todo(1, '2026-12-20 12:00:00', '2026-11-10 09:00:00', '2026-11-10 10:00:00'),
                    $todo(2, '2026-11-12 12:00:00', '2026-10-01 09:00:00', '2026-10-01 10:00:00'),
                    $todo(3, '', '2026-10-31 20:00:00', '2026-11-01 02:00:00'),
                ]]];
            },
            'getStatusLabels' => fn () => [],
        ]));
        $service = new \Leantime\Domain\Calendar\Services\Calendar(
            calendarRepo: $this->make(CalendarRepository::class, ['getAll' => fn () => []]),
            language: $this->language,
            settingsRepo: $this->settingsRepository,
            config: $this->config,
            outboundHttpClient: $this->make(OutboundHttpClient::class)
        );

        $events = $service->getCalendar(1, '2026-11-01T00:00:00Z', '2026-11-30T23:59:59Z');

        $this->assertSame(['1 edit', '2 due', '3 edit'], array_map(fn (array $event): string => $event['id'].' '.$event['dateContext'], $events));
        $this->assertSame(['from' => '2026-11-01 00:00:00', 'until' => '2026-11-30 23:59:59'], $asked);
    }

    public function test_get_calendar_shows_an_event_saved_without_an_end(): void
    {
        app()->instance(Tickets::class, $this->make(Tickets::class, [
            'getOpenUserTicketsThisWeekAndLater' => fn () => [],
            'getStatusLabels' => fn () => [],
        ]));
        $service = new \Leantime\Domain\Calendar\Services\Calendar(
            calendarRepo: $this->make(CalendarRepository::class, ['getAll' => fn () => [
                ['id' => 1, 'description' => 'No end', 'allDay' => 'false', 'dateFrom' => '2026-11-10 09:00:00', 'dateTo' => '0000-00-00 00:00:00'],
                ['id' => 2, 'description' => 'Empty end', 'allDay' => 'true', 'dateFrom' => '2026-11-11 00:00:00', 'dateTo' => null],
            ]]),
            language: $this->language,
            settingsRepo: $this->settingsRepository,
            config: $this->config,
            outboundHttpClient: $this->make(OutboundHttpClient::class)
        );

        $events = $service->getCalendar(1, '2026-11-01T00:00:00Z', '2026-11-30T23:59:59Z');

        $this->assertSame(['2026-11-10 09:00:00', '2026-11-11 00:00:00'], array_column($events, 'dateTo'));
    }

    /** The calendars on the page get the signed-in person's entries, ready for FullCalendar. */
    public function test_the_calendar_view_is_the_signed_in_persons(): void
    {
        session(['userdata.id' => 7]);
        $asked = [];
        $service = $this->make(\Leantime\Domain\Calendar\Services\Calendar::class, [
            'getCalendar' => function (...$arguments) use (&$asked): array {
                $asked = $arguments;

                return [['id' => 5, 'eventType' => 'calendar', 'title' => 'Dentist', 'dateFrom' => '2026-12-24 09:00:00', 'dateTo' => '2026-12-24 10:00:00']];
            },
        ]);

        $view = $service->getMyCalendarView('2026-12-01T00:00:00.000Z', '2026-12-31T00:00:00.000Z', hideDone: true);

        $this->assertSame(['Dentist', '#/calendar/editEvent/5'], [$view[0]['title'], $view[0]['url']]);
        $this->assertSame([7, '2026-12-01T00:00:00.000Z', '2026-12-31T00:00:00.000Z', false], array_values($asked));

        session()->forget('userdata');
        $this->assertSame([], $service->getMyCalendarView('2026-12-01T00:00:00.000Z', '2026-12-31T00:00:00.000Z'));
    }

    public function test_show_planned_days_is_on_by_default_and_saved_per_person_when_off(): void
    {
        session(['userdata.id' => 7]);
        $saved = [];
        $deleted = [];

        $service = new \Leantime\Domain\Calendar\Services\Calendar(
            calendarRepo: $this->calendarRepository,
            language: $this->language,
            settingsRepo: $this->make(Setting::class, [
                'saveSetting' => function ($key, $value) use (&$saved): bool {
                    $saved[$key] = $value;

                    return true;
                },
                'deleteSetting' => function ($key) use (&$deleted): bool {
                    $deleted[] = $key;

                    return true;
                },
                'getSetting' => function ($key) use (&$saved) {
                    return $saved[$key] ?? false;
                },
            ]),
            config: $this->config,
            outboundHttpClient: $this->make(\Leantime\Core\Support\OutboundHttpClient::class)
        );

        $this->assertTrue($service->getShowPlannedDays(), 'on by default');

        $this->assertFalse($service->saveShowPlannedDays(false));
        $this->assertSame(['usersettings.7.calendar.showPlannedDays' => '0'], $saved);
        $this->assertFalse($service->getShowPlannedDays());

        $this->assertTrue($service->saveShowPlannedDays(true));
        $this->assertSame(['usersettings.7.calendar.showPlannedDays'], $deleted, 'turning it back on clears the stored "off"');
    }

    /**
     * #3236: the dashboard calendar widget can hide done To-Dos. getCalendar() forwards the flag
     * to the ticket query and keeps including them by default (existing callers unchanged).
     */
    public function test_get_calendar_forwards_include_done_tickets_flag(): void
    {
        $includeDoneArgs = new \ArrayObject;

        $tickets = $this->make(Tickets::class, [
            'getOpenUserTicketsThisWeekAndLater' => function ($userId, $projectId = null, bool $includeDoneTickets = false) use ($includeDoneArgs): array {
                $includeDoneArgs->append($includeDoneTickets);

                return [];
            },
        ]);
        app()->instance(Tickets::class, $tickets);

        $service = new \Leantime\Domain\Calendar\Services\Calendar(
            calendarRepo: $this->make(CalendarRepository::class, ['getAll' => fn (): array => []]),
            language: $this->language,
            settingsRepo: $this->settingsRepository,
            config: $this->config,
            outboundHttpClient: $this->make(\Leantime\Core\Support\OutboundHttpClient::class)
        );

        $service->getCalendar(1);
        $service->getCalendar(1, includeDoneTickets: false);

        $this->assertSame([true, false], $includeDoneArgs->getArrayCopy());
    }

    /**
     * Builds a Calendar service whose outbound client records each request it would send.
     *
     * @param  \ArrayObject  $sentRequests  Collects [url, options] pairs.
     */
    private function calendarWithOutboundClient(\ArrayObject $sentRequests, ?\Closure $answer = null): \Leantime\Domain\Calendar\Services\Calendar
    {
        $outboundClient = $this->make(OutboundHttpClient::class, [
            'get' => function (string $url, array $options) use ($sentRequests, $answer) {
                $sentRequests->append([$url, $options]);

                return $answer !== null ? $answer($url) : new \GuzzleHttp\Psr7\Response(200, [], 'BEGIN:VCALENDAR');
            },
        ]);

        return new \Leantime\Domain\Calendar\Services\Calendar(
            calendarRepo: $this->calendarRepository,
            language: $this->language,
            settingsRepo: $this->settingsRepository,
            config: $this->config,
            outboundHttpClient: $outboundClient,
        );
    }

    public function test_load_ical_url_fetches_through_the_pinned_outbound_client(): void
    {
        $sentRequests = new \ArrayObject;

        $content = $this->calendarWithOutboundClient($sentRequests)->loadIcalUrl('webcal://cal.example.test/feed.ics');

        $this->assertSame('BEGIN:VCALENDAR', $content);
        $this->assertCount(1, $sentRequests);
        $this->assertSame('https://cal.example.test/feed.ics', $sentRequests[0][0]);
        $this->assertSame('text/calendar', $sentRequests[0][1]['headers']['Accept']);
    }

    public function test_load_ical_url_reports_a_refused_url(): void
    {
        $sentRequests = new \ArrayObject;
        $calendar = $this->calendarWithOutboundClient($sentRequests, function (): never {
            throw new \InvalidArgumentException('refused');
        });

        $this->expectExceptionMessage('Refused to fetch iCal feed: URL failed SSRF safety check');

        $calendar->loadIcalUrl('http://169.254.169.254/latest/meta-data/');
    }

    public function test_load_ical_url_refuses_internal_address_with_the_real_client(): void
    {
        $handlerCalls = new \ArrayObject;
        $handler = new class($handlerCalls) extends \GuzzleHttp\Handler\CurlHandler
        {
            public function __construct(private readonly \ArrayObject $calls) {}

            public function __invoke($request, array $options): never
            {
                $this->calls->append($request);

                throw new \LogicException('No request may be sent to a refused URL');
            }
        };

        $calendar = new \Leantime\Domain\Calendar\Services\Calendar(
            calendarRepo: $this->calendarRepository,
            language: $this->language,
            settingsRepo: $this->settingsRepository,
            config: $this->config,
            outboundHttpClient: new OutboundHttpClient($handler),
        );

        try {
            $calendar->loadIcalUrl('http://127.0.0.1:8080/admin.ics');
            $this->fail('An internal address must be refused');
        } catch (\Exception $e) {
            $this->assertStringContainsString('SSRF safety check', $e->getMessage());
        }

        $this->assertCount(0, $handlerCalls);
    }

    /**
     * A calendar service whose repository returns $events for the feed owner.
     *
     * @param  array<int, array<string, mixed>>  $events
     */
    private function calendarWithFeedEvents(array $events): \Leantime\Domain\Calendar\Services\Calendar
    {
        return new \Leantime\Domain\Calendar\Services\Calendar(
            calendarRepo: $this->make(CalendarRepository::class, ['getCalendarBySecretHash' => fn (): array => $events]),
            language: $this->language,
            settingsRepo: $this->settingsRepository,
            config: $this->config,
            outboundHttpClient: $this->make(OutboundHttpClient::class)
        );
    }

    public function test_ical_feed_emits_timed_events_in_utc(): void
    {
        // The feed owner's zone; a TZID-qualified local time would be read as floating (#3114).
        session(['usersettings.timezone' => 'Europe/Zurich']);

        $ics = $this->calendarWithFeedEvents([[
            'id' => 1, 'title' => 'Meeting', 'description' => '', 'url' => '',
            'dateFrom' => '2025-04-16 08:00:00', 'dateTo' => '2025-04-16 09:00:00',
            'allDay' => false, 'eventType' => 'calendar', 'dateContext' => 'plan',
        ]])->getIcalByRequestToken('cal_user')->get();

        $this->assertStringContainsString('DTSTART:20250416T080000Z', $ics);
        $this->assertStringContainsString('DTEND:20250416T090000Z', $ics);
        $this->assertStringNotContainsString('DTSTART;TZID', $ics);
    }

    public function test_ical_feed_keeps_all_day_events_on_the_owners_date(): void
    {
        session(['usersettings.timezone' => 'Europe/Zurich']);

        // Midnight 17 April in Zurich is 22:00 UTC on the 16th.
        $ics = $this->calendarWithFeedEvents([[
            'id' => 2, 'title' => 'Offsite', 'description' => '', 'url' => '',
            'dateFrom' => '2025-04-16 22:00:00', 'dateTo' => '2025-04-17 21:59:00',
            'allDay' => true, 'eventType' => 'calendar', 'dateContext' => 'plan',
        ]])->getIcalByRequestToken('cal_user')->get();

        $this->assertMatchesRegularExpression('/DTSTART[^:\\r\\n]*VALUE=DATE:20250417/', $ics);
    }

    /**
     * A planned day has no start time, so it gets no start alarm. A time box that spans whole
     * days is all-day too, but it has a real start and keeps its alarm.
     */
    public function test_ical_feed_skips_the_start_alarm_only_for_planned_days(): void
    {
        session(['usersettings.timezone' => 'America/Los_Angeles']);

        $event = fn (int $id, bool $plannedDay): array => [
            'id' => $id, 'title' => 'To-do '.$id, 'description' => '', 'url' => '',
            'dateFrom' => '2026-11-24 08:00:00', 'dateTo' => '2026-11-26 08:00:00',
            'allDay' => true, 'eventType' => 'ticket', 'dateContext' => 'edit', 'plannedDay' => $plannedDay,
        ];

        $planned = $this->calendarWithFeedEvents([$event(31, true)])->getIcalByRequestToken('cal_user')->get();
        $timeBox = $this->calendarWithFeedEvents([$event(32, false)])->getIcalByRequestToken('cal_user')->get();

        $this->assertStringNotContainsString('BEGIN:VALARM', $planned);
        $this->assertStringContainsString('BEGIN:VALARM', $timeBox);
    }

    /**
     * A planned day has no Work End, so its event ends where it starts. An all-day DTEND is
     * exclusive and must come after DTSTART, so the feed sends the next day.
     */
    public function test_ical_feed_ends_a_single_planned_day_on_the_next_day(): void
    {
        session(['usersettings.timezone' => 'America/Los_Angeles']);

        // Midnight 24 November in Los Angeles is 08:00 UTC.
        $ics = $this->calendarWithFeedEvents([[
            'id' => 33, 'title' => 'Planned: To-do 33', 'description' => '', 'url' => '',
            'dateFrom' => '2026-11-24 08:00:00', 'dateTo' => '2026-11-24 08:00:00',
            'allDay' => true, 'eventType' => 'ticket', 'dateContext' => 'edit', 'plannedDay' => true,
        ]])->getIcalByRequestToken('cal_user')->get();

        $this->assertMatchesRegularExpression('/DTSTART[^:\r\n]*VALUE=DATE:20261124/', $ics);
        $this->assertMatchesRegularExpression('/DTEND[^:\r\n]*VALUE=DATE:20261125/', $ics);
    }

    public function test_ical_feed_without_events_is_an_empty_calendar_not_an_error(): void
    {
        // #4018: a valid feed with no events yet threw "Calendar could not be retrieved" (404),
        // so calendar apps could not subscribe.
        $ics = $this->calendarWithFeedEvents([])->getIcalByRequestToken('cal_user')->get();

        $this->assertStringContainsString('BEGIN:VCALENDAR', $ics);
        $this->assertStringNotContainsString('BEGIN:VEVENT', $ics);
    }

    public function test_ical_feed_with_hashes_that_match_no_user_throws(): void
    {
        $service = new \Leantime\Domain\Calendar\Services\Calendar(
            calendarRepo: $this->make(CalendarRepository::class, ['getCalendarBySecretHash' => false]),
            language: $this->language,
            settingsRepo: $this->settingsRepository,
            config: $this->config,
            outboundHttpClient: $this->make(OutboundHttpClient::class)
        );

        $this->expectException(\Leantime\Core\Exceptions\NotFoundException::class);
        $this->expectExceptionMessage('Calendar could not be retrieved');

        $service->getIcalByRequestToken('wrongcal_user');
    }

    public function test_normalize_ical_content_strips_bom_and_leading_whitespace(): void
    {
        $normalized = \Leantime\Domain\Calendar\Services\Calendar::normalizeIcalContent("\xEF\xBB\xBF\r\n BEGIN:VCALENDAR");

        $this->assertSame('BEGIN:VCALENDAR', $normalized);
    }

    public function test_only_complete_calendars_are_accepted(): void
    {
        $calendar = \Leantime\Domain\Calendar\Services\Calendar::class;

        $this->assertTrue($calendar::looksLikeIcalCalendar("BEGIN:VCALENDAR\r\nEND:VCALENDAR\r\n"));
        $this->assertTrue($calendar::looksLikeIcalCalendar("begin:vcalendar\r\nend:VCalendar\r\n"), 'RFC 5545 names are case-insensitive');
        $this->assertFalse($calendar::looksLikeIcalCalendar('<html>BEGIN:VCALENDAR</html>'));
        $this->assertFalse($calendar::looksLikeIcalCalendar("BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\n"), 'a truncated download is rejected');
    }

    public function test_external_calendar_that_is_not_ical_resolves_to_an_empty_calendar(): void
    {
        session(['userdata' => ['id' => 1], 'calendarCache' => []]);

        $calendarRepo = $this->make(CalendarRepository::class, [
            'getExternalCalendar' => fn (): array => ['id' => 9, 'url' => 'https://calendar.example.test/basic.ics'],
        ]);
        $outboundClient = $this->make(OutboundHttpClient::class, [
            'get' => fn (): Response => new \GuzzleHttp\Psr7\Response(200, [], '<html>Sign in</html>'),
        ]);

        $calendar = new \Leantime\Domain\Calendar\Services\Calendar(
            calendarRepo: $calendarRepo,
            language: $this->language,
            settingsRepo: $this->settingsRepository,
            config: $this->config,
            outboundHttpClient: $outboundClient,
        );

        $content = $calendar->getCachedExternalCalendarContent(9, 1);

        $this->assertSame(\Leantime\Domain\Calendar\Services\Calendar::EMPTY_ICAL_CALENDAR, $content, 'an HTML page must never reach the browser iCal parser (#3165)');
        $this->assertFalse(session()->exists('calendarCache.9.content'), 'a failed fetch must not be cached');
    }

    /**
     * An event's title may come as "title" (it is stored as the description), and a missing title
     * or date says which field is missing instead of failing with a server error.
     */
    public function test_add_event_takes_title_and_names_a_missing_field(): void
    {
        $saved = null;
        $calendar = new \Leantime\Domain\Calendar\Services\Calendar(
            calendarRepo: $this->make(CalendarRepository::class, [
                'addEvent' => function (array $values) use (&$saved) {
                    $saved = $values;

                    return false;
                },
            ]),
            language: $this->language,
            settingsRepo: $this->settingsRepository,
            config: $this->config,
            outboundHttpClient: $this->make(OutboundHttpClient::class),
        );

        $calendar->addEvent(['title' => 'Dentist', 'dateFrom' => '2027-01-05 09:00:00', 'dateTo' => '2027-01-05 10:00:00']);
        $this->assertSame('Dentist', $saved['description']);

        foreach ([
            [['dateFrom' => '2027-01-05', 'dateTo' => '2027-01-05'], 'title (description)'],
            [['title' => 'Dentist', 'dateTo' => '2027-01-05'], 'dateFrom'],
            [['description' => 'Dentist', 'dateFrom' => '2027-01-05'], 'dateTo'],
        ] as [$values, $field]) {
            try {
                $calendar->addEvent($values);
                $this->fail("{$field} is refused when left out");
            } catch (MissingParameterException $e) {
                $this->assertStringContainsString($field, $e->getMessage());
            }
        }

        // A blank web form title arrives as null (ConvertEmptyStringsToNull): false, so the form
        // shows its own "Please enter a title", and nothing is saved.
        $saved = null;
        $this->assertFalse($calendar->addEvent(['description' => null, 'dateFrom' => null, 'dateTo' => null, 'timeFrom' => null, 'timeTo' => null]));
        $this->assertFalse($calendar->addEvent(['description' => '', 'dateFrom' => '2027-01-05', 'dateTo' => '2027-01-05']));
        $this->assertNull($saved);
    }
}

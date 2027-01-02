<?php

namespace Acceptance;

use Carbon\CarbonImmutable;
use Codeception\Attribute\Depends;
use Codeception\Attribute\Group;
use PHPUnit\Framework\Assert;
use Tests\Support\AcceptanceTester;
use Tests\Support\Page\Acceptance\Login;

/**
 * Dropping or moving a To-Do on a calendar must store the time the user dropped it on.
 *
 * Calendars lay out their grid in the user's timezone (usersettings.timezone), which differs from the
 * browser's timezone whenever the user setting and the machine disagree (the test browser runs in UTC,
 * the test install defaults to America/Los_Angeles). The ticket dates used to be read from the JS Date
 * in the browser's zone, so every drop was shifted by the difference and the event jumped hours away.
 */
class CalendarCest
{
    public function _before(AcceptanceTester $I, Login $loginPage): void
    {
        $loginPage->login('test@leantime.io', 'Test123456!');
    }

    #[Group('calendar')]
    #[Depends('Acceptance\InstallCest:createDBSuccessfully')]
    public function droppedEventKeepsTheCalendarWallClockTime(AcceptanceTester $I): void
    {
        $I->wantTo('Convert a calendar event to ticket dates in the calendar timezone, not the browser timezone');

        $I->amOnPage('/dashboard/home');
        $I->waitForJS('return typeof FullCalendar !== "undefined" && typeof leantime.calendarController !== "undefined";', 60);

        // UTC+14: never the browser's zone, so a conversion that used the browser zone shows a different time.
        $values = $I->executeJS(<<<'JS'
            var el = document.createElement('div');
            document.body.appendChild(el);
            var calendar = new FullCalendar.Calendar(el, { timeZone: 'Pacific/Kiritimati', initialView: 'timeGridDay', initialDate: '2026-10-04' });
            calendar.render();
            var event = calendar.addEvent({ id: 'probe', title: 'probe', start: '2026-10-04T08:00:00' });
            var values = leantime.calendarController.buildTicketDateValues(event, 'yyyy-MM-dd', 'HH:mm');
            calendar.destroy();
            el.remove();
            return values;
        JS);

        // assertEquals: WebDriver doesn't preserve the JS object's key order.
        Assert::assertEquals(
            ['editFrom' => '2026-10-04', 'timeFrom' => '08:00', 'editTo' => '2026-10-04', 'timeTo' => '09:00'],
            $values
        );
    }

    #[Group('calendar')]
    #[Depends('Acceptance\InstallCest:createDBSuccessfully')]
    public function droppedEventStaysOnTheCalendar(AcceptanceTester $I): void
    {
        $I->wantTo('Keep a dropped to-do on the calendar and remove only the stale copy of the same ticket');

        $I->amOnPage('/dashboard/home');
        $I->waitForJS('return typeof FullCalendar !== "undefined" && typeof leantime.calendarController !== "undefined";', 60);

        $remaining = $I->executeJS(<<<'JS'
            var el = document.createElement('div');
            document.body.appendChild(el);
            var calendar = new FullCalendar.Calendar(el, { initialView: 'timeGridDay', initialDate: '2026-10-04' });
            calendar.render();
            calendar.addEvent({ id: '42', title: 'stale copy', start: '2026-10-04T08:00:00', extendedProps: { enitityType: 'ticket', enitityId: '42' } });
            calendar.addEvent({ id: '7', title: 'other ticket', start: '2026-10-04T09:00:00', extendedProps: { enitityType: 'ticket', enitityId: '7' } });
            var dropped = calendar.addEvent({ id: '42', title: 'dropped', start: '2026-10-04T13:00:00', extendedProps: { enitityType: 'ticket', enitityId: '42' } });
            leantime.calendarController.removeStaleCopies(calendar, dropped);
            var titles = calendar.getEvents().map(function (event) { return event.title; }).sort();
            calendar.destroy();
            el.remove();
            return titles;
        JS);

        Assert::assertSame(['dropped', 'other ticket'], $remaining);
    }

    #[Group('calendar')]
    #[Depends('Acceptance\InstallCest:createDBSuccessfully')]
    public function twoCalendarsOnAPageStayInStep(AcceptanceTester $I): void
    {
        $I->wantTo('Move entries with two calendars on the page: one save each, the due date and the planned time apart');

        $I->amOnPage('/dashboard/home');
        $I->waitForJS('return typeof FullCalendar !== "undefined" && typeof leantime.calendarController !== "undefined";', 60);

        $result = $I->executeAsyncJS(<<<'JS'
            var done = arguments[arguments.length - 1];
            var controller = leantime.calendarController;
            var realRpc = leantime.rpc;
            var answer = true;
            var saves = [];
            leantime.rpc = function (method, params) {
                saves.push(method + ' ' + Object.keys(params.values || params.params).sort().join(','));
                return Promise.resolve(answer);
            };

            var newCalendar = function () {
                var el = document.createElement('div');
                document.body.appendChild(el);
                var calendar = new FullCalendar.Calendar(el, Object.assign({}, controller.planningOptions, {
                    timeZone: 'UTC',
                    initialView: 'timeGridDay',
                    initialDate: '2026-10-04',
                    events: [
                        { title: 'due', start: '2026-10-04T15:00:00', enitityType: 'ticket', enitityId: 42, dateContext: 'due' },
                        { title: 'planned', start: '2026-10-04T10:00:00', enitityType: 'ticket', enitityId: 42, dateContext: 'edit' },
                        { title: 'event', start: '2026-10-04T08:00:00', enitityType: 'event', enitityId: 42, dateContext: 'plan' }
                    ]
                }));
                calendar.render();
                controller.addPageCalendar(calendar);
                return calendar;
            };
            var first = newCalendar();
            var second = newCalendar();
            var entries = function (calendar) {
                return calendar.getEvents().map(function (event) { return event.title + ' ' + event.start.toISOString().slice(11, 16); }).sort().join(', ');
            };
            var reverted = 0;
            var move = function (title, start) {
                var event = first.getEvents().find(function (candidate) { return candidate.title === title; });
                event.setStart(start, { maintainDuration: true }); // the whole entry moves, as in a drag
                controller.planningOptions.eventDrop({ event: event, view: first.view, revert: function () { reverted++; } });
                return new Promise(function (resolve) { setTimeout(resolve, 50); });
            };

            move('planned', '2026-10-04T11:00:00Z')
                .then(function () { return move('due', '2026-10-04T16:00:00Z'); })
                .then(function () { return move('event', '2026-10-04T09:00:00Z'); })
                .then(function () { answer = false; return move('event', '2026-10-04T12:00:00Z'); })
                .then(function () {
                    var resizable = function (calendar) {
                        return Array.from(calendar.el.querySelectorAll('.fc-event-resizable')).map(function (entry) { return entry.querySelector('.fc-event-title').textContent; }).sort().join(', ');
                    };
                    var state = { resizable: [resizable(first), resizable(second)], saves: saves, second: entries(second), reverted: reverted, acceptsOtherCalendars: Boolean(first.getOption('editable')) };
                    [first, second].forEach(function (calendar) { calendar.destroy(); calendar.el.remove(); });
                    leantime.rpc = realRpc;
                    done(state);
                });
        JS);

        Assert::assertSame([
            'Tickets.Tickets.patchTicket editFrom,editTo,timeFrom,timeTo',
            'Tickets.Tickets.patchTicket dateToFinish',
            'Calendar.Calendar.patch allDay,dateFrom,dateTo',
            'Calendar.Calendar.patch allDay,dateFrom,dateTo',
        ], $result['saves']);
        Assert::assertSame('due 16:00, event 09:00, planned 11:00', $result['second'], 'A refused move must not reach the other calendar.');
        Assert::assertSame(1, $result['reverted']);
        Assert::assertSame(['event, planned', 'event, planned'], $result['resizable'], 'A due date has no length to change.');
        Assert::assertFalse($result['acceptsOtherCalendars'], 'Entries dragged in from another calendar would vanish from both.');
    }

    #[Group('calendar')]
    #[Depends('Acceptance\InstallCest:createDBSuccessfully')]
    public function movedPersonalEventsKeepARealEnd(AcceptanceTester $I): void
    {
        $I->wantTo('Save a personal event moved between the hours and the all-day row with its dates in UTC');

        $I->amOnPage('/dashboard/home');
        $I->waitForJS('return typeof FullCalendar !== "undefined" && typeof leantime.calendarController !== "undefined";', 60);

        $values = $I->executeJS(<<<'JS'
            var build = function (event) { return leantime.calendarController.buildEventValues(event, 'America/Los_Angeles'); };
            return [
                build({ startStr: '2026-10-04', endStr: '', allDay: true }),
                build({ startStr: '2026-10-04T10:00:00-07:00', endStr: '', allDay: false }),
                build({ startStr: '2026-10-04T10:00:00-07:00', endStr: '2026-10-04T10:30:00-07:00', allDay: false })
            ];
        JS);

        // assertEquals: WebDriver doesn't preserve the JS object's key order.
        Assert::assertEquals([
            ['dateFrom' => '2026-10-04 07:00:00', 'dateTo' => '2026-10-04 07:00:00', 'allDay' => 'true'],
            ['dateFrom' => '2026-10-04 17:00:00', 'dateTo' => '2026-10-04 18:00:00', 'allDay' => 'false'],
            ['dateFrom' => '2026-10-04 17:00:00', 'dateTo' => '2026-10-04 17:30:00', 'allDay' => 'false'],
        ], $values);
    }

    #[Group('calendar')]
    #[Depends('Acceptance\InstallCest:createDBSuccessfully')]
    public function weekViewIsAListOnPhones(AcceptanceTester $I): void
    {
        $I->wantTo('See a saved Week view as a list on a phone and as a grid on a bigger screen, on the same week');

        $I->resizeWindow(500, 900);
        $I->amOnPage('/dashboard/home');
        $I->waitForJS('return typeof FullCalendar !== "undefined" && typeof leantime.calendarController !== "undefined";', 60);

        $I->executeJS(<<<'JS'
            var el = document.createElement('div');
            el.id = 'weekProbe';
            document.body.appendChild(el);
            window.weekProbePicked = 'timeGridWeek';
            window.weekProbe = new FullCalendar.Calendar(el, {
                initialView: leantime.calendarController.viewForScreen(weekProbePicked),
                initialDate: '2026-10-07'
            });
            weekProbe.render();
            leantime.calendarController.followScreenWidth(weekProbe, function () { return weekProbePicked; });
            weekProbe.next();
        JS);
        $state = 'return weekProbe.view.type + " " + weekProbe.view.currentStart.toISOString().slice(0, 10);';
        $phone = $I->executeJS($state);
        Assert::assertStringStartsWith('listWeek ', $phone);
        $week = substr($phone, strlen('listWeek '));

        $I->resizeWindow(1280, 900);
        $I->waitForJS('return weekProbe.view.type === "timeGridWeek";', 10);
        Assert::assertSame('timeGridWeek '.$week, $I->executeJS($state));

        $I->resizeWindow(500, 900);
        $I->waitForJS('return weekProbe.view.type === "listWeek";', 10);
        Assert::assertSame('listWeek '.$week, $I->executeJS($state));

        // Another view stays as it is, also when the page's select can't name it (a saved view without an option).
        $I->executeJS('weekProbe.changeView("dayGridMonth"); weekProbePicked = "timeGridDay";');
        $I->resizeWindow(1280, 900);
        $I->wait(1);
        Assert::assertStringStartsWith('dayGridMonth ', $I->executeJS($state));
    }

    #[Group('calendar', 'ticket')]
    #[Depends('Acceptance\InstallCest:createDBSuccessfully')]
    public function droppedTicketIsStoredAtTheDroppedTime(AcceptanceTester $I): void
    {
        $I->wantTo('Store a ticket dropped on the calendar at the time it was dropped on');

        $projectId = $I->grabFromDatabase('zp_projects', 'id', []);
        $userId = $I->grabFromDatabase('zp_user', 'id', ['username' => 'test@leantime.io']);
        $ticketId = $I->haveInDatabase('zp_tickets', [
            'headline' => 'Calendar drop timezone test',
            'type' => 'task',
            'projectId' => $projectId,
            'userId' => $userId,
            'status' => 3,
            'date' => '2026-10-01 00:00:00',
        ]);

        $I->amOnPage('/dashboard/home');
        $I->waitForJS('return typeof FullCalendar !== "undefined" && typeof leantime.rpc === "function";', 60);

        // Lay the calendar out exactly like the app does (in the user's timezone from the page), drop
        // the ticket at 10:00 and save it through the same RPC call the calendar uses.
        $result = $I->executeAsyncJS(<<<'JS'
            var done = arguments[arguments.length - 1];
            var ticketId = arguments[0];
            var timeZone = leantime.i18n.__('usersettings.timezone');
            var el = document.createElement('div');
            document.body.appendChild(el);
            var calendar = new FullCalendar.Calendar(el, { timeZone: timeZone, initialView: 'timeGridDay', initialDate: '2026-10-05' });
            calendar.render();
            var event = calendar.addEvent({ id: String(ticketId), title: 'drop', start: '2026-10-05T10:00:00', end: '2026-10-05T11:00:00' });
            var values = leantime.calendarController.buildTicketDateValues(
                event,
                leantime.dateHelper.getFormatFromSettings('dateformat', 'luxon'),
                leantime.dateHelper.getFormatFromSettings('timeformat', 'luxon')
            );
            calendar.destroy();
            el.remove();
            leantime.rpc('Tickets.Tickets.patchTicket', { id: String(ticketId), values: values })
                .then(function (saved) { done({ saved: saved, timeZone: timeZone }); })
                .catch(function (error) { done({ saved: false, error: String(error), timeZone: timeZone }); });
        JS, [$ticketId]);

        Assert::assertTrue($result['saved'], 'patchTicket did not save: '.json_encode($result));
        Assert::assertNotSame('local', $result['timeZone'], 'Calendars must use the user timezone, not the browser zone');

        $expectedFromUtc = CarbonImmutable::parse('2026-10-05 10:00:00', $result['timeZone'])->utc()->format('Y-m-d H:i:s');
        $expectedToUtc = CarbonImmutable::parse('2026-10-05 11:00:00', $result['timeZone'])->utc()->format('Y-m-d H:i:s');

        $I->seeInDatabase('zp_tickets', ['id' => $ticketId, 'editFrom' => $expectedFromUtc, 'editTo' => $expectedToUtc]);
    }
}

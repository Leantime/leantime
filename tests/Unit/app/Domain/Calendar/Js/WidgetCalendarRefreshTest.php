<?php

namespace Unit\app\Domain\Calendar\Js;

use Unit\TestCase;

/**
 * The calendar on My Work loads again when a to-do on the page changes (widgets/partials/calendar).
 * It stays on the picked day and the hours in view, and the calendar it replaces is let go.
 *
 * Runs the real controller in Node with stubs. Skipped when Node isn't installed.
 */
final class WidgetCalendarRefreshTest extends TestCase
{
    private const SHIM = <<<'JS'
        const steps = [];
        const listeners = {};
        const dayButtons = {};
        let onDayClick;
        global.window = global;
        global.matchMedia = () => ({ addEventListener: () => {} });
        global.MutationObserver = class { observe() {} disconnect() {} };
        global.luxon = {};
        global.eventSources = [];
        global.htmx = { onLoad: () => {} };
        let calendarEl;
        global.document = {
            addEventListener: (name, listener) => { listeners[name] = listener; },
            querySelector: () => calendarEl,
            getElementById: () => null,
        };
        const dayOf = (selector) => (String(selector).match(/data-date="(.+)"/) || [])[1];
        global.jQuery = (selector) => ({
            ready: (run) => run(),
            on: (event, handler) => { if (selector === '.day-button') { onDayClick = handler; } },
            data: () => selector.day,
            click: () => { if (dayOf(selector)) { onDayClick.call({ day: dayOf(selector) }); } },
            addClass: () => {}, removeClass: () => {}, show: () => {}, hide: () => {},
        });
        global.leantime = { i18n: { __: (key) => key }, dateHelper: { getFormatFromSettings: () => '' } };
        let made = 0;
        global.FullCalendar = { Calendar: class {
            constructor(el) { this.el = el; this.name = 'calendar ' + (++made); }
            setOption() {} render() {}
            scrollToTime() { this.el.scroller.scrollTop = 999; }
            gotoDate(day) { steps.push(this.name + ' goes to ' + day); }
            destroy() { steps.push(this.name + ' let go'); }
        } };
        require(process.argv[1]);

        const load = () => {
            const scroller = { scrollTop: 0 };
            calendarEl = { scroller, isConnected: true, querySelector: () => ({ closest: () => scroller }) };
            leantime.calendarController.initWidgetCalendar('.minCalendarWrapper', 'timeGridDay');
            return calendarEl;
        };
        const removed = (el) => listeners['htmx:beforeCleanupElement']({ target: { contains: (other) => other === el } });

        const first = load();
        steps.push('hours at ' + first.scroller.scrollTop);
        onDayClick.call({ day: '2026-12-31' });
        first.scroller.scrollTop = 240;
        removed({});
        removed(first);
        const second = load();
        steps.push('hours at ' + second.scroller.scrollTop);
        process.stdout.write(JSON.stringify(steps));
        JS;

    public function test_it_stays_on_the_day_and_hours_when_it_loads_again(): void
    {
        if (trim((string) shell_exec('command -v node')) === '') {
            $this->markTestSkipped('Node is not installed.');
        }

        $controller = dirname(__DIR__, 6).'/app/Domain/Calendar/Js/calendarController.js';
        $output = (string) shell_exec('node -e '.escapeshellarg(self::SHIM).' '.escapeshellarg($controller).' 2>&1');
        $steps = json_decode($output, true);
        $this->assertIsArray($steps, $output);

        $this->assertSame([
            'hours at 999', // the first time it scrolls to now
            'calendar 1 goes to 2026-12-31',
            'calendar 1 let go',
            'calendar 2 goes to 2026-12-31',
            'hours at 240',
        ], $steps);
    }

    public function test_the_widget_loads_again_when_a_todo_changes(): void
    {
        $template = file_get_contents(APP_ROOT.'/app/Domain/Widgets/Templates/partials/calendar.blade.php');

        $this->assertMatchesRegularExpression('~hx-get="\{\{ BASE_URL \}\}/widgets/calendar/get"\s+hx-trigger="[^"]*TicketCreated::[^"]*TicketUpdated::[^"]*TicketDeleted::[^"]*"\s+hx-target="#calendar"~', $template);
    }
}

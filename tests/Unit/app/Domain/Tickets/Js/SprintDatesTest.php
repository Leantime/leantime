<?php

namespace Unit\app\Domain\Tickets\Js;

use Unit\TestCase;

/**
 * ticketsController.initSprintDates() in the sprint dialog: picking a first day sets the last day
 * two weeks out. Emptying the first day, or typing something that isn't a date, leaves the last day.
 *
 * Runs the real controller in Node with stubs that record what it does. Skipped when Node isn't
 * installed.
 */
class SprintDatesTest extends TestCase
{
    private const SHIM = <<<'JS'
        const set = [];
        const changed = {};
        global.document = { addEventListener: () => {} };
        global.window = global;
        global.leantime = { i18n: { __: () => '' }, dateHelper: { getFormatFromSettings: () => 'yy-mm-dd' } };
        // As core/datePickers.js defines it.
        Date.prototype.addDays = function (days) { this.setDate(this.getDate() + days); return this; };
        global.jQuery = (selector) => {
            const field = {
                datepicker: (...call) => { if (call[0] === 'setDate') { set.push([selector, call[1].toISOString().slice(0, 10)]); } return field; },
                on: (event, handler) => { changed[selector] = handler; return field; },
            };
            return field;
        };
        global.jQuery.datepicker = {
            setDefaults: () => {},
            parseDate: (format, text) => {
                if (text === '') { return null; }
                if (!/^\d{4}-\d\d-\d\d$/.test(text)) { throw 'Not a date'; }
                return new Date(text + 'T12:00:00Z');
            },
        };
        console.log = () => {};
        require(process.argv[1]);
        leantime.ticketsController.initSprintDates();
        changed['#sprintStart'].call({ value: process.argv[2] });
        process.stdout.write(JSON.stringify(set));
        JS;

    private function lastDayAfterFirstDayChangedTo(string $value): array
    {
        if (trim((string) shell_exec('command -v node')) === '') {
            $this->markTestSkipped('Node is not installed.');
        }

        $controller = realpath(__DIR__.'/../../../../../../app/Domain/Tickets/Js/ticketsController.js');
        $output = (string) shell_exec('node -e '.escapeshellarg(self::SHIM).' '.escapeshellarg($controller).' '.escapeshellarg($value).' 2>&1');
        $set = json_decode($output, true);
        $this->assertIsArray($set, $output);

        return $set;
    }

    public function test_picking_a_first_day_sets_the_last_day_two_weeks_out(): void
    {
        $this->assertSame([['#sprintEnd', '2026-12-28']], $this->lastDayAfterFirstDayChangedTo('2026-12-15'));
    }

    public function test_an_empty_first_day_leaves_the_last_day(): void
    {
        $this->assertSame([], $this->lastDayAfterFirstDayChangedTo(''));
    }

    public function test_something_that_is_not_a_date_leaves_the_last_day(): void
    {
        $this->assertSame([], $this->lastDayAfterFirstDayChangedTo('soon'));
    }
}

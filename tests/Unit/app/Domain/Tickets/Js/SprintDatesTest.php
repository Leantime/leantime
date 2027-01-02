<?php

namespace Unit\app\Domain\Tickets\Js;

use Unit\TestCase;

/**
 * ticketsController.initSprintDates() in the sprint dialog: picking a first day sets the last day
 * two weeks out. Emptying the first day, or typing something that isn't a date, leaves the last day.
 *
 * Runs the real controller and date picker script in Node with stubs that record what they do.
 * Skipped when Node isn't installed.
 */
final class SprintDatesTest extends TestCase
{
    private const SHIM = <<<'JS'
        const set = [];
        const changed = {};
        let minDate = process.argv[4] ? new Date(process.argv[4] + 'T12:00:00Z') : null;
        global.document = { addEventListener: () => {} };
        global.window = global;
        global.leantime = { i18n: { __: () => '' }, dateHelper: { getFormatFromSettings: () => 'yy-mm-dd' } };
        global.htmx = { onLoad: () => {} };
        global.jQuery = (selector) => {
            const field = {
                datepicker: (...call) => {
                    if (call[0] === 'option' && call[1] === 'minDate') { minDate = call[2]; }
                    // As jQuery UI does: an earlier date than the limit becomes the limit.
                    if (call[0] === 'setDate') { set.push([selector, new Date(Math.max(call[1], minDate || 0)).toISOString().slice(0, 10)]); }
                    return field;
                },
                on: (event, handler) => { changed[selector] = handler; return field; },
            };
            return field;
        };
        global.jQuery.datepicker = {
            parseDate: (format, text) => {
                if (text === '') { return null; }
                if (!/^\d{4}-\d\d-\d\d$/.test(text)) { throw 'Not a date'; }
                return new Date(text + 'T12:00:00Z');
            },
        };
        console.log = () => {};
        require(process.argv[3]);
        require(process.argv[1]);
        leantime.ticketsController.initSprintDates();
        changed['#sprintStart'].call({ value: process.argv[2] });
        process.stdout.write(JSON.stringify(set));
        JS;

    private function lastDayAfterFirstDayChangedTo(string $value, string $earliestLastDay = ''): array
    {
        if (trim((string) shell_exec('command -v node')) === '') {
            $this->markTestSkipped('Node is not installed.');
        }

        $root = dirname(__DIR__, 6);
        $arguments = [$root.'/app/Domain/Tickets/Js/ticketsController.js', $value, $root.'/public/assets/js/app/core/datePickers.js', $earliestLastDay];
        $output = (string) shell_exec('node -e '.escapeshellarg(self::SHIM).' '.implode(' ', array_map('escapeshellarg', $arguments)).' 2>&1');
        $set = json_decode($output, true);
        $this->assertIsArray($set, $output);

        return $set;
    }

    public function test_picking_a_first_day_sets_the_last_day_two_weeks_out(): void
    {
        $this->assertSame([['#sprintEnd', '2026-12-28']], $this->lastDayAfterFirstDayChangedTo('2026-12-15'));
    }

    public function test_picking_an_earlier_first_day_after_a_later_one_moves_the_last_day_back(): void
    {
        $this->assertSame([['#sprintEnd', '2026-12-18']], $this->lastDayAfterFirstDayChangedTo('2026-12-05', '2026-12-20'));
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

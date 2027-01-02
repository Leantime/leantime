<?php

namespace Unit\app\Domain\Calendar\Js;

use Unit\TestCase;

/**
 * A calendar gets its first dates with the page and asks for others when someone moves there. An entry
 * that was moved never jumps back: dates loaded before it was saved are asked for again.
 *
 * Runs the real controller in Node with stubs. Skipped when Node isn't installed.
 */
final class EntrySourceTest extends TestCase
{
    private const SHIM = <<<'JS'
        const asked = [];
        const steps = [];
        let online = true;
        global.window = global;
        global.matchMedia = () => ({ addEventListener: () => {} });
        global.document = { addEventListener: () => {}, querySelector: () => null, querySelectorAll: () => [] };
        global.jQuery = Object.assign(() => ({ ready: () => {} }), { growl: (message) => steps.push(message.style) });
        global.console.error = () => {};
        let beforeAnswer = () => {};
        global.leantime = {
            appUrl: 'http://localhost',
            i18n: { __: (key) => key },
            rpc: (method, dates) => {
                asked.push([dates.from.slice(0, 10), dates.until.slice(0, 10), dates.hideDone].join(' '));
                const answer = 'loaded ' + asked.length;
                beforeAnswer();
                return online ? Promise.resolve([answer]) : Promise.reject(new Error('offline'));
            },
        };
        require(process.argv[1]);

        const day = (date) => new Date(date + 'T00:00:00Z');
        const source = leantime.calendarController.entrySource({
            events: ['first'], hideDone: true, loadedFrom: +day('2026-11-24'), loadedUntil: +day('2027-01-14'),
        });
        const show = (from, until) => new Promise((resolve) => {
            source.events({ start: day(from), end: day(until) }, (events) => { steps.push(events[0]); resolve(); }, () => { steps.push('failed'); resolve(); });
        });

        (async () => {
            await show('2026-12-24', '2026-12-25');
            await show('2027-01-13', '2027-01-20');
            await show('2027-01-07', '2027-01-14');
            // An entry was moved, and a second one before the first is saved: the next dates are asked
            // for once both are.
            const save = () => {
                let finish;
                leantime.calendarController.savingEntry(new Promise((resolve) => { finish = resolve; }));
                return finish;
            };
            const pause = () => new Promise((resolve) => setTimeout(resolve, 5));
            const finishFirst = save();
            const shown = show('2027-01-13', '2027-01-20');
            const finishSecond = save();
            finishFirst();
            await pause();
            steps.push('asked ' + asked.length + ' while saving');
            finishSecond();
            await shown;
            // An entry is moved while an answer is on its way: that answer has its old date.
            beforeAnswer = () => { beforeAnswer = () => {}; leantime.calendarController.savingEntry(Promise.resolve(true)); };
            await show('2027-02-20', '2027-02-27');
            online = false;
            await show('2027-04-01', '2027-05-01');
            process.stdout.write(JSON.stringify({ steps, asked }));
        })();
        JS;

    public function test_it_asks_only_for_dates_it_does_not_have(): void
    {
        if (trim((string) shell_exec('command -v node')) === '') {
            $this->markTestSkipped('Node is not installed.');
        }

        $controller = realpath(__DIR__.'/../../../../../../app/Domain/Calendar/Js/calendarController.js');
        $output = (string) shell_exec('node -e '.escapeshellarg(self::SHIM).' '.escapeshellarg($controller).' 2>&1');
        $result = json_decode($output, true);
        $this->assertIsArray($result, $output);

        $this->assertSame(['first', 'loaded 1', 'loaded 1', 'asked 1 while saving', 'loaded 2', 'loaded 4', 'error', 'failed'], $result['steps']);
        $this->assertSame([
            '2027-01-06 2027-01-27 true', // a week of room on both sides
            '2027-01-06 2027-01-27 true',
            '2027-02-13 2027-03-06 true',
            '2027-02-13 2027-03-06 true',
            '2027-03-02 2027-05-31 true',
        ], $result['asked']);
    }
}

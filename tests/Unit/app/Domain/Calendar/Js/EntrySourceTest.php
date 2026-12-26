<?php

namespace Unit\app\Domain\Calendar\Js;

use Unit\TestCase;

/**
 * A calendar gets its first dates with the page and asks for others when someone moves there. After an
 * entry was moved it asks again, so the entry doesn't jump back.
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
        global.leantime = { appUrl: 'http://localhost', i18n: { __: (key) => key } };
        global.jQuery = Object.assign(() => ({ ready: () => {} }), { growl: (message) => steps.push(message.style) });
        global.fetch = (url) => {
            const query = new URL(url).searchParams;
            asked.push([query.get('from').slice(0, 10), query.get('until').slice(0, 10), query.get('hideDone')].join(' '));
            return Promise.resolve({ ok: online, status: 500, json: () => Promise.resolve(['loaded']) });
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
            leantime.calendarController.entriesChanged();
            await show('2027-01-13', '2027-01-20');
            online = false;
            await show('2027-03-01', '2027-04-01');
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

        $this->assertSame(['first', 'loaded', 'loaded', 'loaded', 'error', 'failed'], $result['steps']);
        $this->assertSame([
            '2027-01-06 2027-01-27 1', // a week of room on both sides
            '2027-01-06 2027-01-27 1', // again, because an entry was moved
            '2027-01-29 2027-05-02 1',
        ], $result['asked']);
    }
}

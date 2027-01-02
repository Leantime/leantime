<?php

namespace Unit\app\Domain\Timesheets\Js;

use Unit\TestCase;

/**
 * All Timesheets shows 100 entries a page, and DataTables takes the rows of the other pages out of
 * the document. Entries ticked there still have to be saved.
 *
 * Runs the real controller in Node with a small stand-in for jQuery and the table. Skipped when
 * Node isn't installed.
 */
final class TicksAcrossPagesTest extends TestCase
{
    private const SHIM = <<<'JS'
        const box = (name, value, checked, isConnected) => ({ name, value, checked, isConnected });
        // Page 1 is not on screen, page 2 is.
        const rows = [
            box('invoicedComp[]', '11', true, false),
            box('invoicedComp[]', '12', false, false),
            box('invoicedComp[]', '13', true, false),
            box('paid[]', '11', true, false),
            box('invoicedComp[]', '21', true, true),
            box('invoicedComp[]', '22', false, true),
        ];
        const handlers = {};
        const selectAll = { checkAllEmpl: true, checkAllComp: true, checkAllPaid: true };
        let sent = [];

        const list = (boxes) => ({
            length: boxes.length,
            toArray: () => boxes,
            not: () => list(boxes.filter((b) => !b.checked)),
            find: (selector) => list(boxes.filter((b) => 'input.' + b.name.replace('[]', '') === selector)),
        });
        const form = {
            on: (event, run) => { handlers[event] = run; },
            find: () => ({ remove: () => { sent = []; } }),
        };
        const table = {
            closest: () => form,
            on: (event, run) => { handlers[event] = run; },
        };

        global.document = { addEventListener: () => {} };
        global.window = global;
        global.leantime = {};
        global.jQuery = (selector) => {
            if (typeof selector !== 'string') {
                return { find: () => list(rows.filter((b) => b.isConnected)) };
            }
            if (selector.startsWith('<input')) {
                const field = {};
                const element = {
                    attr: (key, value) => { field[key] = value; return element; },
                    val: (value) => { field.value = value; return element; },
                    appendTo: () => { sent.push(field); return element; },
                };
                return element;
            }
            if (selector.startsWith('#checkAll')) {
                return { prop: (key, value) => { selectAll[selector.slice(1)] = value; } };
            }
            return table;
        };
        global.jQuery.each = (object, run) => Object.entries(object).forEach(([key, value]) => run(key, value));

        require(process.argv[1]);
        leantime.timesheetsController.keepTicksAcrossPages({ $: () => list(rows.filter((b) => b.checked)) });
        handlers.submit();
        handlers.submit();
        handlers['draw.dt'].call({});
        process.stdout.write(JSON.stringify({ sent, selectAll }));
        JS;

    public function test_ticks_of_other_pages_are_sent_and_select_all_shows_this_page(): void
    {
        if (trim((string) shell_exec('command -v node')) === '') {
            $this->markTestSkipped('Node is not installed.');
        }

        $controller = realpath(__DIR__.'/../../../../../../app/Domain/Timesheets/Js/timesheetsController.js');
        $output = (string) shell_exec('node -e '.escapeshellarg(self::SHIM).' '.escapeshellarg((string) $controller).' 2>&1');
        $result = json_decode($output, true);

        $this->assertIsArray($result, $output);
        $this->assertSame([
            ['name' => 'otherPages[invoicedComp]', 'value' => '11,13'],
            ['name' => 'otherPages[paid]', 'value' => '11'],
        ], $result['sent']);
        // Page 2 has one box that isn't ticked, so "Select all" is off there.
        $this->assertSame(['checkAllEmpl' => false, 'checkAllComp' => false, 'checkAllPaid' => false], $result['selectAll']);
    }
}

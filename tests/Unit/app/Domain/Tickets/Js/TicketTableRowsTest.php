<?php

namespace Unit\app\Domain\Tickets\Js;

use Unit\TestCase;

/**
 * Rows of the to-do table that load later: someone opens page 2 of the table and is back on page 1
 * before the server answers. When page 2 comes up again, its rows have to work like any other row.
 *
 * Runs the real scripts in Node with stand-ins for the page and DataTables. Skipped when Node isn't
 * installed.
 */
final class TicketTableRowsTest extends TestCase
{
    private const SHIM = <<<'JS'
        const cell = (parent) => {
            const node = { data: { 'data-order': '1' }, childNodes: [], getAttribute: (name) => node.data[name] ?? null, setAttribute: (name, value) => { node.data[name] = value; } };
            const link = { text: parent, replaceWith: (other) => { node.childNodes = node.childNodes.map((child) => child === link ? other : child); } };
            node.childNodes = parent ? [link, { text: 'C' }] : [{ text: 'C' }];
            node.querySelector = (selector) => selector === '[data-lt-parent]' ? node.childNodes.find((child) => child.replaceWith) ?? null : null;
            node.replaceChildren = (...children) => { node.childNodes = children; };
            return node;
        };
        const makeRow = (attributes, parent) => ({
            attributes, cells: [cell(parent)],
            getAttribute(name) { return this.attributes[name] ?? null; },
            setAttribute(name, value) { this.attributes[name] = value; },
            removeAttribute(name) { delete this.attributes[name]; },
            hasAttribute(name) { return name in this.attributes; },
        });
        const [shown, loaded] = JSON.parse(process.argv[2]);
        const row = makeRow({ 'data-lt-row-plain': '7' }, shown);
        const loadedRow = makeRow({ 'data-lt-row': '7' }, loaded);

        let isOpen = true; // whether page 2, with the row, is the open one
        let answer;
        const on = {};
        const tableNode = {
            hasAttribute: () => true,
            closest: () => null,
            querySelectorAll: () => isOpen && row.hasAttribute('data-lt-row-plain') ? [row] : [],
            dispatchEvent: () => {},
        };
        const table = { node: () => tableNode, row: () => ({ any: () => true, invalidate: () => {} }), cell: (of, column) => ({ node: () => of.cells[column] }), draw: () => {} };
        const tables = { table: () => table, tables: () => ({ context: [0], nodes: () => ({ toArray: () => [tableNode] }) }), on: (name, does) => { on[name] = does; } };

        global.window = { innerHeight: 900 };
        global.document = { querySelectorAll: () => [], querySelector: (selector) => selector.startsWith('.quickDueDates') ? (isOpen && row.hasAttribute('data-lt-row') && ! row.hasDatePicker ? {} : null) : { content: '' }, body: { querySelector: () => null } };
        global.fetch = () => new Promise((resolve) => { answer = () => resolve({ ok: true, text: () => '' }); });
        global.DOMParser = class { parseFromString() { return { querySelectorAll: (selector) => selector.startsWith('tr') ? [loadedRow] : [] }; } };
        global.IntersectionObserver = class {
            constructor(seen) { this.seen = seen; }
            observe(target) { setTimeout(() => this.seen([{ isIntersecting: true, target }])); }
            unobserve() {}
            disconnect() {}
        };
        global.jQuery = () => ({ find: () => ({ on: () => {} }), removeData: () => {} });
        global.jQuery.growl = () => {};
        global.leantime = {
            appUrl: '', i18n: { __: (key) => key }, initLoadedContent: () => {},
            // Like the real one: only fields that are on the page get a date picker.
            ticketsController: { initDueDateTimePickers: () => { row.hasDatePicker = row.hasDatePicker || (isOpen && row.hasAttribute('data-lt-row')); } },
        };
        (0, eval)(require('fs').readFileSync(process.argv[1], 'utf8'));

        const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
        (async () => {
            leantime.ticketTableRows.init(tables, () => {});
            await wait(80); // page 2 is open, its row was asked for
            isOpen = false; on['draw.dt']();
            answer(); await wait(20);
            const whileAway = !! row.hasDatePicker;
            isOpen = true; on['draw.dt']();
            process.stdout.write(JSON.stringify({ isComplete: row.hasAttribute('data-lt-row'), whileAway, hasDatePicker: !! row.hasDatePicker, title: row.cells[0].childNodes.map((node) => node.text) }));
        })();
        JS;

    public function test_a_row_that_loaded_on_another_page_of_the_table_has_a_date_picker(): void
    {
        $row = $this->openPageTwoAgain(null, null);

        $this->assertSame([true, false], [$row['isComplete'], $row['whileAway']], 'The row loads while page 1 is open.');
        $this->assertTrue($row['hasDatePicker'], 'Without it, a typed due date is not saved.');
    }

    public function test_a_row_keeps_the_parent_the_page_shows(): void
    {
        // Grouped by parent, C under B under A is in the group of A.
        $this->assertSame(['A', 'C'], $this->openPageTwoAgain('A', 'B')['title']);
        // A parent it got since the page was opened still shows, and one it lost is gone.
        $this->assertSame(['B', 'C'], $this->openPageTwoAgain(null, 'B')['title']);
        $this->assertSame(['C'], $this->openPageTwoAgain('A', null)['title']);
    }

    public function test_a_changed_field_keeps_the_page_of_the_table(): void
    {
        $script = <<<'JS'
            // Everything on the page answers to everything; only the redraw and the change are of interest.
            const draws = [];
            let onChange = null;
            const anything = new Proxy(function () {}, {
                get: (target, name) => name === Symbol.toPrimitive ? () => 0 : name === 'length' ? 1 : name === 'draw' ? (...args) => { draws.push(args); return anything; } : anything,
                apply: () => anything,
                construct: () => anything,
            });
            const jq = (target) => {
                if (typeof target === 'function') { target(); return anything; }
                if (target === '.ticketTable input') { return { on: (name, does) => { onChange = does; } }; }
                if (target === global.document) { return { ready: (does) => does() }; }
                return anything;
            };
            global.jQuery = new Proxy(jq, { get: () => anything });
            global.document = new Proxy({}, { get: (target, name) => name === 'querySelectorAll' ? () => [] : anything });
            global.window = global;
            global.ResizeObserver = class { observe() {} disconnect() {} };
            global.leantime = new Proxy({}, { get: (target, name) => target[name] ?? anything });
            require(process.argv[1]);
            leantime.ticketsController.initTicketsTable('all');
            draws.length = 0;
            onChange.call({});
            process.stdout.write(JSON.stringify(draws));
            JS;

        $this->assertSame([[false]], $this->node($script, 'ticketsController.js'), 'draw(false) stays on the page, draw() goes to the first one.');
    }

    public function test_rows_that_grow_above_do_not_move_the_row_in_the_middle(): void
    {
        $script = <<<'JS'
            // Ten rows of 40 pixels; the page is scrolled so that row 7 is in the middle of the window.
            const heights = Array(10).fill(40);
            let scrolled = 0;
            const rows = heights.map((_, i) => ({ getBoundingClientRect: () => {
                const top = heights.slice(0, i).reduce((a, b) => a + b, 0) - scrolled;
                return { top, bottom: top + heights[i], height: heights[i] };
            } }));
            global.window = { innerHeight: 200, scrollBy: (to) => { scrolled += to.top; } };
            global.document = { querySelectorAll: () => rows, contains: () => true };
            global.leantime = {};
            (0, eval)(require('fs').readFileSync(process.argv[1], 'utf8'));
            scrolled = 180;
            const before = rows[7].getBoundingClientRect().top;
            leantime.ticketTableRows.keepPlace(() => { heights.fill(60); });
            process.stdout.write(JSON.stringify([before, rows[7].getBoundingClientRect().top]));
            JS;

        $this->assertSame([100, 100], $this->node($script, 'ticketTableRows.js'));
    }

    public function test_the_table_is_drawn_after_the_click_that_saved_a_field(): void
    {
        $script = <<<'JS'
            const draws = [];
            const listeners = {};
            let onChange = null;
            const anything = new Proxy(function () {}, {
                get: (target, name) => name === Symbol.toPrimitive ? () => 0 : name === 'length' ? 1 : name === 'draw' ? (...args) => { draws.push(args); return anything; } : anything,
                apply: () => anything,
                construct: () => anything,
            });
            const jq = (target) => {
                if (typeof target === 'function') { target(); return anything; }
                if (target === '.ticketTable input') { return { on: (name, does) => { onChange = does; } }; }
                if (target === global.document) { return { ready: (does) => does() }; }
                return anything;
            };
            global.jQuery = new Proxy(jq, { get: () => anything });
            const page = {
                querySelectorAll: () => [],
                addEventListener: (name, does) => { (listeners[name] ??= new Set()).add(does); },
                removeEventListener: (name, does) => { listeners[name].delete(does); },
            };
            global.document = new Proxy(page, { get: (target, name) => target[name] ?? anything });
            global.window = global;
            global.ResizeObserver = class { observe() {} disconnect() {} };
            global.leantime = new Proxy({}, { get: (target, name) => target[name] ?? anything });
            require(process.argv[1]);
            leantime.ticketsController.initTicketsTable('all');
            draws.length = 0;
            const fire = (name) => [...listeners[name]].forEach((does) => does());
            fire('pointerdown');
            onChange.call({});
            const whilePressed = draws.length;
            fire('pointerup');
            const onRelease = draws.length;
            setTimeout(() => {
                process.stdout.write(JSON.stringify([whilePressed, onRelease, draws.length]));
                process.exit(0);
            }, 10);
            JS;

        $this->assertSame([0, 0, 1], $this->node($script, 'ticketsController.js'), 'Drawn while the button is down, the browser drops the click.');
    }

    /**
     * @return array{isComplete: bool, whileAway: bool, hasDatePicker: bool, title: list<string>}
     */
    private function openPageTwoAgain(?string $shownParent, ?string $loadedParent): array
    {
        return $this->node(self::SHIM, 'ticketTableRows.js', json_encode([$shownParent, $loadedParent]));
    }

    private function node(string $script, string $file, string $argument = ''): array
    {
        if (trim((string) shell_exec('command -v node')) === '') {
            $this->markTestSkipped('Node is not installed.');
        }

        $path = realpath(__DIR__.'/../../../../../../app/Domain/Tickets/Js/'.$file);
        $output = (string) shell_exec('node -e '.escapeshellarg($script).' '.escapeshellarg($path).' '.escapeshellarg($argument).' 2>&1');
        $result = json_decode($output, true);
        $this->assertIsArray($result, $output);

        return $result;
    }
}

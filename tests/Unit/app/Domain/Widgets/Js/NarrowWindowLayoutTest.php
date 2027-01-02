<?php

namespace Unit\app\Domain\Widgets\Js;

use Unit\TestCase;

/**
 * Below 1200px My Work shows its widgets in one column. Those positions are only for the screen: they
 * must never replace the layout the person has on a wide window, and a page load saves nothing.
 *
 * Runs the real controller in Node with a small stand-in for the grid. Skipped when Node isn't installed.
 */
final class NarrowWindowLayoutTest extends TestCase
{
    private const SHIM = <<<'JS'
        const scenario = process.argv[2];
        const saves = [];
        const clicks = {};
        let onResize = () => {};

        const item = (id, x, y, w, h) => ({
            id: 'widget_wrapper_' + id,
            attributes: { 'gs-x': x, 'gs-y': y, 'gs-w': w, 'gs-h': h, 'gs-min-w': 2, 'gs-min-h': 5 },
            getAttribute(name) { return this.attributes[name] ?? null; },
            querySelector: () => null,
            remove() { gridEl.children.splice(gridEl.children.indexOf(this), 1); },
        });
        const gridEl = { children: [], appendChild: (el) => gridEl.children.push(el) };
        gridEl.children.push(item('welcome', 0, 0, 12, 7), item('todos', 0, 7, 8, 30), item('calendar', 8, 7, 4, 30));

        // One column stacks the widgets; the welcome box leaves the grid there (removeWidget).
        const stack = () => { let y = 0; grid.engine.nodes.forEach((n) => { n.x = 0; n.w = 1; n.y = y; y += n.h; }); };
        const add = (el, place) => {
            el.gridstackNode = Object.assign(place, { el });
            grid.engine.nodes.push(el.gridstackNode);
            if (global.innerWidth < 1200) stack();
        };
        const grid = {
            el: gridEl,
            engine: { nodes: [] },
            on: () => {},
            setStatic: () => {},
            margin: () => {},
            compact: () => stack(),
            column: () => {},
            willItFit: () => true,
            update: (el, place) => { Object.assign(el.gridstackNode, place); },
            resizeToContent: (el) => { if (el.gridstackNode) el.gridstackNode.h = 12; },
            removeWidget: (el) => { grid.engine.nodes = grid.engine.nodes.filter((n) => n.el !== el); delete el.gridstackNode; },
            removeAll: () => { grid.engine.nodes.forEach((n) => { delete n.el.gridstackNode; }); grid.engine.nodes = []; },
            makeWidget: (el, place) => add(el, place),
        };
        gridEl.gridstack = grid;

        global.window = global;
        // Its own storage: a newer Node has one that prints a warning into the output.
        const stored = scenario.includes('remembered') ? { 'leantime.myWork.welcomeRows': '6' } : {};
        Object.defineProperty(global, 'localStorage', { value: {
            getItem: (key) => stored[key] ?? null,
            setItem: (key, value) => { stored[key] = value; },
        } });
        // The browser hands the callback a time.
        global.requestAnimationFrame = (callback) => callback(12345);
        global.ResizeObserver = class { constructor(listener) { this.listener = listener; } observe() { this.listener(); } };
        global.addEventListener = (name, listener) => { onResize = listener; };
        global.setTimeout = ((real) => (callback, ms) => (ms === 200 ? callback() : real(callback, ms)))(global.setTimeout);
        global.GridStack = {
            init: () => {
                gridEl.children.forEach((el) => add(el, {
                    x: el.attributes['gs-x'], y: el.attributes['gs-y'], w: el.attributes['gs-w'], h: el.attributes['gs-h'],
                }));
                return grid;
            },
        };
        global.htmx = { process: () => {} };
        global.leantime = { appUrl: '' };
        global.document = {
            addEventListener: () => {},
            querySelector: (selector) => (selector === '.grid-stack' ? gridEl : (selector.startsWith('#widget_wrapper_welcome') ? {} : null)),
            querySelectorAll: () => gridEl.children,
            getElementById: (id) => gridEl.children.find((el) => el.id === id) ?? null,
            createElement: () => ({ content: { querySelector: () => item('myprojects', 0, 43, 8, 22) } }),
        };
        const byWidget = (id) => gridEl.children.find((el) => el.id === 'widget_wrapper_' + id);
        global.jQuery = (target) => ({
            is: () => target.checked,
            ready: () => {},
            on: (event, selector, listener) => { clicks[selector] = listener; },
            closest: () => [typeof target === 'string' ? byWidget(target.slice(1)) : target],
            find: () => ({ first: () => ({ attr: (name) => (name === 'id' ? target.id.replace('widget_wrapper_', '') : '') }) }),
        });
        global.jQuery.post = (url, payload) => saves.push(Object.fromEntries(
            payload.data.map((w) => [w.id, [w.gridX, w.gridY, w.gridWidth, w.gridHeight].join(',')])
        ));
        global.fetch = () => Promise.resolve({ text: () => '<div></div>' });
        const shown = () => Object.fromEntries(grid.engine.nodes.map((n) => [n.el.id.replace('widget_wrapper_', ''), [n.x, n.y, n.w, n.h].join(',')]));
        const resizeTo = (width) => { global.innerWidth = width; if (width < 1200) stack(); onResize(); };
        const switchOn = (place) => leantime.widgetController.toggleWidgetVisibility(
            'myprojects', { checked: true, getAttribute: () => null, setAttribute: () => {}, removeAttribute: () => {} }, place
        );

        global.innerWidth = scenario.startsWith('phone') ? 390 : 1440;
        require(process.argv[1]);
        leantime.widgetController.initGrid();

        ({
            'wide, remembered height': () => {},
            'phone, remembered height': () => {},
            'phone fit from a script': () => leantime.widgetController.resizeWidget(byWidget('todos')),
            'phone save from a script': () => leantime.widgetController.saveGrid(),
            'phone fit': () => clicks['.fitContent'].call(byWidget('todos')),
            'phone hide': () => clicks['.removeWidget'].call(byWidget('calendar')),
            'phone add': () => switchOn({ gridX: 0, gridY: 43, gridWidth: 8, gridHeight: 22 }),
            'phone add on a taken spot': () => switchOn({ gridX: 0, gridY: 20, gridWidth: 8, gridHeight: 22 }),
            'add while the window gets narrow': () => {
                global.innerWidth = 820;
                stack();
                return switchOn({ gridX: 0, gridY: 43, gridWidth: 8, gridHeight: 22 });
            },
            'wide fit from a script': () => leantime.widgetController.resizeWidget(byWidget('todos')),
            'wide fit': () => clicks['.fitContent'].call(byWidget('todos')),
            'wide move': () => { byWidget('calendar').gridstackNode.y = 9; leantime.widgetController.saveGrid(); },
            'wide to narrow and back, twice': () => [390, 1440, 820, 1440].forEach(resizeTo),
            'wide move, then hide in a narrow window': () => {
                byWidget('calendar').gridstackNode.y = 9;
                leantime.widgetController.saveGrid();
                resizeTo(820);
                clicks['.removeWidget'].call(byWidget('todos'));
                resizeTo(1440);
            },
        })[scenario]();
        setTimeout(() => process.stdout.write(JSON.stringify({ saves, shown: shown() })), 20);
        JS;

    private const WELCOME = ['welcome' => '0,0,12,7'];

    private const TODOS = ['todos' => '0,7,8,30'];

    private const CALENDAR = ['calendar' => '8,7,4,30'];

    /**
     * @return array{saves: list<array<string, string>>, shown: array<string, string>} Each widget as x,y,width,height.
     */
    private function play(string $scenario): array
    {
        if (trim((string) shell_exec('command -v node')) === '') {
            $this->markTestSkipped('Node is not installed.');
        }

        $controller = realpath(__DIR__.'/../../../../../../app/Domain/Widgets/Js/Widgetcontroller.js');
        $output = (string) shell_exec('node -e '.escapeshellarg(self::SHIM).' '.escapeshellarg($controller).' '.escapeshellarg($scenario).' 2>&1');
        $result = json_decode($output, true);
        $this->assertIsArray($result, $output);

        return $result;
    }

    public function test_fitting_a_widget_from_a_script_saves_nothing(): void
    {
        $this->assertSame([], $this->play('phone fit from a script')['saves']);
        $this->assertSame([], $this->play('wide fit from a script')['saves']);
    }

    public function test_the_widgets_start_right_under_the_remembered_height_of_the_greeting(): void
    {
        $result = $this->play('wide, remembered height');

        $this->assertSame(['welcome' => '0,0,12,6', 'todos' => '0,6,8,30', 'calendar' => '8,6,4,30'], $result['shown']);
        $this->assertSame([], $result['saves']);
    }

    public function test_the_remembered_height_changes_nothing_on_a_phone(): void
    {
        $this->assertSame($this->play('phone fit from a script')['shown']['calendar'], $this->play('phone, remembered height')['shown']['calendar']);
        $this->assertSame([], $this->play('phone, remembered height')['saves']);
    }

    public function test_a_save_on_a_phone_keeps_the_desktop_layout(): void
    {
        $this->assertSame([self::WELCOME + self::TODOS + self::CALENDAR], $this->play('phone save from a script')['saves']);
    }

    public function test_fitting_a_widget_on_a_phone_saves_nothing(): void
    {
        $this->assertSame([], $this->play('phone fit')['saves']);
    }

    public function test_hiding_a_widget_on_a_phone_leaves_the_others_in_place(): void
    {
        $this->assertSame([self::WELCOME + self::TODOS], $this->play('phone hide')['saves']);
    }

    public function test_a_widget_added_on_a_phone_gets_a_free_place(): void
    {
        $others = self::WELCOME + self::TODOS + self::CALENDAR;

        $this->assertSame([$others + ['myprojects' => '0,43,8,22']], $this->play('phone add')['saves']);
        $this->assertSame([$others + ['myprojects' => '0,37,8,22']], $this->play('phone add on a taken spot')['saves']);
    }

    public function test_a_widget_added_while_the_window_gets_narrow_keeps_the_desktop_layout(): void
    {
        $this->assertSame(
            [self::WELCOME + self::TODOS + self::CALENDAR + ['myprojects' => '0,43,8,22']],
            $this->play('add while the window gets narrow')['saves']
        );
    }

    public function test_changes_on_a_wide_window_still_save(): void
    {
        $this->assertSame([self::WELCOME + ['todos' => '0,7,8,12'] + self::CALENDAR], $this->play('wide fit')['saves']);
        $this->assertSame([self::WELCOME + self::TODOS + ['calendar' => '8,9,4,30']], $this->play('wide move')['saves']);
    }

    public function test_widening_the_window_brings_the_layout_back(): void
    {
        $result = $this->play('wide to narrow and back, twice');

        $this->assertSame([], $result['saves']);
        $this->assertSame(self::WELCOME + self::TODOS + self::CALENDAR, $result['shown']);
    }

    public function test_the_latest_layout_is_the_one_that_is_kept(): void
    {
        $result = $this->play('wide move, then hide in a narrow window');

        $this->assertSame(self::WELCOME + ['calendar' => '8,9,4,30'], $result['saves'][1]);
        $this->assertSame(self::WELCOME + ['calendar' => '8,9,4,30'], $result['shown']);
    }
}

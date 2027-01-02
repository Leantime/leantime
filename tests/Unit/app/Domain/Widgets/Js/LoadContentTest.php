<?php

namespace Unit\app\Domain\Widgets\Js;

use Unit\TestCase;

/**
 * My Work starts its first widgets before the page's ready event, which waits for the text editor
 * and the other large scripts. The others start on that event. Each one loads once, and a widget
 * that is switched off is not on the page.
 *
 * Runs the real controller in Node with stubs. Skipped when Node isn't installed.
 */
final class LoadContentTest extends TestCase
{
    private const SHIM = <<<'JS'
        const steps = [];
        const widget = (id, attributes = {}) => ({
            id,
            hasAttribute: (name) => name in attributes,
            setAttribute: (name, value) => { attributes[name] = value; },
        });
        const page = { todos: widget('todos'), calendar: widget('calendar'), notes: widget('notes', { 'data-hx-revealed': 'true' }) };
        let onReady;
        global.window = global;
        global.GridStack = {};
        global.leantime = {};
        global.htmx = { process: (el) => steps.push('process ' + el.id), trigger: (el, name) => steps.push(name + ' ' + el.id) };
        global.document = { addEventListener: () => {}, getElementById: (id) => page[id] ?? null, querySelectorAll: () => Object.values(page) };
        global.jQuery = () => ({ ready: (callback) => { onReady = callback; } });
        require(process.argv[1]);
        leantime.widgetController.loadContent(['welcome', 'todos']);
        steps.push('ready');
        onReady();
        process.stdout.write(JSON.stringify(steps));
        JS;

    public function test_the_first_widgets_start_early_and_each_widget_starts_once(): void
    {
        if (trim((string) shell_exec('command -v node')) === '') {
            $this->markTestSkipped('Node is not installed.');
        }

        $controller = realpath(__DIR__.'/../../../../../../app/Domain/Widgets/Js/Widgetcontroller.js');
        $output = (string) shell_exec('node -e '.escapeshellarg(self::SHIM).' '.escapeshellarg($controller).' 2>&1');

        $this->assertSame(['process todos', 'revealed todos', 'ready', 'revealed calendar'], json_decode($output, true), $output);
    }

    /**
     * The page must not go back to waiting for the ready event to show the widgets.
     */
    public function test_my_work_shows_the_grid_without_waiting_for_the_ready_event(): void
    {
        $page = (string) file_get_contents(APP_ROOT.'/app/Domain/Dashboard/Templates/home.blade.php');

        $this->assertStringContainsString('leantime.widgetController.initGrid();', $page);
        $this->assertStringContainsString("leantime.widgetController.loadContent(['welcome', 'calendar', 'todos']);", $page);
        $this->assertStringNotContainsString('.ready(', $page);
    }
}

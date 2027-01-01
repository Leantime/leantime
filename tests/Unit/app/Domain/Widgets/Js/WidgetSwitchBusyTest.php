<?php

namespace Unit\app\Domain\Widgets\Js;

use Unit\TestCase;

/**
 * Switching a widget on in the Widget Manager loads the widget first. While that runs the switch
 * has to look on (a disabled switch is faded, so it looked white before it got its colour), and a
 * second click must not switch the widget off or load it twice.
 *
 * Runs the real controller in Node with stubs. Skipped when Node isn't installed.
 */
final class WidgetSwitchBusyTest extends TestCase
{
    private const SHIM = <<<'JS'
        const scenario = process.argv[2];
        const steps = [];
        const requests = [];
        const attributes = {};
        const toggle = {
            checked: false,
            disabled: false,
            setAttribute: (name, value) => { attributes[name] = value; },
            getAttribute: (name) => (name in attributes ? attributes[name] : null),
            removeAttribute: (name) => { delete attributes[name]; },
        };
        const grid = {
            engine: { nodes: [] },
            willItFit: () => true,
            save: () => [],
            makeWidget: () => steps.push('added'),
            removeWidget: () => steps.push('removed'),
            on: () => {},
            setStatic: () => {},
            margin: () => {},
            el: { appendChild: () => {}, children: [] },
        };
        const node = { id: 'widget_wrapper_calendar' };
        global.window = global;
        global.innerWidth = 1440;
        global.addEventListener = () => {};
        global.GridStack = { init: () => grid };
        global.htmx = { process: () => {} };
        global.leantime = { appUrl: '' };
        global.console.error = () => {};
        global.document = {
            addEventListener: () => {},
            querySelector: () => ({ gridstack: grid }),
            querySelectorAll: () => [],
            getElementById: () => null,
            createElement: () => ({ content: { querySelector: () => node } }),
        };
        global.jQuery = (target) => ({
            is: () => target.checked,
            closest: () => [{ remove: () => {} }],
            on: () => {},
            ready: () => {},
        });
        global.jQuery.post = () => steps.push('saved');
        global.fetch = () => new Promise((resolve, reject) => {
            requests.push(() => (scenario === 'fails' ? reject(new Error('offline')) : resolve({ text: () => '<div></div>' })));
        });
        require(process.argv[1]);
        leantime.widgetController.initGrid();

        const click = () => {
            toggle.checked = !toggle.checked;
            leantime.widgetController.toggleWidgetVisibility('calendar', toggle, {});
        };
        const look = () => ({ checked: toggle.checked, disabled: toggle.disabled, busy: attributes['aria-busy'] === 'true' });

        click();
        const loading = look();
        click();
        const clickedAgain = look();
        const sent = requests.length;
        requests.forEach((finish) => finish());
        setTimeout(() => {
            process.stdout.write(JSON.stringify({ loading, clickedAgain, sent, done: look(), steps }));
        }, 20);
        JS;

    /**
     * @return array<string, mixed>
     */
    private function switchOn(string $scenario): array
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

    public function test_the_switch_looks_on_while_the_widget_loads(): void
    {
        $result = $this->switchOn('loads');

        $this->assertSame(['checked' => true, 'disabled' => false, 'busy' => true], $result['loading']);
        $this->assertSame(['checked' => true, 'disabled' => false, 'busy' => false], $result['done']);
    }

    public function test_a_second_click_while_it_loads_changes_nothing(): void
    {
        $result = $this->switchOn('loads');

        $this->assertSame(['checked' => true, 'disabled' => false, 'busy' => true], $result['clickedAgain']);
        $this->assertSame(1, $result['sent']);
        $this->assertSame(['added', 'saved'], $result['steps']);
    }

    public function test_the_switch_goes_back_off_when_the_widget_cannot_load(): void
    {
        $result = $this->switchOn('fails');

        $this->assertSame(['checked' => false, 'disabled' => false, 'busy' => false], $result['done']);
        $this->assertSame([], $result['steps']);
    }
}

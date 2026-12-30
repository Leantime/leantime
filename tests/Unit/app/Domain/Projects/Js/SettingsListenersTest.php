<?php

namespace Unit\app\Domain\Projects\Js;

use Unit\TestCase;

/**
 * Project settings in the new layout has no inline handlers: projectsController.js listens on the
 * document for data-lt-picture-* and data-lt-status-*, so a status added later works too.
 *
 * Runs the real controller in Node with stubs. Skipped when Node isn't installed.
 */
class SettingsListenersTest extends TestCase
{
    private const SHIM = <<<'JS'
        const calls = [];
        const listeners = { change: [], click: [] };
        global.document = { addEventListener: (type, listener) => listeners[type].push(listener) };
        global.window = global;
        global.leantime = {
            appUrl: '',
            selectController: { destroyWithin: () => {}, init: () => {} },
        };
        global._uploadResult = { croppie: () => ({ then: () => calls.push('picture sent') }) };
        global.FileReader = class { readAsDataURL(file) { calls.push('picture read ' + file); } };
        global.jQuery = (selector) => {
            const element = new Proxy(() => {}, {
                get: (target, name) => (...args) => {
                    if (name === 'croppie' && args[0] === 'destroy') { calls.push('picture cleared'); }
                    if (name === 'closest') { calls.push('row removed ' + selector); }
                    if (name === 'appendTo') { calls.push('row added to ' + args[0]); }
                    return name === 'html' && args.length === 0 ? '' : element;
                },
            });
            return element;
        };
        require(process.argv[1]);
        const target = (attribute, value, extra = {}) => ({
            matches: (selector) => selector === '[' + attribute + ']',
            closest(selector) { return this.matches(selector) ? this : null; },
            getAttribute: (name) => (name === attribute ? value : null),
            ...extra,
        });
        const fire = (type, element) => {
            calls.length = 0;
            listeners[type].forEach((listener) => listener({ target: element }));
            return calls.slice();
        };
        process.stdout.write(JSON.stringify({
            pick: fire('change', target('data-lt-picture-input', '', { files: ['a.png'] })),
            clear: fire('click', target('data-lt-picture-remove', '')),
            save: fire('click', target('data-lt-picture-save', '')),
            removeStatus: fire('click', target('data-lt-status-remove', '12')),
            addStatus: fire('click', target('data-lt-status-add', '')),
            other: fire('click', target('data-other', '')),
        }));
        JS;

    public function test_each_control_does_its_one_thing(): void
    {
        if (trim((string) shell_exec('command -v node')) === '') {
            $this->markTestSkipped('Node is not installed.');
        }

        $controller = realpath(__DIR__.'/../../../../../../app/Domain/Projects/Js/projectsController.js');
        $output = (string) shell_exec('node -e '.escapeshellarg(self::SHIM).' '.escapeshellarg($controller).' 2>&1');

        $this->assertSame([
            'pick' => ['picture cleared', 'picture read a.png'],
            'clear' => ['picture cleared'],
            'save' => ['picture sent'],
            'removeStatus' => ['row removed #todostatus-12'],
            'addStatus' => ['row added to #todoStatusList'],
            'other' => [],
        ], json_decode($output, true), $output);
    }
}

<?php

namespace Unit\app\Domain\Projects\Js;

use Unit\TestCase;

/**
 * Project settings in the new layout has no inline handlers: projectsController.js listens on the
 * document for data-lt-picture-*, data-lt-status-* and data-lt-team-*, so rows added later work too.
 *
 * Runs the real controller in Node with stubs. Skipped when Node isn't installed.
 */
final class SettingsListenersTest extends TestCase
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

    /** The Team section as small stand-ins for the page's elements: Ada is on the project, Ben can be added. */
    private const TEAM_SHIM = <<<'JS'
        const listeners = { change: [], click: [] };
        class El {
            constructor(tag, attributes = {}, children = []) {
                Object.assign(this, { tag, attributes, children: [], parent: null, value: attributes.value || '' });
                children.forEach((child) => this.appendChild(child));
            }
            appendChild(child) { child.remove(); child.parent = this; this.children.push(child); return child; }
            remove() { if (this.parent) { this.parent.children = this.parent.children.filter((el) => el !== this); this.parent = null; } }
            getAttribute(name) { return name in this.attributes ? this.attributes[name] : null; }
            matches(selector) {
                const [, tag, name] = selector.match(/^(\w*)(?:\[([\w-]+)\])?$/) || [];
                return selector === '.lt-badge--count' ? 'badge' in this.attributes : (!tag || tag === this.tag) && name in this.attributes;
            }
            closest(selector) { return this.matches(selector) ? this : this.parent && this.parent.closest(selector); }
            all() { return this.children.flatMap((child) => [child, ...child.all()]); }
            querySelectorAll(selector) {
                const [parent, child] = selector.split(' > ');
                return this.all().filter((el) => child ? el.matches(child) && el.parent.matches(parent) : el.matches(parent));
            }
            querySelector(selector) { return this.querySelectorAll(selector)[0] || null; }
            get options() { return this.children; }
            add(option) { this.appendChild(option); }
            get firstElementChild() { return this.children[0]; }
            clone() { return new El(this.tag, { ...this.attributes }, this.children.map((child) => child.clone())); }
        }
        const row = (id, name) => new El('li', { 'data-lt-team-person': id, 'data-name': name }, [new El('button', { 'data-lt-team-remove': '' })]);
        const template = new El('template', { 'data-lt-team-template': '8' });
        template.content = new El('fragment', {}, [row('8', 'Ben Ode')]);
        const search = new El('select', { 'data-lt-team-add': '' }, [new El('option', { value: '' }), new El('option', { value: '8' })]);
        const badge = new El('span', { badge: '' });
        const list = new El('ul', { 'data-lt-team-list': '' }, [row('7', 'Ada Lee')]);
        const form = new El('form', { 'data-lt-team': '' }, [badge, list, search, template]);

        global.document = {
            addEventListener: (type, listener) => listeners[type].push(listener),
            importNode: (node) => node.clone(),
        };
        global.window = global;
        global.leantime = { selectController: { setValue: (select, value) => { select.value = value; } } };
        global.Option = function (name, value) { return new El('option', { value, name }); };
        global.jQuery = () => ({});
        require(process.argv[1]);

        const state = () => ({
            people: list.children.map((person) => person.getAttribute('data-lt-team-person')),
            choices: search.options.map((option) => option.value).filter(Boolean),
            count: badge.textContent,
            search: search.value,
        });
        const pick = (id) => { search.value = id; listeners.change.forEach((listener) => listener({ target: search })); return state(); };
        const remove = (id) => {
            const button = list.children.find((person) => person.getAttribute('data-lt-team-person') === id).children[0];
            listeners.click.forEach((listener) => listener({ target: button }));
            return state();
        };
        process.stdout.write(JSON.stringify([pick('8'), remove('8'), pick('8'), remove('7'), pick('7')]));
        JS;

    public function test_people_can_be_added_removed_and_added_again(): void
    {
        $this->assertSame([
            ['people' => ['7', '8'], 'choices' => [], 'count' => 2, 'search' => ''],
            ['people' => ['7'], 'choices' => ['8'], 'count' => 1, 'search' => ''],
            ['people' => ['7', '8'], 'choices' => [], 'count' => 2, 'search' => ''],
            ['people' => ['8'], 'choices' => ['7'], 'count' => 1, 'search' => ''],
            ['people' => ['8', '7'], 'choices' => [], 'count' => 2, 'search' => ''],
        ], $this->runInNode(self::TEAM_SHIM));
    }

    public function test_each_control_does_its_one_thing(): void
    {
        $this->assertSame([
            'pick' => ['picture cleared', 'picture read a.png'],
            'clear' => ['picture cleared'],
            'save' => ['picture sent'],
            'removeStatus' => ['row removed #todostatus-12'],
            'addStatus' => ['row added to #todoStatusList'],
            'other' => [],
        ], $this->runInNode(self::SHIM));
    }

    private function runInNode(string $shim): mixed
    {
        if (trim((string) shell_exec('command -v node')) === '') {
            $this->markTestSkipped('Node is not installed.');
        }

        $controller = realpath(__DIR__.'/../../../../../../app/Domain/Projects/Js/projectsController.js');
        $output = (string) shell_exec('node -e '.escapeshellarg($shim).' '.escapeshellarg($controller).' 2>&1');

        return json_decode($output, true) ?? $output;
    }
}

<?php

namespace Unit\public;

use Unit\TestCase;

/**
 * Rows with their own request (comment reactions, project and milestone cards) load shortly before
 * they come into view, and all at once before the page is printed (public/assets/js/app/htmx.js).
 *
 * Runs the real script in Node with a stub page. Skipped when Node isn't installed.
 */
final class LoadNearScreenTest extends TestCase
{
    private const SHIM = <<<'JS'
        const fs = require('fs');
        const triggered = [], requested = [], processed = [], listeners = {};
        let observer;
        global.window = global;
        global.Element = class {
            constructor(name, attributes, visible = true) { this.name = name; this.attributes = attributes; this.visible = visible; this.parentElement = { name: name + ' parent' }; }
            matches(selector) { return selector === '[data-lt-load-near]' && 'data-lt-load-near' in this.attributes; }
            getAttribute(name) { return this.attributes[name] ?? null; }
            removeAttribute(name) { delete this.attributes[name]; }
            checkVisibility() { return this.visible; }
            replaceWith(content) { this.replaced = content.html; delete this.attributes['data-lt-load-near']; }
            replaceChildren(content) { this.filled = content.html; }
        };
        global.IntersectionObserver = class {
            constructor(callback, options) { this.callback = callback; this.options = options; this.watched = []; observer = this; }
            observe(row) { this.watched.push(row); }
            unobserve(row) { this.watched = this.watched.filter((other) => other !== row); }
        };
        global.XMLHttpRequest = class {
            open(method, url, async) { this.url = url; this.async = async; }
            setRequestHeader() {}
            send() { requested.push([this.url, this.async]); this.status = this.url === '/broken' ? 500 : 200; this.responseText = this.url === '/signed-out' ? '' : 'content of ' + this.url; }
        };
        const row = (name, swap, visible) => new Element(name, { 'hx-get': '/' + name, 'hx-swap': swap, 'data-lt-load-near': '' }, visible);
        const rows = [row('seen', 'innerHTML'), row('below', 'innerHTML'), row('reactions', 'outerHTML'), row('closed', 'innerHTML', false), row('broken', 'innerHTML'), row('signed-out', 'outerHTML')];
        global.addEventListener = (type, listener) => { listeners[type] = listener; };
        global.document = {
            addEventListener: (type, listener) => { listeners[type] = listener; },
            querySelector: () => null,
            querySelectorAll: () => rows.filter((element) => element.matches('[data-lt-load-near]')),
            createElement: () => ({ content: {}, set innerHTML(html) { this.content.html = html; } }),
        };
        const htmx = { config: {}, trigger: (element, name) => triggered.push([element.name, name]), process: () => {} };
        global.leantime = { initLoadedContent: (element) => processed.push(element.name) };
        new Function('require', fs.readFileSync(process.argv[1], 'utf8'))(() => htmx);

        [...rows, new Element('something else', {})].forEach((target) => listeners['htmx:afterProcessNode']({ target }));
        const watched = observer.watched.map((element) => element.name);
        observer.callback([{ target: rows[0], isIntersecting: true }, { target: rows[1], isIntersecting: false }]);
        listeners['htmx:afterSwap']({ detail: { target: rows[0] } });
        listeners.beforeprint();
        console.log(JSON.stringify({
            options: observer.options, watched, triggered, requested, processed,
            below: rows[1].filled, reactions: rows[2].replaced, broken: rows[4].filled ?? null, signedOut: rows[5].replaced ?? null,
            below_request: rows[1].getAttribute('hx-get'), still_watched: observer.watched.map((element) => element.name),
            waiting: document.querySelectorAll().map((element) => element.name),
        }));
        JS;

    /** @return array<string, mixed> */
    private function runScript(): array
    {
        $node = trim((string) shell_exec('command -v node'));
        if ($node === '') {
            $this->markTestSkipped('Node is not installed.');
        }

        $output = shell_exec($node.' -e '.escapeshellarg(self::SHIM).' '.escapeshellarg(APP_ROOT.'/public/assets/js/app/htmx.js').' 2>&1');
        $result = json_decode((string) $output, true);
        $this->assertIsArray($result, (string) $output);

        return $result;
    }

    public function test_rows_load_shortly_before_they_show(): void
    {
        $result = $this->runScript();

        $this->assertSame(['seen', 'below', 'reactions', 'closed', 'broken', 'signed-out'], $result['watched']);
        // scrollMargin does the same inside a scrolling window such as the to-do window.
        $this->assertSame(['rootMargin' => '500px 0px', 'scrollMargin' => '500px 0px'], $result['options']);
        $this->assertSame([['seen', 'intersect']], $result['triggered']);
    }

    public function test_printing_loads_the_rows_nobody_scrolled_to(): void
    {
        $result = $this->runScript();

        // Not the loaded row, not one in a closed section. async is false: the browser doesn't wait otherwise.
        $this->assertSame([['/below', false], ['/reactions', false], ['/broken', false], ['/signed-out', false]], $result['requested']);
        $this->assertSame('content of /below', $result['below']);
        $this->assertSame('content of /reactions', $result['reactions']);
        $this->assertSame(['below', 'reactions parent'], $result['processed']);
        // A loaded row doesn't ask again when somebody scrolls to it later.
        $this->assertNull($result['below_request']);
        $this->assertSame(['closed', 'broken', 'signed-out'], $result['still_watched']);
        $this->assertNull($result['broken'], 'An error page must not land on the paper.');
        $this->assertNull($result['signedOut'], 'An empty answer (the session has ended) must not remove the row.');
        $this->assertSame(['closed', 'broken', 'signed-out'], $result['waiting']);
    }
}

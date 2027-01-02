<?php

namespace Unit\public;

use Codeception\Test\Unit;

/**
 * Files/Js/imagePreview.js: a picture in a to-do's Files tab opens in its own dialog on top of the
 * to-do. nyroModal shows one dialog at a time, so opening it there closed the to-do and left its
 * hash in the URL, and the same to-do couldn't be opened again (#4014).
 *
 * Runs the real script in Node with stubs. Skipped when Node isn't installed.
 */
final class ImagePreviewTest extends Unit
{
    private const SHIM = <<<'JS'
        const listeners = {};
        let shown = null;
        const element = (tag) => ({
            tag, on: {}, setAttribute() {}, append() {},
            contains(other) { return other === this; },
            addEventListener(type, listener) { this.on[type] = listener; },
            showModal() { shown = this; },
            close() { this.on.close(); },
            remove() { shown = null; },
        });
        global.document = {
            addEventListener: (type, listener) => { listeners[type] = listener; },
            createElement: element,
            querySelector: () => shown,
            body: { appendChild() {} },
        };
        global.leantime = { i18n: { __: (key) => key } };
        require(process.argv[1]);

        const event = (more) => ({
            defaultPrevented: false, stopped: false,
            preventDefault() { this.defaultPrevented = true; },
            stopPropagation() { this.stopped = true; },
            ...more,
        });
        const click = (extension, more = {}) => {
            const link = { href: '/file', textContent: ' photo ', getAttribute: () => extension };
            const clicked = event({ target: { closest: () => link }, ...more });
            listeners.click(clicked);
            return [clicked.defaultPrevented, shown !== null];
        };
        const escape = () => {
            const pressed = event({ key: 'Escape' });
            listeners.keydown(pressed);
            return [pressed.stopped, shown !== null];
        };

        process.stdout.write(JSON.stringify({
            document: click('pdf'),
            newTab: click('png', { ctrlKey: true }),
            image: click('PNG'),
            escapeOnPicture: escape(),
            escapeWithoutPicture: escape(),
        }));
        JS;

    public function test_a_picture_opens_on_top_and_escape_closes_only_the_picture(): void
    {
        if (trim((string) shell_exec('command -v node')) === '') {
            $this->markTestSkipped('Node is not installed.');
        }

        $script = dirname(__DIR__, 3).'/app/Domain/Files/Js/imagePreview.js';
        $output = (string) shell_exec('node -e '.escapeshellarg(self::SHIM).' '.escapeshellarg($script).' 2>&1');

        $this->assertSame([
            // [the link's own action or the key is held back, a picture is open]
            'document' => [false, false],
            'newTab' => [false, false],
            'image' => [true, true],
            'escapeOnPicture' => [true, false],
            'escapeWithoutPicture' => [false, false],
        ], json_decode($output, true), $output);
    }
}

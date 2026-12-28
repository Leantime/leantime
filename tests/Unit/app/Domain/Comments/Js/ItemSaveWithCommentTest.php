<?php

namespace Unit\app\Domain\Comments\Js;

use Unit\TestCase;

/**
 * Saving a to-do or idea reloads its window, so a comment still in the box is posted first and the
 * save continues once it is stored (commentsController.js).
 *
 * Runs the real controller in Node with a stub DOM: one item form, its comment form and section.
 * Skipped when Node isn't installed.
 */
final class ItemSaveWithCommentTest extends TestCase
{
    private const SHIM = <<<'JS'
        const { text, original, stored, valid, deleting } = JSON.parse(process.argv[2]);
        const log = [];
        const listeners = {};
        global.window = global;
        global.HTMLFormElement = class {
            constructor(fields) { Object.assign(this, fields); }
            getAttribute(name) { return this[name] || ''; }
            reportValidity() { return valid; }
        };
        const commentForm = new HTMLFormElement({
            id: 'commentForm-1', action: '/item', elements: [{ name: 'text', value: text, defaultValue: original }],
        });
        const section = {
            'data-comments-section': 'commentForm-1', isConnected: true,
            getAttribute(name) { return this[name] || null; },
            setAttribute(name, value) { this[name] = value; },
            removeAttribute(name) { delete this[name]; },
            contains: () => false,
        };
        const itemForm = new HTMLFormElement({
            id: 'item', isConnected: true,
            querySelector: () => section,
            requestSubmit(submitter) { submit(submitter); },
        });
        global.document = {
            addEventListener: (type, listener) => { listeners[type] = listener; },
            getElementById: () => commentForm,
            importNode: () => ({}),
        };
        global.DOMParser = class {
            parseFromString() {
                return {
                    querySelector: (selector) => (selector === '[data-comments-section]' ? section : null),
                    getElementById: () => null,
                    querySelectorAll: () => [],
                };
            }
        };
        let finish;
        const wrapper = {
            serializeArray: () => [{ name: 'text', value: text }].concat(deleting ? [{ name: 'delComment', value: '3' }] : []),
            // The fresh section comes with an empty box.
            replaceWith: () => { commentForm.elements = [{ name: 'text', value: '', defaultValue: '' }]; },
            find: (selector) => ({
                remove: () => {},
                val: (value) => log.push('reset ' + (selector.includes('saveAndCloseTicket') ? 'saveAndClose' : '') + ' ' + value),
            }),
        };
        global.jQuery = () => wrapper;
        jQuery.growl = (options) => log.push('growl ' + options.style);
        jQuery.ajax = () => {
            log.push('comment posted');
            const request = {
                done(callback) { if (stored) { finish = callback; } return request; },
                fail(callback) { if (!stored) { finish = callback; } return request; },
            };
            return request;
        };
        global.leantime = { i18n: { __: (key) => key }, initLoadedContent: () => {} };
        const submit = (submitter) => {
            let prevented = false;
            listeners.submit({ target: itemForm, submitter, preventDefault: () => { prevented = true; }, stopPropagation: () => {} });
            if (!prevented) { log.push('item saved by ' + submitter); }
        };

        require(process.argv[1]);
        submit('saveAndClose');
        if (finish) {
            submit('saveAndClose'); // A second click while the comment is on its way.
            finish('');
        }
        process.stdout.write(JSON.stringify(log));
        JS;

    private function saveItem(string $text, string $original = '', bool $stored = true, bool $valid = true, bool $deleting = false): array
    {
        if (trim((string) shell_exec('command -v node')) === '') {
            $this->markTestSkipped('Node is not installed.');
        }

        $controller = APP_ROOT.'/app/Domain/Comments/Js/commentsController.js';
        $scenario = json_encode(['text' => $text, 'original' => $original, 'stored' => $stored, 'valid' => $valid, 'deleting' => $deleting]);
        $output = (string) shell_exec('node -e '.escapeshellarg(self::SHIM).' '.escapeshellarg($controller).' '.escapeshellarg($scenario).' 2>&1');
        $log = json_decode($output, true);
        $this->assertIsArray($log, $output);

        return $log;
    }

    public function test_a_typed_comment_is_posted_once_before_the_item_is_saved(): void
    {
        $this->assertSame(['comment posted', 'item saved by saveAndClose'], $this->saveItem('<p>Hello</p>'));
    }

    public function test_the_item_is_not_saved_when_the_comment_was_not_stored(): void
    {
        $this->assertSame(
            ['comment posted', 'reset saveAndClose 0', 'growl error'],
            $this->saveItem('<p>Hello</p>', stored: false)
        );
    }

    public function test_an_unfinished_question_keeps_the_window_open(): void
    {
        $this->assertSame(['reset saveAndClose 0'], $this->saveItem('<p>Hello?</p>', valid: false), 'nothing posted, nothing saved');
    }

    public function test_an_unfinished_question_does_not_block_deleting_a_comment(): void
    {
        $this->assertContains('comment posted', $this->saveItem('<p>Hello?</p>', valid: false, deleting: true));
    }

    public function test_an_empty_box_or_an_untouched_edit_only_saves_the_item(): void
    {
        $this->assertSame(['item saved by saveAndClose'], $this->saveItem('<p></p>'));
        $this->assertSame(['item saved by saveAndClose'], $this->saveItem('<p>First</p>', original: '<p>First</p>'));
    }
}

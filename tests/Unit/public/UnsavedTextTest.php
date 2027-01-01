<?php

namespace Unit\public;

use Codeception\Test\Unit;

/**
 * core/unsavedText.js: what was typed in a new item's dialog is kept when it closes without saving,
 * per person and project, and is gone after a save.
 *
 * Runs the real script in Node with stubs. Skipped when Node isn't installed.
 */
class UnsavedTextTest extends Unit
{
    private const SHIM = <<<'JS'
        const [scriptPath, path, stored, title, description, steps, answer] = process.argv.slice(1);
        const store = JSON.parse(stored);
        Object.defineProperty(store, 'getItem', { value: (key) => (key in store ? store[key] : null) });
        Object.defineProperty(store, 'setItem', { value: (key, value) => { store[key] = value; } });
        Object.defineProperty(store, 'removeItem', { value: (key) => { delete store[key]; } });

        const field = (name, tagName) => ({ name, tagName, value: '', defaultValue: '' });
        const elements = { headline: field('headline', 'INPUT'), description: field('description', 'TEXTAREA') };
        const notice = { hidden: true, querySelector: () => ({ addEventListener() {} }) };
        const attributes = { 'data-lt-unsaved-text': 'todo:1:3', 'data-lt-saved-marker': '/tickets/showTicket/', action: '/tickets/newTicket' };
        const form = { elements, getAttribute: (name) => attributes[name], querySelector: () => notice };

        global.window = global;
        global.window.sessionStorage = store;
        global.window.addEventListener = () => {};
        global.location = { pathname: path };
        global.document = { querySelector: () => form };
        global.leantime = {};
        let filter; let onSend; let onSuccess;
        global.jQuery = (argument) => (typeof argument === 'function' ? argument() : {
            ajaxSend: (listener) => { onSend = listener; },
            ajaxSuccess: (listener) => { onSuccess = listener; },
        });
        global.jQuery.nmFilters = (added) => { filter = added.unsavedText; };
        require(scriptPath);

        const dialog = { elts: { cont: [{ querySelector: () => form }] } };
        const xhr = { responseText: answer };
        const run = {
            serverText: () => { elements.headline.value = elements.headline.defaultValue = 'From the server'; },
            open: () => filter.afterShowCont(dialog),
            type: () => { elements.headline.value = title; elements.description.value = description; },
            close: () => filter.beforeClose(dialog),
            send: () => onSend({}, xhr, { type: 'POST', url: '/tickets/newTicket' }),
            answer: () => onSuccess({}, xhr),
            typeNext: () => { elements.headline.value = 'The next one'; },
        };
        steps.split(',').filter(Boolean).forEach((step) => run[step]());
        process.stdout.write(JSON.stringify({ store, title: elements.headline.value, description: elements.description.value, notice: !notice.hidden }));
        JS;

    private const KEY = 'lt-unsaved-text:todo:1:3';

    public function test_typed_text_is_kept_when_the_dialog_closes_and_comes_back(): void
    {
        $kept = $this->run_steps('open,type,close', title: 'Call the library', description: '<p>They close at five</p>');
        $this->assertSame(
            ['headline' => 'Call the library', 'description' => '<p>They close at five</p>'],
            json_decode($kept['store'][self::KEY], true)
        );
        $this->assertFalse($kept['notice']);

        $reopened = $this->run_steps('open', stored: $kept['store']);
        $this->assertSame('Call the library', $reopened['title']);
        $this->assertSame('<p>They close at five</p>', $reopened['description']);
        $this->assertTrue($reopened['notice']);
    }

    public function test_an_empty_dialog_keeps_nothing(): void
    {
        $this->assertSame([], $this->run_steps('open,type,close', title: ' ', description: '<p></p>')['store']);

        // A title is plain text, so this one isn't empty.
        $this->assertArrayHasKey(self::KEY, $this->run_steps('open,type,close', title: '<br>')['store']);

        // Emptied by hand after the text came back.
        $stored = [self::KEY => json_encode(['headline' => 'Old', 'description' => ''])];
        $this->assertSame([], $this->run_steps('open,type,close', stored: $stored)['store']);
    }

    public function test_text_from_the_server_is_not_replaced(): void
    {
        $stored = [self::KEY => json_encode(['headline' => 'Old', 'description' => 'Old'])];
        $opened = $this->run_steps('serverText,open', stored: $stored);

        $this->assertSame('From the server', $opened['title']);
        $this->assertSame('', $opened['description']);
        $this->assertFalse($opened['notice']);
    }

    public function test_text_is_forgotten_only_when_the_answer_shows_the_saved_item(): void
    {
        $saved = '<form action="http://localhost/tickets/showTicket/12">';
        $formAgain = '<form data-lt-unsaved-text="todo:1:3" data-lt-saved-marker="/tickets/showTicket/">';
        $signIn = '<form action="http://localhost/auth/login">';

        $this->assertSame([], $this->run_steps('open,type,send,answer', title: 'New', answer: $saved)['store']);
        $this->assertArrayHasKey(self::KEY, $this->run_steps('open,type,send,answer', title: 'New', answer: $formAgain)['store']);
        $this->assertArrayHasKey(self::KEY, $this->run_steps('open,type,send,answer', title: 'New', answer: $signIn)['store']);

        // Another new item, closed while the first one was still saving.
        $next = $this->run_steps('open,type,send,typeNext,close,answer', title: 'New', answer: $saved)['store'];
        $this->assertStringContainsString('The next one', $next[self::KEY]);
    }

    public function test_the_sign_in_page_removes_everything_kept(): void
    {
        $stored = [self::KEY => '{}', 'lt-unsaved-text:todo:2:9' => '{}', 'something-else' => 'stays'];

        $this->assertSame(['something-else' => 'stays'], $this->run_steps('', path: '/auth/login', stored: $stored)['store']);
        $this->assertCount(3, $this->run_steps('', stored: $stored)['store']);
    }

    private function run_steps(string $steps, string $path = '/tickets/showKanban', array $stored = [], string $title = '', string $description = '', string $answer = ''): array
    {
        if (trim((string) shell_exec('command -v node')) === '') {
            $this->markTestSkipped('Node is not installed.');
        }

        $arguments = [
            self::SHIM,
            dirname(__DIR__, 3).'/public/assets/js/app/core/unsavedText.js',
            $path,
            json_encode((object) $stored),
            $title,
            $description,
            $steps,
            $answer,
        ];
        $output = (string) shell_exec('node -e '.implode(' ', array_map('escapeshellarg', $arguments)).' 2>&1');
        $result = json_decode($output, true);
        $this->assertIsArray($result, $output);

        return $result;
    }
}

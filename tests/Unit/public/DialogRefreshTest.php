<?php

namespace Unit\public;

use Codeception\Test\Unit;

/**
 * core/modals.js: closing a dialog refreshes the page only when something was saved to Leantime while
 * it was open. A report a statistics script sends to its own server in the meantime is not a save.
 *
 * Runs the real script in Node with stubs. Skipped when Node isn't installed.
 */
final class DialogRefreshTest extends Unit
{
    private const SHIM = <<<'JS'
        let open = null;
        let options = null;
        let refreshed = false;
        const handlers = {};
        let ajaxSend = null;
        global.window = global;
        global.innerWidth = 1280;
        global.addEventListener = () => {};
        global.history = { pushState: () => {} };
        global.location = {
            hash: '#/notifications/comingUp', href: 'https://work.example/dashboard/home', origin: 'https://work.example',
            pathname: '/dashboard/home', search: '', reload: () => { refreshed = true; },
        };
        global.document = {
            addEventListener: (name, handler) => { handlers[name] = handler; },
            querySelector: () => null, querySelectorAll: () => [], body: {}, activeElement: null, title: '',
        };
        global.fetch = () => Promise.resolve();
        global.jQuery = () => ({ ready: (callback) => callback(), ajaxSend: (callback) => { ajaxSend = callback; } });
        jQuery.nmFilters = () => {};
        jQuery.nmTop = () => open;
        jQuery.nmManual = (url, given) => { options = given; open = {}; };
        global.leantime = { appUrl: 'https://work.example', initLoadedContent: () => {} };
        require(process.argv[1]);

        const post = { method: 'POST' };
        const result = {};
        const closeAfter = (name, action) => {
            refreshed = false;
            leantime.modals.openModal();
            action();
            options.callbacks.beforeClose();
            open = null;
            result[name] = refreshed;
        };
        closeAfter('only read', () => fetch('/api/news'));
        closeAfter('report by fetch', () => fetch('https://stats.example/collect', post));
        closeAfter('report by Request', () => fetch(new Request('https://stats.example/collect', post)));
        closeAfter('report by ajax', () => ajaxSend({}, {}, { type: 'POST', url: 'https://stats.example/collect' }));
        closeAfter('save by fetch', () => fetch('/api/jsonrpc', post));
        closeAfter('save by full address', () => fetch(new URL('https://work.example/api/jsonrpc'), post));
        closeAfter('save by Request', () => fetch(new Request('https://work.example/api/jsonrpc', post)));
        closeAfter('save by ajax', () => ajaxSend({}, {}, { type: 'POST', url: '/tickets/showTicket/1' }));
        closeAfter('save by htmx', () => handlers['htmx:beforeRequest']({ detail: { requestConfig: { verb: 'post', path: '/hx/tickets/save' } } }));
        process.stdout.write(JSON.stringify(result));
        process.exit(0);
        JS;

    public function test_only_a_save_to_leantime_refreshes_the_page_when_a_dialog_closes(): void
    {
        if (trim((string) shell_exec('command -v node')) === '') {
            $this->markTestSkipped('Node is not installed.');
        }

        $script = dirname(__DIR__, 3).'/public/assets/js/app/core/modals.js';
        $output = (string) shell_exec('node -e '.escapeshellarg(self::SHIM).' '.escapeshellarg($script).' 2>&1');

        $this->assertSame([
            'only read' => false,
            'report by fetch' => false,
            'report by Request' => false,
            'report by ajax' => false,
            'save by fetch' => true,
            'save by full address' => true,
            'save by Request' => true,
            'save by ajax' => true,
            'save by htmx' => true,
        ], json_decode($output, true), $output);
    }
}

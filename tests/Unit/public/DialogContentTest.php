<?php

namespace Unit\public;

use Codeception\Test\Unit;

/**
 * core/modals.js: every dialog, also one a page opens itself with nyroModal, gets its content set up
 * when it is shown (date pickers, enhanced selects …) and released when it closes or when a save
 * replaces it. Enhanced selects put their list on <body>, so a dialog that isn't released leaves
 * those behind.
 *
 * Runs the real script in Node with stubs. Skipped when Node isn't installed.
 */
final class DialogContentTest extends Unit
{
    private const SHIM = <<<'JS'
        const log = [];
        let filters = {};
        global.window = global;
        global.window.addEventListener = () => {};
        global.location = { hash: '' };
        global.document = { addEventListener: () => {}, querySelector: () => null, querySelectorAll: () => [] };
        global.jQuery = () => ({ ready: (callback) => callback(), ajaxSend: () => {} });
        global.jQuery.nmFilters = (added) => { filters = { ...filters, ...added }; };
        global.leantime = {
            appUrl: 'http://localhost',
            initLoadedContent: (root) => log.push(['set up', root.id]),
            selectController: { destroyWithin: (root) => log.push(['released', root.id]) },
        };
        require(process.argv[1]);

        const dialog = { elts: { cont: [{ id: 'dialog', querySelectorAll: () => [] }] } };
        const active = Object.values(filters).filter((filter) => filter.is(dialog));
        const fire = (step) => { log.push(step); active.forEach((filter) => filter[step](dialog)); };
        // nyroModal's order: open, save inside the dialog (new content replaces the old), close.
        ['filledContent', 'afterShowCont', 'filledContent', 'afterShowCont', 'beforeClose'].forEach(fire);
        process.stdout.write(JSON.stringify(log));
        JS;

    public function test_any_dialog_is_set_up_when_shown_and_released_when_replaced_or_closed(): void
    {
        if (trim((string) shell_exec('command -v node')) === '') {
            $this->markTestSkipped('Node is not installed.');
        }

        $script = dirname(__DIR__, 3).'/public/assets/js/app/core/modals.js';
        $output = (string) shell_exec('node -e '.escapeshellarg(self::SHIM).' '.escapeshellarg($script).' 2>&1');

        $this->assertSame([
            'filledContent', ['released', 'dialog'],
            'afterShowCont', ['set up', 'dialog'],
            'filledContent', ['released', 'dialog'],
            'afterShowCont', ['set up', 'dialog'],
            'beforeClose', ['released', 'dialog'],
        ], json_decode($output, true), $output);
    }
}

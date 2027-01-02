<?php

namespace Unit\public;

use Codeception\Test\Unit;

/**
 * core/menus.js: with a small menu open in a dialog, Escape is marked as the menu's, so
 * jquery.nyroModal keeps the dialog open. A menu that doesn't close by itself is closed. With no
 * menu open the key is left alone and the dialog closes.
 *
 * Runs the real script in Node with stubs. Skipped when Node isn't installed.
 */
final class SmallMenuEscapeTest extends Unit
{
    private const SHIM = <<<'JS'
        const [scriptPath, dialogOpen, openMenu, answer] = process.argv.slice(1);
        const keydowns = [];
        const menu = {
            isConnected: true,
            style: {},
            shown: true,
            getClientRects() { return this.shown && this.style.display !== 'none' ? [1] : []; },
            drilled: answer.includes('panel'),
            classList: {
                contains: (name) => name === 'lt-drilled' && menu.drilled,
                remove: () => { menu.drilled = false; log.push('left the panel'); },
            },
            querySelectorAll: () => [],
            querySelector: () => null,
            closest: () => null,
            click() { log.push('clicked menu'); },
        };
        const log = [];
        global.window = global;
        global.window.addEventListener = (type, listener) => type === 'keydown' && keydowns.push(listener);
        global.leantime = {};
        global.document = {
            addEventListener: () => {},
            querySelector: () => (dialogOpen === '1' ? {} : null),
            querySelectorAll: (selector) => (openMenu !== '' && selector.includes(openMenu) ? [menu] : []),
            body: { click: () => log.push('clicked outside') },
        };
        require(scriptPath);

        const event = { key: 'Escape' };
        keydowns.forEach((listener) => listener(event));
        // What the menu's own code does with the key.
        menu.shown = answer !== 'closes';
        menu.drilled = answer === 'ignores the key in a panel';
        setTimeout(() => process.stdout.write(JSON.stringify({
            menuTookIt: event.ltClosesMenu === true,
            hidden: menu.style.display === 'none',
            log,
        })), 20);
        JS;

    /**
     * @dataProvider situations
     */
    public function test_escape_closes_an_open_small_menu_first(bool $dialogOpen, string $openMenu, string $answer, array $expected): void
    {
        if (trim((string) shell_exec('command -v node')) === '') {
            $this->markTestSkipped('Node is not installed.');
        }

        $arguments = [
            self::SHIM,
            dirname(__DIR__, 3).'/public/assets/js/app/core/menus.js',
            $dialogOpen ? '1' : '0',
            $openMenu,
            $answer,
        ];
        $output = (string) shell_exec('node -e '.implode(' ', array_map('escapeshellarg', $arguments)).' 2>&1');

        $this->assertSame($expected, json_decode($output, true), $output);
    }

    public static function situations(): array
    {
        $notTheMenus = ['menuTookIt' => false, 'hidden' => false, 'log' => []];

        return [
            'no menu open' => [true, '', 'nothing', $notTheMenus],
            'menu on a page without a dialog' => [false, '.tiptap-slash-popup', 'nothing', $notTheMenus],
            'menu that closes itself' => [true, '.tiptap-slash-popup', 'closes', ['menuTookIt' => true, 'hidden' => false, 'log' => []]],
            'editor list that stays' => [true, '.tiptap-mention-popup', 'nothing', ['menuTookIt' => true, 'hidden' => true, 'log' => []]],
            'editor window' => [true, '.tiptap-math-dialog__overlay', 'nothing', ['menuTookIt' => true, 'hidden' => false, 'log' => ['clicked menu']]],
            'dropdown that goes back to its top level' => [true, '.nyroModalCont .open > .dropdown-menu', 'leaves the panel', ['menuTookIt' => true, 'hidden' => false, 'log' => []]],
            'dropdown in a panel, focus elsewhere' => [true, '.nyroModalCont .open > .dropdown-menu', 'ignores the key in a panel', ['menuTookIt' => true, 'hidden' => false, 'log' => ['left the panel']]],
            'dropdown that stays' => [true, '.nyroModalCont .open > .dropdown-menu', 'nothing', ['menuTookIt' => true, 'hidden' => false, 'log' => ['clicked outside']]],
            'enhanced select that stays' => [true, '.ss-content.ss-open-below', 'nothing', ['menuTookIt' => true, 'hidden' => false, 'log' => ['clicked outside']]],
        ];
    }
}

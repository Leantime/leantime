<?php

namespace Unit\app\Domain\Ideas\Js;

use Unit\TestCase;

/**
 * Closing the dialog loads the page behind it from its address, which can hold the id of the old
 * board. After a board is created, the address holds the new one.
 *
 * Runs the real ideasController.js in Node with stubs. Skipped when Node isn't installed.
 */
final class NewBoardAddressTest extends TestCase
{
    private const SHIM = <<<'JS'
        let address = process.argv[2];
        let loaded;
        global.window = {
            location: { pathname: address, hash: '#/ideas/boardDialog' },
            history: { replaceState: (state, title, url) => { address = url; } },
        };
        global.document = { title: 'Ideas', addEventListener: (name, listener) => { if (name === 'lt:ui:content.loaded') { loaded = listener; } } };
        global.leantime = {};
        global.jQuery = () => ({});
        require(process.argv[1]);
        const board = process.argv[3];
        loaded({ detail: { root: { querySelector: () => (board ? { getAttribute: () => board } : null) } } });
        process.stdout.write(address);
        JS;

    private function addressAfter(string $address, string $newBoard): string
    {
        if (trim((string) shell_exec('command -v node')) === '') {
            $this->markTestSkipped('Node is not installed.');
        }

        $arguments = [dirname(__DIR__, 6).'/app/Domain/Ideas/Js/ideasController.js', $address, $newBoard];

        return (string) shell_exec('node -e '.escapeshellarg(self::SHIM).' '.implode(' ', array_map(escapeshellarg(...), $arguments)).' 2>&1');
    }

    public function test_the_page_points_to_the_new_board(): void
    {
        $this->assertSame('/ideas/showBoards/43#/ideas/boardDialog', $this->addressAfter('/ideas/showBoards/42', '43'));
        $this->assertSame('/ideas/showBoards/43#/ideas/boardDialog', $this->addressAfter('/ideas/showBoards', '43'));
        $this->assertSame('/leantime/ideas/advancedBoards/43#/ideas/boardDialog', $this->addressAfter('/leantime/ideas/advancedBoards/42', '43'));
    }

    public function test_other_dialogs_and_pages_keep_their_address(): void
    {
        $this->assertSame('/ideas/showBoards/42', $this->addressAfter('/ideas/showBoards/42', ''));
        $this->assertSame('/dashboard/home', $this->addressAfter('/dashboard/home', '43'));
    }
}

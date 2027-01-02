<?php

namespace Unit\app\Domain\Ideas\Js;

use Unit\TestCase;

/**
 * The ideas on the wall get their place while the page arrives. Placed only when the page is done,
 * they first stand in one long column and then jump.
 *
 * Runs the real controller in Node with stubs that record what it does. Skipped without Node.
 */
final class IdeaWallTest extends TestCase
{
    private const SHIM = <<<'JS'
        const calls = [];
        const observers = [];
        let wall = null;
        global.MutationObserver = class {
            constructor(callback) { this.callback = callback; observers.push(this); }
            observe(target) { this.target = target; }
            disconnect() { this.target = null; }
        };
        const arrives = (target) => observers.filter((observer) => observer.target === target).forEach((observer) => observer.callback());
        const page = {};
        const on = {};
        global.document = {
            readyState: 'loading',
            documentElement: page,
            getElementById: (id) => (id === 'ideaMason' ? wall : null),
            addEventListener: (name, handler) => { on[name] = handler; },
        };
        global.window = global;
        global.location = { pathname: process.argv[2] };
        global.leantime = {};
        global.jQuery = () => ({ packery(first) { calls.push(typeof first === 'string' ? first : 'start instant=' + first.layoutInstant); return this; } });
        global.jQuery.extend = Object.assign;
        require(process.argv[1]);

        arrives(page);           // the head: no wall yet
        wall = {};
        arrives(page);           // the wall
        arrives(wall);           // its first ideas
        arrives(wall);           // the rest
        arrives(page);           // what comes after the wall
        on.DOMContentLoaded?.();
        console.log(JSON.stringify({ calls, watchingPage: observers.some((observer) => observer.target === page) }));
        JS;

    public function test_ideas_get_their_place_as_they_arrive(): void
    {
        $result = $this->arrive('/ideas/showBoards/89');

        $this->assertSame(['start instant=true', 'reloadItems', 'layout', 'reloadItems', 'layout'], $result['calls']);
        $this->assertFalse($result['watchingPage'], 'nothing keeps watching the page');
    }

    public function test_other_pages_watch_nothing(): void
    {
        $this->assertSame(['calls' => [], 'watchingPage' => false], $this->arrive('/tickets/showKanban'));
    }

    /** @return array{calls: list<string>, watchingPage: bool} */
    private function arrive(string $path): array
    {
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            $this->markTestSkipped('Node is not installed.');
        }

        exec(implode(' ', array_map(escapeshellarg(...), [$node, '-e', self::SHIM, APP_ROOT.'/app/Domain/Ideas/Js/ideasController.js', $path])).' 2>&1', $output, $exitCode);
        $this->assertSame(0, $exitCode, implode("\n", $output));

        return json_decode((string) end($output), true);
    }
}

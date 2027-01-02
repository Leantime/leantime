<?php

namespace Unit\app\Domain\Tickets\Js;

use Unit\TestCase;

/**
 * ticketsController.initSubtaskLine() draws the line from a board card's subtask count to a
 * subtask's card. LeaderLine re-draws every line it knows when the window is resized and stops at
 * the first one whose card left the page, so a line must be removed together with its cards.
 *
 * Runs the real controller in Node with stubs that record what it does. Skipped when Node isn't
 * installed.
 */
final class SubtaskLineTest extends TestCase
{
    private const SHIM = <<<'JS'
        const calls = [];
        const scenario = JSON.parse(process.argv[2]);
        const elements = Object.fromEntries(scenario.elements.map((id) => [id, { id, handlers: {} }]));
        global.document = { addEventListener: () => {}, getElementById: (id) => elements[id] || null };
        global.window = global;
        global.leantime = { i18n: { __: (key) => key } };
        global.LeaderLine = class {
            constructor(start, end) { calls.push(['drawn', start.element.id, end.id]); }
            position() { calls.push(['position']); }
            remove() { calls.push(['removed']); }
            static mouseHoverAnchor(options) { return options; }
        };
        global.jQuery = function (target) {
            const items = typeof target === 'string'
                ? target.split(', ').map((selector) => elements[selector.slice(1)]).filter(Boolean)
                : [target];
            const wrapped = {
                add: (other) => { items.push(other); return wrapped; },
                on: (event, handler) => items.forEach((item) => { (item.handlers[event] ||= []).push(handler); }),
            };
            return wrapped;
        };
        require(process.argv[1]);
        leantime.ticketsController.initSubtaskLine(110, 130);
        scenario.events.forEach(([id, event]) => (elements[id].handlers[event] || []).forEach((handler) => handler()));
        process.stdout.write(JSON.stringify(calls));
        JS;

    private const CARDS = ['ticket_110', 'subtaskLink_110', 'ticket_130'];

    /**
     * @param  array<int, string>  $elements  ids on the page
     * @param  array<int, array{0: string, 1: string}>  $events  [element id, event]
     * @return array<int, array<int, string>>
     */
    private function runScenario(array $elements, array $events): array
    {
        if (trim((string) shell_exec('command -v node')) === '') {
            $this->markTestSkipped('Node is not installed.');
        }

        $controller = realpath(__DIR__.'/../../../../../../app/Domain/Tickets/Js/ticketsController.js');
        $scenario = json_encode(['elements' => $elements, 'events' => $events]);
        $command = 'node -e '.escapeshellarg(self::SHIM).' '.escapeshellarg($controller).' '.escapeshellarg($scenario);

        $output = (string) shell_exec($command.' 2>&1');
        $calls = json_decode($output, true);
        $this->assertIsArray($calls, $output);

        return $calls;
    }

    public function test_a_line_is_removed_once_when_the_board_with_both_cards_goes_away(): void
    {
        $calls = $this->runScenario(self::CARDS, [['subtaskLink_110', 'remove'], ['ticket_130', 'remove']]);

        $this->assertSame([['drawn', 'subtaskLink_110', 'ticket_130'], ['removed']], $calls);
    }

    public function test_a_line_is_removed_when_only_the_subtask_card_goes_away(): void
    {
        $calls = $this->runScenario(self::CARDS, [['ticket_130', 'remove'], ['ticket_110', 'mouseup']]);

        $this->assertSame([['drawn', 'subtaskLink_110', 'ticket_130'], ['removed']], $calls);
    }

    public function test_a_line_follows_a_moved_card(): void
    {
        $calls = $this->runScenario(self::CARDS, [['ticket_130', 'mouseup'], ['ticket_110', 'mouseup']]);

        $this->assertSame([['drawn', 'subtaskLink_110', 'ticket_130'], ['position'], ['position']], $calls);
    }

    public function test_no_line_without_the_parent_card_on_the_board(): void
    {
        $this->assertSame([], $this->runScenario(['ticket_130'], []));
    }
}

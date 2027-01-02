<?php

namespace Unit\app\Domain\Tickets\Js;

use Unit\TestCase;

/**
 * ticketsController.initMilestoneDatesAsyncUpdate(), the dates in the milestone tables: a pick saves
 * every date that changed, also the one that moved along, and a date that could not be saved is sent
 * again with the next pick.
 *
 * Runs the real controller and repository in Node with stubs. Skipped when Node isn't installed.
 */
final class MilestoneTableDatesTest extends TestCase
{
    private const SHIM = <<<'JS'
        const sent = [];
        let answer = 'saved';
        let changed;
        const from = { value: '2026-12-01', getAttribute: () => '3' };
        const to = { value: '2026-12-10' };
        global.window = global;
        global.document = { addEventListener: () => {} };
        global.leantime = {
            i18n: { __: () => '' },
            dateController: { initDateRangePicker: () => {} },
            rpc: (method, params) => {
                sent.push(params.values);
                return answer === 'offline' ? Promise.reject(new Error('offline')) : Promise.resolve(answer === 'saved');
            },
        };
        global.jQuery = (selector) => {
            if (selector === '.milestoneEditFromAsync') { return { each: (handler) => handler.call(from) }; }
            if (selector === '.toDateTicket-3') { return [to]; }
            return { on: (event, handler) => { changed = handler; } };
        };
        global.jQuery.growl = () => {};
        console.log = console.error = () => {};
        // As a page does it, in the global scope: the repository starts with "var leantime".
        const run = (file) => require('vm').runInThisContext(require('fs').readFileSync(file, 'utf8'), file);
        run(process.argv[1]);
        run(process.argv[2]);
        leantime.ticketsController.initMilestoneDatesAsyncUpdate();
        (async () => {
            for (const pick of JSON.parse(process.argv[3])) {
                answer = pick.answer || 'saved';
                from.value = pick.from;
                to.value = pick.to;
                changed();
                await new Promise((done) => setTimeout(done, 5));
            }
            process.stdout.write(JSON.stringify(sent));
        })();
        JS;

    /**
     * @param  array<int, array<string, mixed>>  $picks  what the two fields say after each pick
     * @return array<int, array<string, string>> the values sent to the server
     */
    private function sentAfter(array $picks): array
    {
        if (trim((string) shell_exec('command -v node')) === '') {
            $this->markTestSkipped('Node is not installed.');
        }

        $scripts = dirname(__DIR__, 6).'/app/Domain/Tickets/Js/';
        $arguments = [$scripts.'ticketsRepository.js', $scripts.'ticketsController.js', json_encode($picks)];
        $output = (string) shell_exec('node -e '.escapeshellarg(self::SHIM).' '.implode(' ', array_map('escapeshellarg', $arguments)).' 2>&1');
        $sent = json_decode($output, true);
        $this->assertIsArray($sent, $output);

        return $sent;
    }

    public function test_only_the_date_that_changed_is_saved(): void
    {
        $this->assertSame([['editTo' => '2026-12-12']], $this->sentAfter([['from' => '2026-12-01', 'to' => '2026-12-12']]));
    }

    public function test_a_date_that_moved_along_is_saved_too(): void
    {
        $this->assertSame(
            [['editFrom' => '2026-12-20'], ['editTo' => '2026-12-20']],
            $this->sentAfter([['from' => '2026-12-20', 'to' => '2026-12-20']])
        );
    }

    public function test_a_date_that_could_not_be_saved_is_sent_again(): void
    {
        $pick = ['from' => '2026-12-05', 'to' => '2026-12-10'];

        foreach (['offline', 'refused'] as $answer) {
            $this->assertSame(
                [['editFrom' => '2026-12-05'], ['editFrom' => '2026-12-05']],
                $this->sentAfter([$pick + ['answer' => $answer], $pick, $pick]),
                $answer
            );
        }
    }
}

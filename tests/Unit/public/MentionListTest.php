<?php

namespace Unit\public;

use Unit\TestCase;

/**
 * The @ list of the text editor (core/tiptap/extensions/mention.js) asks the server for people
 * after the @ and after every letter. The answers can come back in any order.
 *
 * Runs the real file in Node. Tiptap is replaced by a stub that calls it the way Tiptap's
 * suggestion plugin does: every answer is handed over with the props of the newest letter.
 * Skipped when Node isn't installed.
 */
final class MentionListTest extends TestCase
{
    private const SHIM = <<<'JS'
        const Module = require('module');
        const plugin = { active: false };
        const mention = { extend: () => mention, configure: (options) => options.suggestion };
        const load = Module._load;
        Module._load = (name, ...rest) => name.startsWith('@tiptap/')
            ? { default: mention, mergeAttributes: Object.assign, PluginKey: class { getState() { return plugin; } } }
            : load(name, ...rest);

        const popups = [];
        global.window = { innerHeight: 800, innerWidth: 1200 };
        global.document = {
            createElement: () => ({
                style: {},
                querySelectorAll: () => [],
                set textContent(text) { this.innerHTML = text; },
            }),
            body: { appendChild: (popup) => popups.push(popup) },
        };
        const requests = [];
        global.leantime = {
            i18n: { __: (key) => key },
            rpc: (method, params) => new Promise((resolve) => requests.push({ params, resolve })),
        };

        const suggestion = require(process.argv[1]).createMentionExtension();
        const list = suggestion.render();
        const people = { ada: { id: 1, firstname: 'Ada', lastname: 'Lovelace' }, bo: { id: 2, firstname: 'Bo', lastname: 'Diaz' } };
        let props;
        const type = async (call, query) => {
            plugin.active = true;
            props = { query, items: [], editor: {}, clientRect: () => ({ top: 10, bottom: 20, left: 5 }), command: () => {} };
            props.items = await suggestion.items({ query });
            list[call](props);
        };
        const answer = async (request, users) => {
            requests[request].resolve(users);
            await new Promise((resolve) => setTimeout(resolve, 5));
        };
        const shown = () => popups.filter((popup) => popup.style.display === 'block')
            .map((popup) => [...popup.innerHTML.matchAll(/__name">([^<]*)/g)].map((match) => match[1]));

        (async () => {
            const result = {};
            const errors = [];
            const run = (call, query) => type(call, query).catch((error) => errors.push(error.message));
            run('onStart', '');
            run('onUpdate', 'ad');
            result.keysBeforeTheList = list.onKeyDown({ event: { key: 'Enter', preventDefault: () => {} } });
            await answer(1, [people.ada]);
            result.letterFirst = shown();
            await answer(0, [people.ada, people.bo]);
            result.lateAnswer = shown();
            list.onExit();
            run('onStart', '');
            plugin.active = false;
            list.onExit();
            await answer(2, [people.ada, people.bo]);
            result.afterTheMention = shown();
            run('onStart', '');
            run('onUpdate', 'bo');
            requests[3].resolve([people.ada, people.bo]);
            await answer(4, [people.bo]);
            result.bothAtOnce = shown();
            list.onExit();
            list.onUpdate(props);
            result.movedToAnotherMention = shown();
            result.params = requests.slice(0, 3).map((request) => request.params);
            process.stdout.write(JSON.stringify({ ...result, errors }));
        })();
        JS;

    /**
     * @return array<string, mixed>
     */
    private function typeAMention(): array
    {
        if (trim((string) shell_exec('command -v node')) === '') {
            $this->markTestSkipped('Node is not installed.');
        }

        $file = realpath(__DIR__.'/../../../public/assets/js/app/core/tiptap/extensions/mention.js');
        $output = (string) shell_exec('node -e '.escapeshellarg(self::SHIM).' '.escapeshellarg($file).' 2>&1');
        $result = json_decode($output, true);
        $this->assertIsArray($result, $output);

        return $result;
    }

    public function test_the_list_shows_the_people_for_what_is_typed_now(): void
    {
        $result = $this->typeAMention();

        $this->assertSame([], $result['errors']);
        $this->assertSame([['Ada Lovelace']], $result['letterFirst'], 'the answer for the letters came before the one for the @');
        $this->assertSame([['Ada Lovelace']], $result['lateAnswer'], 'the late answer for the @ changes nothing');
        $this->assertSame([], $result['afterTheMention'], 'an answer after the mention is finished opens nothing');
        $this->assertSame([['Bo Diaz']], $result['bothAtOnce'], 'both answers arrived together');
        $this->assertSame([['Bo Diaz']], $result['movedToAnotherMention'], 'closing the list for the last mention does not keep the next one closed');
    }

    public function test_an_at_sign_alone_asks_for_everyone_without_an_empty_query(): void
    {
        $this->assertSame([[], ['query' => 'ad'], []], $this->typeAMention()['params']);
    }

    public function test_keys_belong_to_the_text_while_no_list_is_shown(): void
    {
        $this->assertFalse($this->typeAMention()['keysBeforeTheList']);
    }
}

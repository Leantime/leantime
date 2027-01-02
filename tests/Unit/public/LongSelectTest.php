<?php

namespace Unit\public;

use Unit\TestCase;

/**
 * Long lists (data-lt-search-url) in core/selects.js: the search box asks the server, the last search
 * wins, and narrowing the list keeps the picked option. Runs the real file in Node with a stand-in for
 * SlimSelect. Skipped when Node isn't installed.
 */
final class LongSelectTest extends TestCase
{
    private const SHIM = <<<'JS'
        const asked = [], answers = [];
        global.window = { location: { href: 'http://lt.test/dashboard' } };
        global.htmx = { onLoad: () => {} };
        global.leantime = { i18n: { __: (key) => key } };
        global.document = {
            addEventListener: () => {},
            createElement: () => ({ set innerHTML(names) {
                this.options = names.split(',').filter(Boolean).map((name) => ({ value: name, text: name, disabled: false, className: '', dataset: { value: '13' } }));
            } }),
        };
        global.fetch = (url) => { asked.push(url.pathname + url.search); return new Promise((resolve) => answers.push((names) => resolve({ ok: true, text: () => Promise.resolve(names) }))); };
        let config, data = [{ value: '', text: '' }, { value: '5', text: 'Picked', selected: true, display: false }, { id: 'known6', value: '6', text: 'Other' }];
        global.SlimSelect = function (given) { config = given; this.getData = () => data; this.setData = (next) => { data = next; }; this.render = { content: { search: { input: { value: '' } } } }; this.search = (term) => { this.shown = config.events.search(term); }; };
        require(process.argv[1]);

        const attributes = { 'data-lt-select': 'true', 'data-lt-search-url': 'http://lt.test/hx/list?without=1', 'aria-label': 'To-do' };
        const select = {
            options: [], querySelectorAll: () => [], closest: () => null, matches: () => true,
            getAttribute: (name) => attributes[name] ?? null, hasAttribute: (name) => name in attributes, setAttribute: (name, value) => { attributes[name] = value; },
        };
        leantime.selectController.init(select);

        (async () => {
            const values = (options) => options.map((option) => option.value);
            const seen = { search: config.settings.showSearch, empty: values(config.events.search(' ')) };
            let first = 'never shown';
            config.events.search('re').then((options) => { first = values(options); });
            const second = config.events.search('report');
            answers[1]('8,9'); answers[0]('7');
            seen.second = values(await second);
            // 6 is in the list already: the found one is the same option, or picking it would be lost.
            const found = config.events.search('other');
            answers[2]('6,7');
            seen.foundIds = (await found).map((option) => option.id ?? 'new');
            const narrowed = leantime.selectController.narrow(select, 'projectId', 13);
            answers[3]('5,12');
            await narrowed;
            seen.narrowed = values(data); seen.pickedIsShown = data[1].display;

            // A project is picked while a search for the one before it is on its way.
            const instance = leantime.selectController.get(select);
            let old = 'never shown';
            instance.render.content.search.input.value = 'plan';
            config.events.search('plan').then((options) => { old = values(options); });
            const again = leantime.selectController.narrow(select, 'projectId', 14);
            answers[4]('77'); answers[5]('5,20');
            await again;
            answers[6]('21');
            seen.searchedAgain = values(await instance.shown); seen.old = old; seen.listAfterSearch = values(data);
            seen.first = first; seen.asked = asked;
            process.stdout.write(JSON.stringify(seen));
        })();
        JS;

    public function test_a_long_list_searches_on_the_server(): void
    {
        if (trim((string) shell_exec('command -v node')) === '') {
            $this->markTestSkipped('Node is not installed.');
        }

        $file = realpath(__DIR__.'/../../../public/assets/js/app/core/selects.js');
        $output = (string) shell_exec('node -e '.escapeshellarg(self::SHIM).' '.escapeshellarg($file).' 2>&1');

        $this->assertSame([
            'search' => true,
            'empty' => ['', '5', '6'],
            'second' => ['8', '9'],
            'foundIds' => ['known6', 'new'],
            'narrowed' => ['', '5', '12'],
            'pickedIsShown' => true,
            'searchedAgain' => ['21'],
            'old' => 'never shown',
            'listAfterSearch' => ['', '5', '20'],
            'first' => 'never shown',
            'asked' => [
                '/hx/list?without=1&term=re', '/hx/list?without=1&term=report', '/hx/list?without=1&term=other', '/hx/list?without=1&projectId=13&term=',
                '/hx/list?without=1&projectId=13&term=plan', '/hx/list?without=1&projectId=14&term=', '/hx/list?without=1&projectId=14&term=plan',
            ],
        ], json_decode($output, true), $output);
    }
}

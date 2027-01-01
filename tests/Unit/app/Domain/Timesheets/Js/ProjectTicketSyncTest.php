<?php

namespace Unit\app\Domain\Timesheets\Js;

use Unit\TestCase;

/**
 * My Timesheets keeps its project and to-do lists in step, and Edit Time the client too. Runs the real
 * controller in Node with plain stand-ins for the selects. Skipped when Node isn't installed.
 */
final class ProjectTicketSyncTest extends TestCase
{
    private const SHIM = <<<'JS'
        const option = (value, attributes = {}) => ({ value, text: 'To-do ' + value, style: {}, getAttribute: (name) => attributes[name] ?? null });
        const select = (options, value, attributes = {}) => {
            const handlers = [];
            return {
                options, value, addEventListener: (event, run) => handlers.push(run), change: () => handlers.forEach((run) => run()),
                get selectedIndex() { return options.findIndex((o) => o.value === this.value); },
                hasAttribute: (name) => name in attributes, getAttribute: (name) => attributes[name] ?? null,
                shown: () => options.filter((o) => o.value !== '' && o.style.display !== 'none').map((o) => o.value).join(),
            };
        };
        const loaded = [];
        let focused = 0;
        global.document = { addEventListener: () => {} };
        global.leantime = { selectController: {
            setValue: (target, value) => { target.value = value; target.change(); },
            narrow: (target, name, value) => loaded.push(name + '=' + value),
        } };
        require(process.argv[1]);

        const [withClient, long, steps] = JSON.parse(process.argv[2]);
        // Client 1 has projects 10 and 11, client 2 has project 20.
        const clients = withClient ? select([option('all'), option('1'), option('2')], '1') : null;
        const projects = select([option(''), option('10', { 'data-client-id': '1' }), option('11', { 'data-client-id': '1' }), option('20', { 'data-client-id': '2' })], '10');
        const tickets = select([option(''), option('100', { 'data-value': '10' }), option('110', { 'data-value': '11' }), option('200', { 'data-value': '20' })], '100',
            Object.assign({ 'data-placeholder': 'Choose to-do' }, long ? { 'data-lt-search-url': '/hx/list' } : {}));
        const lists = { clients, projects, tickets };

        // The Edit Time window around them.
        const card = { open: false, querySelector: () => ({ focus: () => { focused++; } }) }, name = { textContent: 'To-do 100' }, missing = { hidden: true };
        let submit = null;
        const form = {
            addEventListener: (event, run) => { submit = run; },
            querySelector: (selector) => ({ '[name="tickets"]': tickets, '[name="projects"]': projects, '[name="clients"]': clients, '.lt-time-todo details': card, '.lt-time-todo-name': name, '.lt-time-todo-missing': missing })[selector],
        };
        withClient ? leantime.timesheetsController.initEditTimeForm(form) : leantime.timesheetsController.initProjectTicketSync(projects, tickets);

        const state = () => [clients ? clients.value : '-', projects.value, tickets.value, projects.shown(), tickets.shown()].join(' | ');
        const seen = [state()];
        let saved = 0;
        for (const [list, value] of steps) {
            if (list === 'save') {
                let stopped = false;
                submit({ preventDefault: () => { stopped = true; }, stopImmediatePropagation: () => {} });
                seen.push((stopped ? 'asks' : 'saves') + ' | ' + name.textContent + ' | ' + (card.open ? 'open' : 'closed') + ' | ' + (missing.hidden ? '' : 'message'));
                continue;
            }
            lists[list].value = value;
            lists[list].change();
            seen.push(state());
        }
        process.stdout.write(JSON.stringify({ seen, loaded, focused }));
        JS;

    /**
     * @param  array<int, array<int, string>>  $steps
     * @return array{seen: string[], loaded: string[], focused: int}
     */
    private function play(bool $withClient, bool $long, array $steps): array
    {
        if (trim((string) shell_exec('command -v node')) === '') {
            $this->markTestSkipped('Node is not installed.');
        }

        $controller = realpath(__DIR__.'/../../../../../../app/Domain/Timesheets/Js/timesheetsController.js');
        $output = (string) shell_exec('node -e '.escapeshellarg(self::SHIM).' '.escapeshellarg((string) $controller).' '.escapeshellarg((string) json_encode([$withClient, $long, $steps])).' 2>&1');
        $result = json_decode($output, true);
        $this->assertIsArray($result, $output);

        return $result;
    }

    /** My Timesheets has no client list: every project stays in its list. */
    public function test_without_a_client_list_a_project_narrows_the_to_dos(): void
    {
        $result = $this->play(withClient: false, long: true, steps: [['projects', '20'], ['tickets', '200'], ['projects', ''], ['tickets', '110']]);

        $this->assertSame([
            '- | 10 | 100 | 10,11,20 | 100,110,200',
            '- | 20 |  | 10,11,20 | 200',
            '- | 20 | 200 | 10,11,20 | 200',
            '- |  |  | 10,11,20 | 100,110,200',
            '- | 11 | 110 | 10,11,20 | 110',
        ], $result['seen']);
        $this->assertSame(['projectId=20', 'projectId=0', 'projectId=11'], $result['loaded']);
    }

    /**
     * @param  array<int, array<int, string>>  $steps
     * @param  string[]  $expected
     *
     * @dataProvider editTimeSteps
     */
    public function test_edit_time_keeps_client_project_and_to_do_together(array $steps, array $expected): void
    {
        $seen = $this->play(withClient: true, long: false, steps: $steps)['seen'];

        $this->assertSame('1 | 10 | 100 | 10,11 | 100', $seen[0], 'only the projects of the client and the to-dos of the project');
        $this->assertSame($expected, array_slice($seen, 1));
    }

    /** @return array<string, array{0: array<int, array<int, string>>, 1: string[]}> */
    public static function editTimeSteps(): array
    {
        return [
            'another client clears both, and is not saved without a to-do' => [
                [['clients', '2'], ['save', ''], ['tickets', '200'], ['save', '']],
                ['2 |  |  | 20 | 200', 'asks | Choose to-do | open | message', '2 | 20 | 200 | 20 | 200', 'saves | To-do 200 | closed | '],
            ],
            'another project clears the to-do' => [
                [['projects', '11'], ['save', '']],
                ['1 | 11 |  | 10,11 | 110', 'asks | Choose to-do | open | message'],
            ],
            'the same project or client again changes nothing' => [
                [['projects', '10'], ['clients', '1'], ['save', '']],
                ['1 | 10 | 100 | 10,11 | 100', '1 | 10 | 100 | 10,11 | 100', 'saves | To-do 100 | closed | '],
            ],
            'all clients, then a project selects its client' => [
                [['clients', 'all'], ['projects', '20']],
                ['all |  |  | 10,11,20 | 100,110,200', '2 | 20 |  | 20 | 200'],
            ],
            'all clients, then a to-do selects both' => [
                [['clients', 'all'], ['tickets', '110']],
                ['all |  |  | 10,11,20 | 100,110,200', '1 | 11 | 110 | 10,11 | 110'],
            ],
        ];
    }

    public function test_a_long_list_loads_the_to_dos_of_the_client_or_project(): void
    {
        $loaded = $this->play(withClient: true, long: true, steps: [['clients', '2'], ['projects', '20']])['loaded'];

        $this->assertSame(['clientId=2', 'projectId=0', 'clientId=2', 'projectId=20'], array_slice($loaded, -4));
    }

    /** A long list fires `change` once more when its options arrive. */
    public function test_the_cursor_only_moves_for_another_to_do(): void
    {
        $steps = [['clients', 'all'], ['tickets', '110'], ['tickets', '110']];
        $this->assertSame(1, $this->play(withClient: true, long: true, steps: $steps)['focused']);

        $this->assertSame(2, $this->play(withClient: true, long: true, steps: [...$steps, ['projects', '10'], ['tickets', '110']])['focused']);
    }
}

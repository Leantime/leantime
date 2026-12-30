<?php

namespace Unit\app\Domain\Tickets\Js;

use Unit\TestCase;

/**
 * The To-Do table sorts and exports the due date from its cell (data-order, data-export),
 * not from the field. After a date is picked and saved, the cell has to carry the new date
 * and the table has to read the cell again; otherwise sorting and export keep the old date.
 *
 * Runs the real controller in Node with stubs that record what it does. Skipped when Node
 * (or the luxon package the app ships) isn't installed.
 */
final class DueDateTableCellTest extends TestCase
{
    private const SHIM = <<<'JS'
        const calls = [];
        const hooks = {};
        global.document = { addEventListener: () => {} };
        global.window = global;
        global.luxon = require(process.argv[2]);
        const scenario = JSON.parse(process.argv[3]);
        global.leantime = {
            i18n: { __: (key) => (key === 'usersettings.timezone' ? scenario.timezone : key) },
            dateHelper: { getFormatFromSettings: () => 'mm/dd/yy' },
            dateController: { initDatePicker: (selector, callback) => { hooks.picker = callback; } },
            ticketsRepository: { updateDueDates: (id, date, success) => { calls.push(['rpc', id, date]); success(); } },
        };
        const cell = {
            attributes: { 'data-order': '2026-12-22 07:59:59', 'data-export': '12/21/2026' },
            hasAttribute(name) { return name in this.attributes; },
            setAttribute(name, value) { this.attributes[name] = value; },
        };
        const table = { isTable: true };
        global.jQuery = function (target) {
            if (target === '.date-picker-form-control .reset-button') {
                return { off: function () { return this; }, on: () => {} };
            }
            if (target === cell) {
                return { closest: () => table };
            }
            return { attr: (name) => target.attributes[name] };
        };
        global.jQuery.growl = () => {};
        global.jQuery.datepicker = { formatDate: () => '12/29/2026' };
        global.jQuery.fn = { dataTable: { isDataTable: (candidate) => candidate === table } };
        table.DataTable = () => ({
            cell: (target) => ({
                invalidate: (source) => {
                    calls.push(['invalidate', target === cell, source]);
                    return { draw: (reset) => calls.push(['draw', reset]) };
                },
            }),
        });
        require(process.argv[1]);
        leantime.ticketsController.initDueDateTimePickers();

        const input = {
            attributes: { 'data-id': '121' },
            hasAttribute: (name) => name in input.attributes,
            closest: (selector) => (scenario.inTable && selector === 'td' ? cell : null),
        };
        hooks.picker.call(input, '12/29/2026', { currentDay: 29, currentMonth: 11, currentYear: 2026 });
        process.stdout.write(JSON.stringify({ calls, cell: cell.attributes }));
        JS;

    /**
     * @return array{calls: array<int, array<int, mixed>>, cell: array<string, string>}
     */
    private function pick(bool $inTable, string $timezone): array
    {
        if (trim((string) shell_exec('command -v node')) === '') {
            $this->markTestSkipped('Node is not installed.');
        }

        $luxon = realpath(__DIR__.'/../../../../../../node_modules/luxon/build/cjs-browser/luxon.js');
        if ($luxon === false) {
            $this->markTestSkipped('The luxon package is not installed.');
        }

        $controller = realpath(__DIR__.'/../../../../../../app/Domain/Tickets/Js/ticketsController.js');
        $scenario = json_encode(['inTable' => $inTable, 'timezone' => $timezone]);
        $command = 'node -e '.escapeshellarg(self::SHIM).' '.escapeshellarg($controller).' '.escapeshellarg($luxon).' '.escapeshellarg($scenario);

        $output = (string) shell_exec($command.' 2>&1');
        $result = json_decode($output, true);
        $this->assertIsArray($result, $output);

        return $result;
    }

    public function test_a_picked_date_updates_the_cell_the_table_sorts_and_exports_from(): void
    {
        $result = $this->pick(true, 'America/Los_Angeles');

        // Dec 29 in Los Angeles is stored as the end of that day in UTC.
        $this->assertSame(['data-order' => '2026-12-30 07:59:59', 'data-export' => '12/29/2026'], $result['cell']);
        $this->assertSame([['rpc', '121', '12/29/2026'], ['invalidate', true, 'dom'], ['draw', false]], $result['calls']);
    }

    public function test_the_sort_value_follows_the_persons_timezone(): void
    {
        $this->assertSame('2026-12-29 14:59:59', $this->pick(true, 'Asia/Tokyo')['cell']['data-order']);
        $this->assertSame('2026-12-29 23:59:59', $this->pick(true, 'UTC')['cell']['data-order']);
    }

    public function test_a_field_outside_the_table_only_saves(): void
    {
        $result = $this->pick(false, 'UTC');

        $this->assertSame([['rpc', '121', '12/29/2026']], $result['calls']);
        $this->assertSame(['data-order' => '2026-12-22 07:59:59', 'data-export' => '12/21/2026'], $result['cell']);
    }
}

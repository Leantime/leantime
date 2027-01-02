<?php

namespace Unit\public;

use Codeception\Test\Unit;

/**
 * core/datePickers.js, a from/to pair of forms.date-picker: the end date can't be picked before the
 * start date, and showing the fields leaves their values alone. Setting a limit on a jQuery UI picker
 * rewrites its field, so a range may not do that before someone picks a date.
 *
 * Runs the real script in Node with a picker stub. Skipped when Node isn't installed.
 */
final class DatePickerRangeTest extends Unit
{
    private const SHIM = <<<'JS'
        const calls = [];
        const configs = {};
        const changed = {};
        global.window = global;
        global.document = { addEventListener: () => {} };
        global.htmx = { onLoad: () => {} };
        global.leantime = { i18n: { __: (key) => (key === 'language.monthNames' ? 'Январь,Февраль' : '') }, dateHelper: { getFormatFromSettings: () => 'yy-mm-dd' } };
        global.jQuery = (field) => ({
            0: field,
            attr: (name) => (name === 'readonly' ? field.readonly : undefined),
            datepicker: function (...call) {
                if (typeof call[0] === 'object') { configs[field.role] = call[0]; } else { calls.push([field.role, ...call]); }
                return this;
            },
            val: function (value) { if (value === undefined) { return field.value; } field.value = value; return this; },
            on: function (event, handler) { changed[field.role] = handler; return this; },
        });
        global.jQuery.datepicker = {
            setDefaults: () => {},
            parseDate: (format, text, names) => {
                if (text === '') { return null; }
                // As jQuery UI does: only the month names it is given.
                if (text === '20 Январь 2027' && names && names.monthNames[0] === 'Январь') { return '2027-01-20'; }
                if (!/^\d{4}-\d\d-\d\d$/.test(text)) { throw 'Not a date'; }
                return text;
            },
        };
        console.log = () => {};
        require(process.argv[1]);

        const [from, to] = JSON.parse(process.argv[2]).map((field, index) => ({
            ...field,
            role: ['from', 'to'][index],
            defaultValue: field.value,
            getAttribute(name) { return { 'data-lt-date-range': 'event', 'data-lt-date-role': this.role, 'data-lt-date': field.day || null }[name]; },
        }));
        leantime.dateController.initComponents({ querySelectorAll: () => [from, to] });
        const [picked, day] = JSON.parse(process.argv[3]);
        if (picked) {
            const input = { from, to }[picked];
            input.value = day;
            changed[picked].call(input);
        }
        process.stdout.write(JSON.stringify({ calls, values: [from.value, to.value], opened: configs.to.beforeShow(to) }));
        JS;

    /**
     * @param  array<int, array<string, mixed>>  $fields  the from and the to field; `day` is its data-lt-date
     * @param  array{0?: string, 1?: string}  $picked  the field someone picks a day in ('from' or 'to'), and the day
     * @return array{calls: array<int, mixed>, values: array<int, string>, opened: mixed} the options set on the pickers, what the fields say, and what opening the end date's calendar sets
     */
    private function range(array $fields, array $picked = []): array
    {
        if (trim((string) shell_exec('command -v node')) === '') {
            $this->markTestSkipped('Node is not installed.');
        }

        $arguments = [dirname(__DIR__, 3).'/public/assets/js/app/core/datePickers.js', json_encode($fields), json_encode($picked)];
        $output = (string) shell_exec('node -e '.escapeshellarg(self::SHIM).' '.implode(' ', array_map('escapeshellarg', $arguments)).' 2>&1');
        $result = json_decode($output, true);
        $this->assertIsArray($result, $output);

        return $result;
    }

    public function test_the_end_date_starts_at_the_start_date_in_the_field(): void
    {
        $fields = [['value' => '2026-12-07'], ['value' => '2026-12-09']];

        $this->assertSame('2026-12-07', $this->range($fields)['opened']['minDate']);
        $this->assertSame('2026-12-08', $this->range($fields, ['from', '2026-12-08'])['opened']['minDate']);
    }

    public function test_showing_the_fields_sets_nothing_on_their_pickers(): void
    {
        $this->assertSame([], $this->range([['value' => '2026-12-07'], ['value' => 'sometime']])['calls']);
    }

    public function test_a_start_that_is_not_a_date_sets_no_limit(): void
    {
        $this->assertNull($this->range([['value' => 'soon'], ['value' => '']])['opened']['minDate']);
    }

    public function test_a_readonly_end_date_does_not_open(): void
    {
        $this->assertFalse($this->range([['value' => '2026-12-07'], ['value' => '', 'readonly' => true]])['opened']);
    }

    /**
     * Setting minDate or maxDate on a jQuery UI picker empties a field it can't read, and the date
     * was gone after saving (a milestone in Russian: the page prints "16 января 2027").
     */
    public function test_picking_one_date_leaves_the_other_when_the_picker_cannot_read_it(): void
    {
        $fields = [['value' => '16 декабря 2026'], ['value' => '16 января 2027']];

        $start = $this->range($fields, ['from', '2026-12-20']);
        $this->assertSame(['2026-12-20', '16 января 2027'], $start['values']);
        $this->assertSame([], $start['calls']);

        $end = $this->range($fields, ['to', '2027-01-20']);
        $this->assertSame(['16 декабря 2026', '2027-01-20'], $end['values']);
        $this->assertSame([], $end['calls']);
    }

    public function test_the_other_date_moves_along_when_the_order_would_be_wrong(): void
    {
        $fields = [
            ['value' => '16 декабря 2026', 'day' => '2026-12-16'],
            ['value' => '16 января 2027', 'day' => '2027-01-16'],
        ];

        $this->assertSame(['20 Январь 2027', '20 Январь 2027'], $this->range($fields, ['from', '20 Январь 2027'])['values']);
        $this->assertSame(['2026-12-10', '2026-12-10'], $this->range($fields, ['to', '2026-12-10'])['values']);
        $this->assertSame(['2027-01-20', '2027-01-20'], $this->range([$fields[0], ['value' => '']], ['from', '2027-01-20'])['values']);
    }

    public function test_the_calendar_opens_on_the_printed_day(): void
    {
        $fields = [['value' => '16 декабря 2026', 'day' => '2026-12-16'], ['value' => '16 января 2027', 'day' => '2027-01-16']];

        $this->assertSame(['defaultDate' => '2027-01-16', 'minDate' => '2026-12-16'], $this->range($fields)['opened']);
    }
}

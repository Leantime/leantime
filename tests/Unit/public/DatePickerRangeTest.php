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
class DatePickerRangeTest extends Unit
{
    private const SHIM = <<<'JS'
        const calls = [];
        const configs = {};
        global.window = global;
        global.document = { addEventListener: () => {} };
        global.htmx = { onLoad: () => {} };
        global.leantime = { i18n: { __: () => '' }, dateHelper: { getFormatFromSettings: () => 'yy-mm-dd' } };
        global.jQuery = (field) => ({
            0: field,
            attr: (name) => (name === 'readonly' ? field.readonly : undefined),
            datepicker: function (...call) {
                if (typeof call[0] === 'object') { configs[field.role] = call[0]; } else { calls.push([field.role, ...call]); }
                return this;
            },
            on: function () { return this; },
        });
        global.jQuery.datepicker = {
            setDefaults: () => {},
            parseDate: (format, text) => { if (!/^\d{4}-\d\d-\d\d$/.test(text)) { throw 'Not a date'; } return text; },
        };
        console.log = () => {};
        require(process.argv[1]);

        const [from, to] = JSON.parse(process.argv[2]).map((field, index) => ({
            ...field,
            role: ['from', 'to'][index],
            getAttribute(name) { return name === 'data-lt-date-range' ? 'event' : this.role; },
        }));
        leantime.dateController.initComponents({ querySelectorAll: () => [from, to] });
        if (process.argv[3]) { from.value = process.argv[3]; }
        process.stdout.write(JSON.stringify({ calls, opened: configs.to.beforeShow(to) }));
        JS;

    /**
     * @param  array<int, array<string, mixed>>  $fields  the from and the to field
     * @return array{calls: array<int, mixed>, opened: mixed} picker calls on render, and what opening the end date's calendar sets
     */
    private function openEndDate(array $fields, string $startChangedTo = ''): array
    {
        if (trim((string) shell_exec('command -v node')) === '') {
            $this->markTestSkipped('Node is not installed.');
        }

        $arguments = [dirname(__DIR__, 3).'/public/assets/js/app/core/datePickers.js', json_encode($fields), $startChangedTo];
        $output = (string) shell_exec('node -e '.escapeshellarg(self::SHIM).' '.implode(' ', array_map('escapeshellarg', $arguments)).' 2>&1');
        $result = json_decode($output, true);
        $this->assertIsArray($result, $output);

        return $result;
    }

    public function test_the_end_date_starts_at_the_start_date_in_the_field(): void
    {
        $fields = [['value' => '2026-12-07'], ['value' => '2026-12-09']];

        $this->assertSame(['minDate' => '2026-12-07'], $this->openEndDate($fields)['opened']);
        $this->assertSame(['minDate' => '2026-12-20'], $this->openEndDate($fields, '2026-12-20')['opened']);
    }

    public function test_showing_the_fields_sets_nothing_on_their_pickers(): void
    {
        $this->assertSame([], $this->openEndDate([['value' => '2026-12-07'], ['value' => 'sometime']])['calls']);
    }

    public function test_a_start_that_is_not_a_date_sets_no_limit(): void
    {
        $this->assertSame(['minDate' => null], $this->openEndDate([['value' => 'soon'], ['value' => '']])['opened']);
    }

    public function test_a_readonly_end_date_does_not_open(): void
    {
        $this->assertFalse($this->openEndDate([['value' => '2026-12-07'], ['value' => '', 'readonly' => true]])['opened']);
    }
}

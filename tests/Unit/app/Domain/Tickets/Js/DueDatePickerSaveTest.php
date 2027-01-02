<?php

namespace Unit\app\Domain\Tickets\Js;

use Unit\TestCase;

/**
 * ticketsController.initDueDateTimePickers() wires every inline due-date field. A field that
 * saves itself through htmx (hx-post: the My To-Dos widget) must be saved by that one request,
 * whether the date is picked in the calendar or cleared with the reset button, so the widget
 * can move the to-do to its new group. Other fields (table, board cards) keep saving over
 * JSON-RPC.
 *
 * Runs the real controller in Node with stubs that record what it does. Skipped when Node
 * isn't installed.
 */
final class DueDatePickerSaveTest extends TestCase
{
    private const SHIM = <<<'JS'
        const calls = [];
        const hooks = {};
        global.document = { addEventListener: () => {} };
        global.window = global;
        global.leantime = {
            i18n: { __: (key) => key },
            dateHelper: { getFormatFromSettings: () => 'mm/dd/yy' },
            dateController: { initDatePicker: (selector, callback) => { hooks.picker = callback; } },
            ticketsRepository: { updateDueDates: (id, date) => calls.push(['rpc', id, date]) },
        };
        global.jQuery = function (target) {
            if (target === '.date-picker-form-control .reset-button') {
                return { off: function () { return this; }, on: (event, handler) => { hooks.reset = handler; } };
            }
            if (typeof target === 'string') {
                return { val: (value) => calls.push(['val', target, value]) };
            }
            return { attr: (name) => target.attributes[name] };
        };
        global.jQuery.growl = () => {};
        global.jQuery.datepicker = { formatDate: () => '12/28/2026' };
        require(process.argv[1]);
        leantime.ticketsController.initDueDateTimePickers();

        const scenario = JSON.parse(process.argv[2]);
        const element = {
            attributes: scenario.attributes,
            hasAttribute: (name) => name in scenario.attributes,
            dispatchEvent: (event) => calls.push(['event', event.type, event.bubbles]),
        };
        if (scenario.action === 'pick') {
            hooks.picker.call(element, '12/28/2026', { currentDay: 28, currentMonth: 11, currentYear: 2026 });
        } else {
            hooks.reset.call(element);
        }
        process.stdout.write(JSON.stringify(calls));
        JS;

    /**
     * @param  array<string, string>  $attributes
     * @return array<int, array<int, mixed>>
     */
    private function runScenario(string $action, array $attributes): array
    {
        if (trim((string) shell_exec('command -v node')) === '') {
            $this->markTestSkipped('Node is not installed.');
        }

        $controller = realpath(__DIR__.'/../../../../../../app/Domain/Tickets/Js/ticketsController.js');
        $scenario = json_encode(['action' => $action, 'attributes' => (object) $attributes]);
        $command = 'node -e '.escapeshellarg(self::SHIM).' '.escapeshellarg($controller).' '.escapeshellarg($scenario);

        $output = (string) shell_exec($command.' 2>&1');
        $calls = json_decode($output, true);
        $this->assertIsArray($calls, $output);

        return $calls;
    }

    public function test_a_date_picked_in_a_self_saving_field_is_saved_by_its_own_request(): void
    {
        $calls = $this->runScenario('pick', ['data-id' => '125', 'hx-post' => '/widgets/myToDos/updateDueDate']);

        $this->assertSame([['event', 'change', true]], $calls);
    }

    public function test_a_date_picked_in_a_table_or_card_field_is_saved_over_json_rpc(): void
    {
        $calls = $this->runScenario('pick', ['data-id' => '121']);

        $this->assertSame([['rpc', '121', '12/28/2026']], $calls);
    }

    public function test_the_widget_reset_button_clears_the_field_without_a_second_save(): void
    {
        $calls = $this->runScenario('reset', ['data-id' => '125', 'hx-post' => '/widgets/myToDos/updateDueDate']);

        $this->assertSame([['val', '#due-date-picker-125', 'text.anytime']], $calls);
    }

    public function test_a_reset_button_without_its_own_request_still_clears_the_date(): void
    {
        $calls = $this->runScenario('reset', ['data-id' => '125']);

        $this->assertSame([['val', '#due-date-picker-125', 'text.anytime'], ['rpc', '125', null]], $calls);
    }
}

<?php

namespace Unit\public;

use Codeception\Test\Unit;

/**
 * core/nestedSortable.js: a to-do dragged from My To-Dos onto a calendar is planned there, not sorted.
 * The list has to let go of it over every calendar that takes to-dos; otherwise the drop also saves
 * the list, with the to-do in whatever group or under whatever to-do the pointer passed last.
 *
 * Runs the real script in Node with stubs. Skipped when Node isn't installed.
 */
final class TodoListCalendarDragTest extends Unit
{
    private const SHIM = <<<'JS'
        // The dashboard's calendar and the side panel's, next to each other.
        const calendars = {
            '.minCalendarWrapper': { left: 700, top: 300, right: 1000, bottom: 800 },
            '.lt-sideapp-calendar': { left: 1100, top: 100, right: 1400, bottom: 800 },
        };
        let list = null;
        let cancelled = 0;
        const $ = (selector) => {
            const found = typeof selector === 'string'
                ? selector.split(', ').filter((part) => calendars[part]).map((part) => ({ getBoundingClientRect: () => calendars[part] }))
                : [];
            return Object.assign(found, {
                toArray: () => found,
                removeClass: () => $(''),
                addClass: () => $(''),
                sortable: (command) => { cancelled += command === 'cancel' ? 1 : 0; },
            });
        };
        $.fn = {};
        global.window = global;
        global.jQuery = $;
        require(process.argv[1]);
        $.fn.nestedSortable.call({ addClass: () => {}, sortable: (options) => { list = options; } });

        const letsGo = (clientX, clientY) => {
            cancelled = 0;
            try {
                // Off the calendars the list goes on sorting, with the placeholder this stub lacks.
                return list.sort.call({}, { clientX, clientY }, {}) === false && cancelled === 1;
            } catch (error) {
                return false;
            }
        };
        process.stdout.write(JSON.stringify({
            dashboardCalendar: letsGo(850, 500),
            sidePanelCalendar: letsGo(1250, 500),
            list: letsGo(300, 500),
        }));
        JS;

    public function test_the_list_lets_go_of_a_todo_over_every_calendar(): void
    {
        if (trim((string) shell_exec('command -v node')) === '') {
            $this->markTestSkipped('Node is not installed.');
        }

        $script = dirname(__DIR__, 3).'/public/assets/js/app/core/nestedSortable.js';
        $output = (string) shell_exec('node -e '.escapeshellarg(self::SHIM).' '.escapeshellarg($script).' 2>&1');

        $this->assertSame(
            ['dashboardCalendar' => true, 'sidePanelCalendar' => true, 'list' => false],
            json_decode($output, true),
            $output
        );
    }
}

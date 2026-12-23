<?php

namespace Unit\public;

use Unit\TestCase;

/**
 * Moving a bar on the timeline (frappe-gantt.js) must shift its start and end by the same
 * amount. The end used to be worked out from the bar width, which drops part of an hour, and
 * then lost one more second, so every move shortened the milestone.
 *
 * Runs the real library in Node with a minimal SVG stub, moves the bar the way the drag
 * handler does and returns the dates sent with the date_change event.
 * Skipped when Node isn't installed.
 */
final class FrappeGanttLibraryTest extends TestCase
{
    private const SHIM = <<<'JS'
        class Element {
            constructor() { this.attributes = {}; this.classList = { add() {}, remove() {}, contains: () => false }; }
            setAttribute(name, value) { this.attributes[name] = String(value); }
            getAttribute(name) { return name in this.attributes ? this.attributes[name] : null; }
            appendChild(child) { return child; }
            querySelector() { return null; }
            addEventListener() {}
            getBBox() { return { width: 10, height: 10 }; }
        }
        global.SVGElement = Element;
        global.document = { createElementNS: () => new Element(), querySelector: () => null, addEventListener() {} };
        global.requestAnimationFrame = () => 0;
        const Gantt = new Function(require('fs').readFileSync(process.argv[1], 'utf8') + '\nreturn Gantt;')();
        const input = JSON.parse(process.argv[2]);
        const gantt = Object.create(Gantt.prototype);
        gantt.setup_options({ view_mode: input.viewMode });
        gantt.setup_tasks([{ id: '1', name: 'Milestone', start: input.start, end: input.end, progress: 0 }]);
        gantt.update_view_scale(input.viewMode);
        gantt.setup_dates();
        gantt.layers = { bar: new Element(), progress: new Element() };
        gantt.make_bars();
        let sent = null;
        gantt.trigger_event = (event, args) => { if (event === 'date_change') sent = { start: args[1], end: args[2] }; };
        const bar = gantt.bars[0];
        // What the drag handler does: remember the bar, move it by whole days, then save.
        bar.$bar.ox = bar.$bar.getX();
        bar.$bar.owidth = bar.$bar.getWidth();
        bar.$bar.finaldx = (gantt.options.column_width / gantt.options.step) * 24 * input.days;
        bar.$bar.setAttribute('x', bar.$bar.ox + bar.$bar.finaldx);
        bar.date_changed();
        process.stdout.write(JSON.stringify(sent));
        JS;

    private function move(string $start, string $end, string $viewMode, int $days): array
    {
        if (trim((string) shell_exec('command -v node')) === '') {
            $this->markTestSkipped('Node is not installed.');
        }

        $library = realpath(__DIR__.'/../../../public/assets/js/libs/simpleGantt/frappe-gantt.js');
        $input = json_encode(['start' => $start, 'end' => $end, 'viewMode' => $viewMode, 'days' => $days]);
        $command = 'TZ=UTC node -e '.escapeshellarg(self::SHIM).' '.escapeshellarg($library).' '.escapeshellarg($input);

        $output = (string) shell_exec($command.' 2>&1');
        $sent = json_decode($output, true);
        $this->assertIsArray($sent, $output);

        return $sent;
    }

    public static function viewModes(): array
    {
        return [['Day'], ['Week'], ['Month']];
    }

    /**
     * @dataProvider viewModes
     */
    public function test_moving_a_bar_keeps_its_end_time(string $viewMode): void
    {
        $sent = $this->move('2027-02-01 00:00:00', '2027-02-28 23:59:00', $viewMode, 1);

        $this->assertSame(['start' => '2027-02-02 00:00:00', 'end' => '2027-03-01 23:59:00'], $sent);
    }

    public function test_moving_a_bar_keeps_its_length_over_many_days(): void
    {
        $sent = $this->move('2027-02-01 00:00:00', '2027-02-28 23:59:59', 'Day', 16);

        $this->assertSame(['start' => '2027-02-17 00:00:00', 'end' => '2027-03-16 23:59:59'], $sent);
    }

    public function test_a_date_only_end_is_still_sent_as_the_end_of_that_day(): void
    {
        $sent = $this->move('2027-02-01 00:00:00', '2027-02-28 00:00:00', 'Day', 1);

        $this->assertSame(['start' => '2027-02-02 00:00:00', 'end' => '2027-03-01 23:59:59'], $sent);
    }
}

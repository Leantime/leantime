<?php

namespace Unit\app\Domain\Tickets\Js;

use Unit\TestCase;

/**
 * ticketsController.initTimeSheetChart() draws the logged-hours chart in the to-do dialog. The
 * dialog can be closed before its scripts run; then there is no canvas and nothing to draw.
 *
 * Runs the real controller in Node with stubs that record what it does. Skipped when Node isn't
 * installed.
 */
final class TimeSheetChartTest extends TestCase
{
    private const SHIM = <<<'JS'
        const drawn = [];
        const canvas = process.argv[2] === 'open' ? { getContext: (type) => type } : null;
        global.document = { addEventListener: () => {}, getElementById: (id) => id === 'canvas' ? canvas : null };
        global.window = global;
        global.leantime = {
            i18n: { __: (key) => key },
            dashboardController: { chartColors: { red: 'rgb(187, 27, 37)', blue: 'rgb(27, 117, 187)' } },
        };
        global.Chart = class { constructor(context, config) { drawn.push([context, config.data.labels]); } };
        require(process.argv[1]);
        leantime.ticketsController.initTimeSheetChart(['2026-12-22'], [2], [4], 'canvas');
        process.stdout.write(JSON.stringify(drawn));
        JS;

    private function drawChart(string $dialog): array
    {
        if (trim((string) shell_exec('command -v node')) === '') {
            $this->markTestSkipped('Node is not installed.');
        }

        $controller = realpath(__DIR__.'/../../../../../../app/Domain/Tickets/Js/ticketsController.js');
        $command = 'node -e '.escapeshellarg(self::SHIM).' '.escapeshellarg($controller).' '.escapeshellarg($dialog);

        $output = (string) shell_exec($command.' 2>&1');
        $drawn = json_decode($output, true);
        $this->assertIsArray($drawn, $output);

        return $drawn;
    }

    public function test_the_chart_is_drawn_in_an_open_dialog(): void
    {
        $this->assertSame([['2d', ['2026-12-22']]], $this->drawChart('open'));
    }

    public function test_nothing_is_drawn_when_the_dialog_is_already_closed(): void
    {
        $this->assertSame([], $this->drawChart('closed'));
    }
}

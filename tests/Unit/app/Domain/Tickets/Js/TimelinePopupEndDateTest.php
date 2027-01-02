<?php

namespace Unit\app\Domain\Tickets\Js;

use Unit\TestCase;

/**
 * The timeline's popup says when a milestone is expected to finish. The chart keeps the end of a bar as
 * midnight after its last day, so the popup has to name the day before that.
 *
 * Runs the real controller in Node with a stand-in chart. Skipped when Node isn't installed.
 */
final class TimelinePopupEndDateTest extends TestCase
{
    private const SHIM = <<<'JS'
        let options;
        global.document = { addEventListener: () => {} };
        global.window = global;
        global.leantime = {
            appUrl: '',
            i18n: { __: (key) => key },
            dateHelper: { getFormatFromSettings: () => '' },
        };
        global.jQuery = () => ({ ready: (callback) => callback(), on: () => {} });
        global.jQuery.datepicker = {
            formatDate: (format, day) => [day.getFullYear(), day.getMonth() + 1, day.getDate()].join('-'),
        };
        global.Gantt = function (selector, tasks, chartOptions) { options = chartOptions; };
        require(process.argv[1]);
        leantime.ticketsController.initGanttChart([], 'Month', process.argv[2] === 'readonly');
        const popup = (end) => options.custom_popup_html({ id: 1, type: 'milestone', name: 'Tutors', progress: 0, _end: end })
            .match(/<strong>(.*?)<\/strong>/)[1];
        process.stdout.write(JSON.stringify([
            popup(new Date(2027, 0, 9, 0, 0, 0)),
            popup(new Date(2027, 0, 8, 17, 30, 0)),
        ]));
        JS;

    /** @return array<string, array{string}> */
    public static function charts(): array
    {
        return ['chart you can edit' => ['edit'], 'chart to look at' => ['readonly']];
    }

    /**
     * @dataProvider charts
     */
    public function test_the_popup_names_the_last_day(string $mode): void
    {
        if (trim((string) shell_exec('command -v node')) === '') {
            $this->markTestSkipped('Node is not installed.');
        }

        $controller = realpath(__DIR__.'/../../../../../../app/Domain/Tickets/Js/ticketsController.js');
        $output = shell_exec('node -e '.escapeshellarg(self::SHIM).' '.escapeshellarg($controller).' '.escapeshellarg($mode).' 2>&1');

        $this->assertSame(['2027-1-8', '2027-1-8'], json_decode((string) $output, true), (string) $output);
    }
}

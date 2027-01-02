<?php

namespace Unit\app\Domain\Timesheets\Controllers;

use Carbon\CarbonInterface;
use Leantime\Core\UI\Template;
use Leantime\Domain\Timesheets\Controllers\ShowMyList;
use Leantime\Domain\Timesheets\Services\Timesheets;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

final class ShowMyListRangeTest extends TestCase
{
    protected function tearDown(): void
    {
        $_POST = [];
        parent::tearDown();
    }

    public function test_the_last_chosen_day_counts_whole(): void
    {
        session([
            'userdata.id' => 5,
            'usersettings.timezone' => 'America/Los_Angeles',
            'usersettings.language' => 'en-US',
            'usersettings.date_format' => 'Y-m-d',
            'usersettings.time_format' => 'H:i',
        ]);
        $_POST = ['dateFrom' => '2026-12-10', 'dateTo' => '2026-12-11'];

        $asked = [];
        $timesheets = $this->createMock(Timesheets::class);
        $timesheets->method('getAll')->willReturnCallback(
            function (CarbonInterface $dateFrom, CarbonInterface $dateTo) use (&$asked): array {
                $asked = [$dateFrom->format('Y-m-d H:i:s'), $dateTo->format('Y-m-d H:i:s')];

                return [];
            }
        );

        $tpl = $this->createMock(Template::class);
        $tpl->method('display')->willReturn(new Response);

        $controller = (new \ReflectionClass(ShowMyList::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(ShowMyList::class, 'tpl'))->setValue($controller, $tpl);
        (new \ReflectionProperty(ShowMyList::class, 'timesheetService'))->setValue($controller, $timesheets);
        $controller->post([]);

        // Midnight to the last second of the day in Los Angeles, in UTC.
        $this->assertSame(['2026-12-10 08:00:00', '2026-12-12 07:59:59'], $asked);
    }
}

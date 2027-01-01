<?php

namespace Unit\app\Domain\Timesheets\Services;

use Leantime\Domain\Timesheets\Services\Timesheets;
use Unit\TestCase;

final class ShowAllRangeTest extends TestCase
{
    public function test_the_last_chosen_day_of_all_timesheets_counts_whole(): void
    {
        session([
            'usersettings.timezone' => 'America/Los_Angeles',
            'usersettings.language' => 'en-US',
            'usersettings.date_format' => 'Y-m-d',
            'usersettings.time_format' => 'H:i',
        ]);

        $service = (new \ReflectionClass(Timesheets::class))->newInstanceWithoutConstructor();
        $filters = $service->buildShowAllFilters(['dateFrom' => '2026-12-10', 'dateTo' => '2026-12-11']);

        $this->assertSame('2026-12-10 08:00:00', $filters['dateFrom']->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-12 07:59:59', $filters['dateTo']->format('Y-m-d H:i:s'));
    }
}

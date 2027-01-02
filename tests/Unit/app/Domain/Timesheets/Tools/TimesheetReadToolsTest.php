<?php

namespace Unit\app\Domain\Timesheets\Tools;

use Carbon\CarbonImmutable;
use Laravel\Mcp\Request;
use Leantime\Core\Support\CarbonMacros;
use Leantime\Core\Support\DateTimeHelper;
use Leantime\Domain\Timesheets\Services\Timesheets;
use Leantime\Domain\Timesheets\Tools\GetProjectTimesheetsTool;
use Leantime\Domain\Timesheets\Tools\GetTimesheetSummaryTool;
use Leantime\Domain\Timesheets\Tools\GetUserTimesheetsTool;
use Leantime\Domain\Timesheets\Tools\GetWeeklyTimesheetsTool;
use Unit\TestCase;

/**
 * The timesheet read tools ask the service for the right window: a plain date is the person's
 * whole day, in UTC. Before, the current time of day was added, which cut most of the first day
 * off. The weekly view labels its columns with the week's own dates.
 */
final class TimesheetReadToolsTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    protected function setUp(): void
    {
        parent::setUp();
        session(['userdata.id' => 1, 'usersettings.timezone' => 'America/New_York', 'usersettings.date_format' => 'm/d/Y']);
        app()->forgetInstance(DateTimeHelper::class);
        CarbonImmutable::mixin(new CarbonMacros('America/New_York', 'en-US', 'm/d/Y', 'h:i A'));
    }

    protected function tearDown(): void
    {
        session(['usersettings.timezone' => null, 'usersettings.date_format' => null]);
        app()->forgetInstance(DateTimeHelper::class);
        CarbonImmutable::mixin(new CarbonMacros('UTC', 'en-US', 'Y-m-d', 'H:i'));
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_plain_dates_are_the_persons_whole_days(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-23 15:30:00', 'America/New_York'));
        $window = [];
        $service = $this->make(Timesheets::class, ['getLoggableHourTypes' => fn (): array => ['GENERAL_BILLABLE' => 'label.general_billable'], 'getAll' => function ($dateFrom, $dateTo) use (&$window): array {
            $window[] = [$dateFrom->format('Y-m-d H:i:s e'), $dateTo->format('Y-m-d H:i:s e')];

            return [['projectId' => 5, 'name' => 'Website', 'hours' => 2.5, 'workDate' => '2026-12-22 05:00:00', 'headline' => 'Call', 'description' => '', 'kind' => 'GENERAL_BILLABLE', 'firstname' => 'Ana', 'lastname' => 'Lopez', 'userId' => 1, 'ticketId' => 3]];
        }]);

        $tools = [
            new GetUserTimesheetsTool($service),
            new GetProjectTimesheetsTool($service),
            new GetTimesheetSummaryTool($service),
        ];
        foreach ($tools as $tool) {
            $response = $tool->handle(new Request(['dateFrom' => '2026-12-22', 'dateTo' => '2026-12-23', 'projectId' => 5, 'groupBy' => 'project']));
            $this->assertFalse($response->isError(), $tool::class);
            $this->assertStringContainsString('From: 12/22/2026 to 12/23/2026', (string) $response->content(), $tool::class);
        }

        $whole = ['2026-12-22 05:00:00 UTC', '2026-12-24 04:59:59 UTC'];
        $this->assertSame([$whole, $whole, $whole], $window, 'from the start of Dec 22 to the end of Dec 23 in New York');

        // A plain date in the person's own date format (m/d/Y here) is a whole day too.
        $window = [];
        $tools[0]->handle(new Request(['dateFrom' => '12/22/2026', 'dateTo' => '12/23/2026']));
        $this->assertSame([$whole], $window, 'the profile date format');

        // The compact form, as iCal writes it, is read too.
        $window = [];
        $tools[0]->handle(new Request(['dateFrom' => '20261222T140000Z', 'dateTo' => '2026-12-23T24:00:00-05:00']));
        $this->assertSame([['2026-12-22 14:00:00 UTC', '2026-12-24 05:00:00 UTC']], $window, 'compact form, and 24:00 as the end of the day');

        // A one-digit hour that exists is fine.
        $window = [];
        $tools[0]->handle(new Request(['dateFrom' => '2026-12-22T9:05:00Z', 'dateTo' => '2026-12-22T17:00:00Z']));
        $this->assertSame([['2026-12-22 09:05:00 UTC', '2026-12-22 17:00:00 UTC']], $window);

        // A datetime is used as given.
        $window = [];
        $tools[0]->handle(new Request(['dateFrom' => '2026-12-22T09:00:00-05:00', 'dateTo' => '2026-12-22T17:00:00-05:00']));
        $this->assertSame([['2026-12-22 14:00:00 UTC', '2026-12-22 22:00:00 UTC']], $window);
    }

    /**
     * The summary's days and weeks are the person's: Monday 00:00 in Berlin (Sunday 23:00 UTC)
     * belongs to that Monday's week, and weeks start on Monday for every language.
     */
    public function test_summary_days_and_weeks_are_the_persons(): void
    {
        session(['usersettings.timezone' => 'Europe/Berlin']);
        app()->forgetInstance(DateTimeHelper::class);
        CarbonImmutable::mixin(new CarbonMacros('Europe/Berlin', 'en-US', 'm/d/Y', 'h:i A'));
        $entry = fn (string $workDate, float $hours): array => ['projectId' => 5, 'name' => 'Website', 'hours' => $hours, 'workDate' => $workDate, 'headline' => 'Call', 'kind' => 'GENERAL_BILLABLE', 'firstname' => 'Ana', 'lastname' => 'Lopez', 'userId' => 1, 'ticketId' => 3];
        $service = $this->make(Timesheets::class, ['getAll' => fn (): array => [
            $entry('2026-12-19 23:00:00', 1.0), // Sunday Dec 20 in Berlin
            $entry('2026-12-20 23:00:00', 2.0), // Monday Dec 21 in Berlin
            $entry('2026-12-22 05:00:00', 3.0), // Tuesday Dec 22
        ]]);
        $tool = new GetTimesheetSummaryTool($service);
        $summary = fn (string $groupBy): string => (string) $tool->handle(new Request(['dateFrom' => '2026-12-14', 'dateTo' => '2026-12-27', 'groupBy' => $groupBy]))->content();

        $weeks = $summary('week');
        $this->assertStringContainsString('**Week of 12/21/2026**: 5.00 hours', $weeks, 'Monday and Tuesday share their Monday week');
        $this->assertStringContainsString('**Week of 12/14/2026**: 1.00 hours', $weeks, 'Sunday ends the week before');

        $days = $summary('day');
        $this->assertStringContainsString('**12/21/2026**: 2.00 hours', $days, 'Monday in Berlin, not Sunday in UTC');
        $this->assertStringContainsString('**12/20/2026**: 1.00 hours', $days);
    }

    public function test_an_unreadable_date_is_refused_before_the_search(): void
    {
        $asked = false;
        $service = $this->make(Timesheets::class, ['getAll' => function () use (&$asked): array {
            $asked = true;

            return [];
        }]);

        foreach ([['2026-02-30', '2026-03-01'], ['20260230T090000Z', '2026-03-01'], ['2026-12-22T25:00:00Z', '2026-12-23'], ['2026-12-22', '20261223T096100'], ['2026-12-22T9:61:00Z', '2026-12-23'], ['2026-12-22', '2026-12-23T09:00:61Z'], ['last week', '2026-12-23'], [null, '2026-12-23']] as [$from, $to]) {
            $response = (new GetUserTimesheetsTool($service))->handle(new Request(['dateFrom' => $from, 'dateTo' => $to]));
            $this->assertTrue($response->isError(), json_encode([$from, $to]));
            $this->assertStringContainsString('YYYY-MM-DD', (string) $response->content());
        }
        $this->assertFalse($asked);
    }

    /**
     * The week runs Monday to Sunday, as My Timesheets shows it, and each column is headed with
     * its date. The tool used to start the week on the language's first day (Sunday in US
     * English) under fixed Mon..Sun headings, so Tuesday's hours read as Wednesday's.
     */
    public function test_weekly_view_runs_monday_to_sunday_with_dated_columns(): void
    {
        $from = null;
        $service = $this->make(Timesheets::class, ['getWeeklyTimesheets' => function ($projectId, $fromDate) use (&$from): array {
            $from = $fromDate;

            return [['headline' => 'Call', 'kind' => 'GENERAL_BILLABLE', 'rowSum' => 3.5, 'day1' => ['hours' => 0], 'day2' => ['hours' => 3.5], 'day3' => [], 'day4' => [], 'day5' => [], 'day6' => [], 'day7' => []]];
        }]);
        $tool = new GetWeeklyTimesheetsTool($service);

        $text = (string) $tool->handle(new Request(['weekStart' => '2026-12-22']))->content();

        $this->assertSame('2026-12-21 00:00:00', $from->format('Y-m-d H:i:s'), 'the week starts on Monday Dec 21');
        $this->assertStringContainsString('| Task | Type | Mon 12/21/2026 | Tue 12/22/2026 | Wed 12/23/2026 | Thu 12/24/2026 | Fri 12/25/2026 | Sat 12/26/2026 | Sun 12/27/2026 | Total |', $text);
        $this->assertStringContainsString('| Call | GENERAL_BILLABLE | - | 3.5 |', $text, 'Tuesday\'s hours under Tue');

        $tool->handle(new Request(['weekStart' => '12/27/2026']));
        $this->assertSame('2026-12-21', $from->format('Y-m-d'), 'a Sunday in the profile date format belongs to the week before');

        // A datetime with an offset is moved into the person's timezone first: midnight UTC on
        // Tuesday is Monday evening in New York, still the week of Monday Dec 21.
        $text = (string) $tool->handle(new Request(['weekStart' => '2026-12-22T00:00:00Z']))->content();
        $this->assertSame('2026-12-21 00:00:00 America/New_York', $from->format('Y-m-d H:i:s e'));
        $this->assertStringContainsString('| Task | Type | Mon 12/21/2026 |', $text);

        // A day that can't be read, or doesn't exist, is refused before the search.
        foreach (['next week', '2026-02-30', '20260230T090000Z', '2026-12-22T25:00:00Z', '2026-12-22T9:61:00Z', null] as $bad) {
            $from = null;
            $response = $tool->handle(new Request(['weekStart' => $bad]));
            $this->assertTrue($response->isError(), (string) json_encode($bad));
            $this->assertNull($from);
        }
    }
}

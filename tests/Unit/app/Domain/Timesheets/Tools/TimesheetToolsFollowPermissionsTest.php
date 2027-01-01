<?php

namespace Unit\app\Domain\Timesheets\Tools;

use Carbon\CarbonImmutable;
use Laravel\Mcp\Request;
use Leantime\Core\Configuration\Environment;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Core\Language;
use Leantime\Core\Support\CarbonMacros;
use Leantime\Domain\Timesheets\Services\Timesheets;
use Leantime\Domain\Timesheets\Tools\GetProjectTimesheetsTool;
use Leantime\Domain\Timesheets\Tools\GetTimesheetSummaryTool;
use Leantime\Domain\Timesheets\Tools\GetWeeklyTimesheetsTool;
use Unit\TestCase;

/**
 * The timesheet tools leave "whose time may you see" to the service's permission check
 * (timesheets.manage for someone else's time), so a custom role that holds it gets the data and
 * the role's name or rank doesn't matter.
 */
final class TimesheetToolsFollowPermissionsTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private const ENTRY = ['hours' => 2, 'firstname' => 'A', 'lastname' => 'B', 'userId' => 2, 'ticketId' => 7, 'headline' => 'Task', 'kind' => 'GENERAL_BILLABLE', 'workDate' => '2026-11-03 00:00:00', 'projectId' => 1, 'name' => 'Project', 'description' => ''];

    protected function setUp(): void
    {
        parent::setUp();
        // A custom role ranked like Editor: its name says nothing about what it may see.
        session(['userdata.id' => 1, 'userdata.role' => 'bookkeeper', 'usersettings.timezone' => 'UTC', 'usersettings.language' => 'en-US', 'usersettings.date_format' => 'Y-m-d', 'usersettings.time_format' => 'H:i']);
        app()->instance(Environment::class, $this->make(Environment::class, ['defaultTimezone' => 'UTC', 'language' => 'en-US']));
        app()->instance(Language::class, $this->make(Language::class, ['__' => fn ($key) => $key]));
        CarbonImmutable::mixin(new CarbonMacros('UTC', 'en-US', 'Y-m-d', 'H:i'));
    }

    /**
     * @param  bool  $canSeeOthers  Whether the role holds timesheets.manage.
     */
    private function service(bool $canSeeOthers, array &$calls): Timesheets
    {
        $check = function (?int $userId) use ($canSeeOthers): void {
            if ($userId !== 1 && ! $canSeeOthers) {
                throw new AuthorizationException("You don't have permission to do this.");
            }
        };

        return $this->make(Timesheets::class, [
            'getAll' => function ($dateFrom, $dateTo, $projectId = -1, $kind = 'all', $userId = null) use ($check, &$calls): array {
                $calls[] = ['getAll', $userId];
                $check($userId);

                return [self::ENTRY];
            },
            'getWeeklyTimesheets' => function ($projectId, $fromDate, $userId = 0) use ($check, &$calls): array {
                $calls[] = ['getWeeklyTimesheets', $userId];
                $check($userId);

                return [];
            },
            'getLoggableHourTypes' => fn (): array => ['GENERAL_BILLABLE' => 'General, billable'],
        ]);
    }

    public function test_a_role_with_the_permission_sees_someone_elses_time_whatever_its_name(): void
    {
        $calls = [];
        $service = $this->service(canSeeOthers: true, calls: $calls);
        $dates = ['dateFrom' => '2026-11-01', 'dateTo' => '2026-11-30'];

        $this->assertFalse((new GetTimesheetSummaryTool($service))->handle(new Request($dates + ['groupBy' => 'kind', 'userId' => 2]))->isError());
        $this->assertFalse((new GetWeeklyTimesheetsTool($service))->handle(new Request(['weekStart' => '2026-11-02', 'userId' => 2]))->isError());
        $this->assertFalse((new GetProjectTimesheetsTool($service))->handle(new Request($dates + ['projectId' => 1]))->isError());
        $this->assertSame([['getAll', 2], ['getWeeklyTimesheets', 2], ['getAll', null]], $calls);
    }

    public function test_a_role_without_it_gets_the_services_refusal(): void
    {
        $calls = [];
        $service = $this->service(canSeeOthers: false, calls: $calls);
        $dates = ['dateFrom' => '2026-11-01', 'dateTo' => '2026-11-30'];

        foreach ([
            (new GetTimesheetSummaryTool($service))->handle(new Request($dates + ['groupBy' => 'kind', 'userId' => 2])),
            (new GetWeeklyTimesheetsTool($service))->handle(new Request(['weekStart' => '2026-11-02', 'userId' => 2])),
            (new GetProjectTimesheetsTool($service))->handle(new Request($dates + ['projectId' => 1])),
        ] as $response) {
            $this->assertTrue($response->isError());
            $this->assertSame("You don't have permission to do this.", (string) $response->content());
        }

        // Your own time needs no more than seeing your own, in a project too: the project's name
        // comes with the entries, so no right to open the project is needed.
        $this->assertFalse((new GetTimesheetSummaryTool($service))->handle(new Request($dates + ['groupBy' => 'kind']))->isError());
        $own = (new GetProjectTimesheetsTool($service))->handle(new Request($dates + ['projectId' => 1, 'userId' => 1]));
        $this->assertFalse($own->isError());
        $this->assertStringContainsString('Project Timesheet Summary: Project', (string) $own->content());
    }
}

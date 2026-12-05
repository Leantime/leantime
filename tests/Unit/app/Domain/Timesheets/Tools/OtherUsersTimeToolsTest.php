<?php

namespace Unit\app\Domain\Timesheets\Tools;

use Laravel\Mcp\Request;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Domain\Timesheets\Services\Timesheets;
use Leantime\Domain\Timesheets\Tools\GetTimesheetSummaryTool;
use Leantime\Domain\Timesheets\Tools\GetWeeklyTimesheetsTool;
use Unit\TestCase;

/**
 * The summary and weekly tools show someone else's time only with timesheets.manage, the
 * permission the Timesheets service uses, so custom roles are honoured and no role list is
 * hard-coded.
 */
class OtherUsersTimeToolsTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    protected function setUp(): void
    {
        parent::setUp();

        session(['userdata' => ['id' => 1, 'role' => 'owner']]);
    }

    private function permissions(bool $canManage): PermissionService
    {
        return $this->make(PermissionService::class, ['currentUserCan' => fn () => $canManage]);
    }

    /** A Timesheets service that fails the test if the tool reads anything. */
    private function untouchedTimesheets(): Timesheets
    {
        $fail = function () {
            throw new \RuntimeException('must not read timesheets');
        };

        return $this->make(Timesheets::class, ['getAll' => $fail, 'getWeeklyTimesheets' => $fail]);
    }

    private function emptyTimesheets(): Timesheets
    {
        return $this->make(Timesheets::class, ['getAll' => fn () => [], 'getWeeklyTimesheets' => fn () => []]);
    }

    public function test_someone_elses_time_is_refused_without_timesheets_manage(): void
    {
        $summary = new Request(['userId' => 2, 'dateFrom' => '2026-11-01T00:00:00', 'dateTo' => '2026-11-30T23:59:59', 'groupBy' => 'project']);
        $weekly = new Request(['userId' => 2, 'weekStart' => '2026-11-23T00:00:00']);

        $this->assertTrue((new GetTimesheetSummaryTool($this->untouchedTimesheets(), $this->permissions(false)))->handle($summary)->isError());
        $this->assertTrue((new GetWeeklyTimesheetsTool($this->untouchedTimesheets(), $this->permissions(false)))->handle($weekly)->isError());
    }

    public function test_someone_elses_time_is_read_with_timesheets_manage(): void
    {
        $summary = new Request(['userId' => 2, 'dateFrom' => '2026-11-01T00:00:00', 'dateTo' => '2026-11-30T23:59:59', 'groupBy' => 'project']);
        $weekly = new Request(['userId' => 2, 'weekStart' => '2026-11-23T00:00:00']);

        $this->assertFalse((new GetTimesheetSummaryTool($this->emptyTimesheets(), $this->permissions(true)))->handle($summary)->isError());
        $this->assertFalse((new GetWeeklyTimesheetsTool($this->emptyTimesheets(), $this->permissions(true)))->handle($weekly)->isError());
    }

    public function test_your_own_time_needs_no_extra_permission(): void
    {
        $weekly = new Request(['weekStart' => '2026-11-23T00:00:00']);

        $this->assertFalse((new GetWeeklyTimesheetsTool($this->emptyTimesheets(), $this->permissions(false)))->handle($weekly)->isError());
    }
}

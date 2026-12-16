<?php

namespace Unit\app\Domain\Goalcanvas\Services;

use Carbon\CarbonImmutable;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Core\Support\CarbonMacros;
use Leantime\Core\Support\DateTimeHelper;
use Leantime\Domain\Goalcanvas\Repositories\Goalcanvas as GoalcanvaRepository;
use Leantime\Domain\Goalcanvas\Services\Goalcanvas as GoalcanvasService;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Unit\TestCase;

/**
 * Goal start and end dates sent to createGoal and patchGoalItem are in the person's timezone and
 * stored in UTC: a plain start day is the start of that day, a plain end day its end.
 */
class GoalDatesTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /** @var array<string, mixed>|null */
    private ?array $written = null;

    protected function setUp(): void
    {
        parent::setUp();

        session(['usersettings.timezone' => 'America/New_York', 'usersettings.date_format' => 'm/d/Y', 'usersettings.time_format' => 'H:i']);
        app()->forgetInstance(DateTimeHelper::class);
        CarbonImmutable::mixin(new CarbonMacros('America/New_York', 'en_US', 'm/d/Y', 'H:i'));
    }

    protected function tearDown(): void
    {
        session()->forget(['usersettings.timezone', 'usersettings.date_format', 'usersettings.time_format']);
        app()->forgetInstance(DateTimeHelper::class);
        CarbonImmutable::mixin(new CarbonMacros('UTC', 'en_US', 'Y-m-d', 'H:i'));

        parent::tearDown();
    }

    private function service(): GoalcanvasService
    {
        $repo = $this->make(GoalcanvaRepository::class, [
            'getCanvasProjectId' => fn (...$args) => 9,
            'getCanvasItemProjectId' => fn (...$args) => 9,
            'createGoal' => function (array $values) {
                $this->written = $values;

                return false;
            },
            'patchCanvasItem' => function (int $id, array $params) {
                $this->written = $params;

                return true;
            },
        ]);

        $service = new GoalcanvasService($repo, $this->make(ProjectService::class), $this->allModulesOn());
        $service->setPermissionService($this->make(PermissionService::class, [
            'authorize' => fn () => null,
            'currentUserCan' => fn () => true,
        ]));

        return $service;
    }

    private function newYorkDay(string $stored): string
    {
        return CarbonImmutable::createFromFormat('Y-m-d H:i:s', $stored, 'UTC')->setTimezone('America/New_York')->format('Y-m-d');
    }

    public function test_plain_days_are_stored_in_utc_and_keep_their_day(): void
    {
        $this->service()->createGoal(['canvasId' => 3, 'title' => 'Grow', 'startDate' => '2026-01-01', 'endDate' => '2026-12-31']);

        $this->assertNotSame('2026-12-31 00:00:00', $this->written['endDate'], 'not UTC midnight, which is Dec 30 in New York');
        $this->assertSame('2026-01-01', $this->newYorkDay($this->written['startDate']));
        $this->assertSame('2026-12-31', $this->newYorkDay($this->written['endDate']));
    }

    public function test_a_date_with_an_offset_is_converted_to_utc(): void
    {
        $this->service()->patchGoalItem(7, ['endDate' => '2026-12-31T17:00:00-05:00']);

        $this->assertSame('2026-12-31 22:00:00', $this->written['endDate']);
    }

    public function test_an_empty_date_clears_it_and_other_fields_pass_through(): void
    {
        $this->service()->patchGoalItem(7, ['endDate' => '', 'title' => 'Renamed']);

        $this->assertSame(['endDate' => '', 'title' => 'Renamed'], $this->written);
    }

    public function test_a_value_that_is_not_a_date_is_refused(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('endDate is not a date.');

        try {
            $this->service()->patchGoalItem(7, ['endDate' => 'next quarter']);
        } finally {
            $this->assertNull($this->written, 'nothing is written');
        }
    }
}

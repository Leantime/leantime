<?php

declare(strict_types=1);

namespace Unit\app\Domain\Goalcanvas\Services;

use Illuminate\Database\SQLiteConnection;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Db\DatabaseHelper;
use Leantime\Core\Modules\Contracts\StoresProjectModules;
use Leantime\Core\Modules\Module;
use Leantime\Core\Modules\ModuleRegistry;
use Leantime\Core\Modules\ProjectModules;
use Leantime\Domain\Blueprints\Repositories\Blueprints;
use Leantime\Domain\Goalcanvas\Repositories\Goalcanvas as GoalcanvasRepository;
use Leantime\Domain\Goalcanvas\Services\Goalcanvas as GoalcanvasService;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use PHPUnit\Framework\MockObject\MockObject;
use Unit\TestCase;

/**
 * What a goal stood at on a day in the past, when that was recorded.
 */
final class GoalValuesAsOfTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private SQLiteConnection $db;

    protected function setUp(): void
    {
        parent::setUp();

        $this->db = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $this->db->statement('create table zp_goal_history (id integer primary key, itemId integer, value real, userId integer, dateRecorded text)');
    }

    public function test_the_last_value_recorded_by_that_day_counts(): void
    {
        $this->record(22, [['2026-03-31 15:00:00', 96], ['2026-06-30 15:00:00', 142], ['2026-12-15 15:00:00', 231]]);

        $this->assertSame(142.0, $this->read(['id' => 22]));
    }

    public function test_the_last_minute_of_the_day_still_counts_and_the_next_one_does_not(): void
    {
        $this->record(1, [['2026-06-30 23:59:59', 10], ['2026-07-01 00:00:00', 11]]);

        $this->assertSame(10.0, $this->read(['id' => 1]));
    }

    public function test_two_values_in_one_second_use_the_last_one(): void
    {
        $this->record(1, [['2026-06-01 10:00:00', 5], ['2026-06-01 10:00:00', 6]]);

        $this->assertSame(6.0, $this->read(['id' => 1]));
    }

    public function test_nothing_is_said_without_a_record_by_then(): void
    {
        $sum = ['id' => 1, 'setting' => 'linkAndReport'];

        // No history at all, as before the update to 3.10.
        $this->assertNull($this->read(['id' => 2, 'startValue' => '41.00', 'currentValue' => '58.00']));
        $this->assertNull($this->read($sum, [$this->linked(2, 6, 90)]));
        $this->assertNull($this->read($sum));

        // The first record is from after that day. A record on the summing goal itself isn't its value.
        $this->record(2, [['2026-07-01 06:00:00', 58]]);
        $this->record(1, [['2026-06-01 06:00:00', 3]]);
        $this->assertNull($this->read(['id' => 2, 'startValue' => '41.00', 'currentValue' => '58.00']));
        $this->assertNull($this->read($sum, [$this->linked(2, 6, 90)]));
    }

    public function test_a_goal_that_sums_others_uses_their_values_on_that_day(): void
    {
        $this->record(2, [['2026-06-01 10:00:00', 30], ['2026-12-01 10:00:00', 90]]);

        // Nothing was recorded for goal 3 by then, so it counts with today's 7.
        $this->assertSame(37.0, $this->read(['id' => 1, 'setting' => 'linkAndReport'], [$this->linked(2, 6, 90), $this->linked(3, 6, 7)]));
    }

    public function test_linked_goals_of_a_project_with_goals_switched_off_say_nothing(): void
    {
        $this->record(2, [['2026-06-01 10:00:00', 30]]);
        $this->record(4, [['2026-06-01 10:00:00', 50]]);
        $sum = ['id' => 1, 'setting' => 'linkAndReport'];

        // Goals are off in project 5, so nothing that counts has a record.
        $this->assertNull($this->read($sum, [
            $this->linked(2, 5, 90),
            $this->linked(3, 6, 7),
            ['setting' => 'linkAndReport', 'childId' => 4, 'childProjectId' => 5] + $this->linked(8, 6, 0),
        ], $this->goalsOffInProject5()));

        $this->record(3, [['2026-06-02 10:00:00', 5]]);
        $this->assertSame(5.0, $this->read($sum, [$this->linked(2, 5, 90), $this->linked(3, 6, 7)], $this->goalsOffInProject5()));
    }

    public function test_a_sum_needs_the_right_to_see_goals_in_its_project(): void
    {
        $this->record(2, [['2026-06-01 10:00:00', 30]]);

        $this->assertSame(30.0, $this->read(['id' => 1, 'setting' => 'linkAndReport', 'projectId' => 6], [$this->linked(2, 6, 90)]));
        $this->assertNull($this->read(['id' => 1, 'setting' => 'linkAndReport', 'projectId' => 7], [$this->linked(2, 6, 90)]));
        // The value of a single goal is part of the report itself.
        $this->assertSame(30.0, $this->read(['id' => 2, 'projectId' => 7]));
    }

    /**
     * @return array<string, mixed> A goal linked to goal 1
     */
    private function linked(int $id, int $projectId, float $today): array
    {
        return [
            'kpi' => 1, 'id' => $id, 'startValue' => '0.00', 'currentValue' => $today, 'setting' => 'linkonly', 'projectId' => $projectId,
            'childId' => null, 'childStartValue' => null, 'childCurrentValue' => null, 'childProjectId' => null,
        ];
    }

    private function goalsOffInProject5(): ProjectModules
    {
        $registry = new ModuleRegistry;
        $registry->register(new Module(id: 'goalcanvas', title: 'Goals', routes: ['goalcanvas'], permissionDomain: 'goals'));
        $store = $this->makeEmpty(StoresProjectModules::class, [
            'getModuleOverrides' => fn (int $projectId): array => $projectId === 5 ? ['goalcanvas' => false] : [],
        ]);

        return new ProjectModules($registry, $store);
    }

    /**
     * @param  array<string, mixed>  $goal
     * @param  array<int, array<string, mixed>>  $linkedRows
     */
    private function read(array $goal, array $linkedRows = [], ?ProjectModules $modules = null): ?float
    {
        /** @var GoalcanvasRepository&MockObject $repository */
        $repository = $this->getMockBuilder(GoalcanvasRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getCanvasItemsByKPIs'])
            ->getMock();
        $repository->method('getCanvasItemsByKPIs')->willReturn($linkedRows);

        $dbHelper = $this->createMock(DatabaseHelper::class);
        $dbHelper->method('wrapColumn')->willReturnCallback(fn (string $column): string => $this->db->getQueryGrammar()->wrap($column));
        (new \ReflectionProperty(GoalcanvasRepository::class, 'dbConnection'))->setValue($repository, $this->db);
        (new \ReflectionProperty(Blueprints::class, 'dbHelper'))->setValue($repository, $dbHelper);

        $service = new GoalcanvasService($repository, $this->make(ProjectService::class), $modules ?? $this->allModulesOn());
        // Nobody may see the goals of project 7.
        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('currentUserCan')->willReturnCallback(fn (string $permission, ?int $projectId): bool => $projectId !== 7);
        $service->setPermissionService($permissions);

        return $service->getGoalValuesAsOf([$goal], new \DateTimeImmutable('2026-06-30 23:59:59', new \DateTimeZone('UTC')))[$goal['id']] ?? null;
    }

    /**
     * @param  list<array{string, float|int}>  $values
     */
    private function record(int $goalId, array $values): void
    {
        foreach ($values as [$date, $value]) {
            $this->db->table('zp_goal_history')->insert(['itemId' => $goalId, 'value' => $value, 'dateRecorded' => $date]);
        }
    }
}

<?php

declare(strict_types=1);

namespace Unit\app\Domain\Goalcanvas\Services;

use Illuminate\Database\SQLiteConnection;
use Leantime\Core\Db\DatabaseHelper;
use Leantime\Domain\Blueprints\Repositories\Blueprints;
use Leantime\Domain\Goalcanvas\Repositories\Goalcanvas as GoalcanvasRepository;
use Leantime\Domain\Goalcanvas\Services\Goalcanvas as GoalcanvasService;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use PHPUnit\Framework\MockObject\MockObject;
use Unit\TestCase;

/**
 * What a goal stood at on a day in the past: the last value recorded by then, or else its start
 * value, or else nothing.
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

        $this->assertSame(['value' => 142.0, 'source' => 'recorded'], $this->read(['id' => 22, 'startValue' => '0.00']));
    }

    public function test_the_last_minute_of_the_day_still_counts_and_the_next_one_does_not(): void
    {
        $this->record(1, [['2026-06-30 23:59:59', 10], ['2026-07-01 00:00:00', 11]]);

        $this->assertSame(10.0, $this->read(['id' => 1, 'startValue' => '0.00'])['value']);
    }

    public function test_two_values_in_one_second_use_the_last_one(): void
    {
        $this->record(1, [['2026-06-01 10:00:00', 5], ['2026-06-01 10:00:00', 6]]);

        $this->assertSame(6.0, $this->read(['id' => 1, 'startValue' => null])['value']);
    }

    public function test_without_a_record_by_then_it_is_the_start_value_or_nothing(): void
    {
        $this->record(1, [['2026-12-15 15:00:00', 58]]);

        $this->assertSame(['value' => 41.0, 'source' => 'start'], $this->read(['id' => 1, 'startValue' => '41.00']));
        $this->assertSame(['value' => null, 'source' => 'none'], $this->read(['id' => 1, 'startValue' => null]));
    }

    public function test_a_goal_that_sums_others_uses_their_values_on_that_day(): void
    {
        $this->record(2, [['2026-06-01 10:00:00', 30], ['2026-12-01 10:00:00', 90]]);

        $linked = fn (int $id, string $start): array => [
            'kpi' => 1, 'id' => $id, 'startValue' => $start, 'currentValue' => 99, 'setting' => 'linkonly', 'projectId' => 5,
            'childId' => null, 'childStartValue' => null, 'childCurrentValue' => null, 'childProjectId' => null,
        ];

        $this->assertSame(
            ['value' => 37.0, 'source' => 'recorded'],
            $this->read(['id' => 1, 'startValue' => '0.00', 'setting' => 'linkAndReport'], [$linked(2, '0.00'), $linked(3, '7.00')])
        );
        $this->assertSame(
            ['value' => null, 'source' => 'none'],
            $this->read(['id' => 1, 'startValue' => '0.00', 'setting' => 'linkAndReport'])
        );
    }

    /**
     * @param  array<string, mixed>  $goal
     * @param  array<int, array<string, mixed>>  $linkedRows
     * @return array{value: ?float, source: string}
     */
    private function read(array $goal, array $linkedRows = []): array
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

        $service = new GoalcanvasService($repository, $this->make(ProjectService::class), $this->allModulesOn());

        return $service->getGoalValuesAsOf([$goal], new \DateTimeImmutable('2026-06-30 23:59:59', new \DateTimeZone('UTC')))[$goal['id']];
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

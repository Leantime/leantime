<?php

namespace Unit\app\Domain\Goalcanvas\Repositories;

use Illuminate\Database\PostgresConnection;
use Illuminate\Database\SQLiteConnection;
use Leantime\Domain\Goalcanvas\Repositories\Goalcanvas;
use Unit\TestCase;

/**
 * getGoalsByMilestones() reads the goals of many milestones at once. It must return the goals the
 * lookup for one milestone at a time returned, which goalIdsOneMilestoneAtATime() below repeats.
 *
 * Runs against a real in-memory SQLite database.
 */
final class GoalsByMilestonesTest extends TestCase
{
    private const GOAL_COLUMNS = [
        'id', 'description', 'title', 'assumptions', 'data', 'conclusion', 'box', 'author', 'created',
        'modified', 'canvasId', 'sortindex', 'status', 'relates', 'milestoneId', 'kpi', 'data1', 'data2',
        'data3', 'data4', 'data5', 'startDate', 'endDate', 'setting', 'metricType', 'startValue',
        'currentValue', 'endValue', 'impact', 'effort', 'probability', 'action', 'assignedTo', 'parent', 'tags',
    ];

    private SQLiteConnection $connection;

    private Goalcanvas $goals;

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $this->connection->statement('CREATE TABLE zp_tickets (id INTEGER PRIMARY KEY, projectId INTEGER, type TEXT, status INTEGER)');
        $this->connection->statement('CREATE TABLE zp_canvas (id INTEGER PRIMARY KEY, projectId INTEGER, type TEXT)');
        $this->connection->statement('CREATE TABLE zp_entity_relationship (
            id INTEGER PRIMARY KEY, entityA INTEGER, entityAType TEXT, entityB INTEGER, entityBType TEXT, relationship TEXT
        )');
        $this->connection->statement('CREATE TABLE zp_canvas_items ('.implode(', ', array_map(
            static fn (string $column): string => $column === 'id' ? 'id INTEGER PRIMARY KEY' : ($column === 'canvasId' ? 'canvasId INTEGER' : $column.' TEXT'),
            self::GOAL_COLUMNS
        )).')');

        $this->connection->table('zp_tickets')->insert([
            ['id' => 1, 'projectId' => 10, 'type' => 'milestone', 'status' => 3],
            ['id' => 2, 'projectId' => 10, 'type' => 'milestone', 'status' => 0],      // done
            ['id' => 3, 'projectId' => 10, 'type' => 'milestone', 'status' => -1],     // archived
            ['id' => 4, 'projectId' => 20, 'type' => 'milestone', 'status' => 3],
            ['id' => 5, 'projectId' => 10, 'type' => 'task', 'status' => 3],           // not a milestone
            ['id' => 6, 'projectId' => null, 'type' => 'milestone', 'status' => 3],
            ['id' => 7, 'projectId' => 10, 'type' => 'milestone', 'status' => 3],      // no goals
        ]);
        $this->connection->table('zp_canvas')->insert([
            ['id' => 100, 'projectId' => 10, 'type' => 'goalcanvas'],
            ['id' => 101, 'projectId' => 10, 'type' => 'goalcanvas'],
            ['id' => 200, 'projectId' => 20, 'type' => 'goalcanvas'],
            ['id' => 300, 'projectId' => 10, 'type' => 'ideacanvas'],
        ]);

        $this->addGoal(1000, 100, edges: [1]);
        $this->addGoal(1001, 101, edges: [1, 2, 2]);           // two milestones, one linked twice
        $this->addGoal(1002, 100, column: '1');                // linked only by the old column
        $this->addGoal(1003, 100, column: '2', edges: [2]);    // both ways
        $this->addGoal(1004, 100, edges: [3]);                 // archived milestone
        $this->addGoal(1005, 200, column: '1', edges: [1]);    // project 20's goal on project 10's milestone
        $this->addGoal(1006, 200, edges: [4]);
        $this->addGoal(1007, 100, edges: [5, 6]);
        $this->addGoal(1008, 300, edges: [1]);                 // not a goal board
        $this->addGoal(1009, 100);                             // no milestone
        $this->addGoal(1010, 100, edges: [1], box: 'other');
        $this->addGoal(1011, 200, edges: [1, 4]);              // counts through milestone 4 only
        $this->addGoal(1012, 9999, edges: [1]);                // board is gone

        $this->goals = $this->repository($this->connection);
    }

    public function test_all_milestones_at_once_give_the_same_goals_as_one_at_a_time(): void
    {
        $milestoneIds = [2, 1, 1, 3, 4, 5, 6, 7, 999, 0, -1];

        $oneAtATime = [];
        foreach ($milestoneIds as $milestoneId) {
            $goalIds = $this->goalIdsOneMilestoneAtATime($milestoneId);
            $oneAtATime = [...$oneAtATime, ...$goalIds];

            $this->assertSame($goalIds, array_column($this->goals->getGoalsByMilestone($milestoneId), 'id'), "milestone $milestoneId");
        }
        $oneAtATime = array_values(array_unique($oneAtATime));
        sort($oneAtATime);

        $this->assertSame($oneAtATime, array_column($this->goals->getGoalsByMilestones($milestoneIds), 'id'));
        $this->assertSame([1000, 1001, 1002, 1003, 1006, 1011], $oneAtATime);
    }

    public function test_each_goal_carries_its_project_and_the_single_lookup_keeps_its_columns(): void
    {
        $this->assertSame(
            [1000 => 10, 1001 => 10, 1002 => 10, 1006 => 20, 1011 => 20],
            array_column($this->goals->getGoalsByMilestones([1, 4]), 'projectId', 'id')
        );
        $this->assertSame(self::GOAL_COLUMNS, array_keys($this->goals->getGoalsByMilestone(1)[0]));
    }

    public function test_the_number_of_queries_does_not_grow_with_the_number_of_milestones(): void
    {
        $this->connection->enableQueryLog();

        $this->goals->getGoalsByMilestones([1, 2, 4, 7]);
        $this->assertCount(4, $this->connection->getQueryLog());

        $this->connection->flushQueryLog();
        $this->assertSame([], $this->goals->getGoalsByMilestones([]));
        $this->assertSame([], $this->goals->getGoalsByMilestones([0, -5]));
        $this->assertCount(0, $this->connection->getQueryLog());
    }

    public function test_postgresql_compares_the_text_column_with_text(): void
    {
        $connection = new class($this->connection->getPdo(), '', '', ['driver' => 'pgsql']) extends PostgresConnection
        {
            /** @var array<int, array{string, array<int, mixed>}> */
            public array $selects = [];

            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = [])
            {
                $this->selects[] = [$query, $bindings];

                return parent::select($query, $bindings, $useReadPdo, $fetchUsing);
            }
        };

        $this->assertSame([1000, 1001, 1002, 1003], array_column($this->repository($connection)->getGoalsByMilestones([1, 2]), 'id'));

        [$query, $bindings] = $connection->selects[2];
        $this->assertStringContainsString('"milestoneId" in (?, ?)', $query);
        $this->assertSame(['goal', '1', '2'], $bindings);
    }

    private function repository(\Illuminate\Database\Connection $connection): Goalcanvas
    {
        $repository = (new \ReflectionClass(Goalcanvas::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Goalcanvas::class, 'dbConnection'))->setValue($repository, $connection);

        return $repository;
    }

    /**
     * @param  array<int, int>  $edges  Milestones linked by a tracked_by relationship.
     */
    private function addGoal(int $id, int $canvasId, string $column = '', array $edges = [], string $box = 'goal'): void
    {
        $this->connection->table('zp_canvas_items')->insert([
            'id' => $id, 'canvasId' => $canvasId, 'title' => "Goal $id", 'box' => $box, 'milestoneId' => $column,
        ]);
        foreach ($edges as $milestoneId) {
            $this->connection->table('zp_entity_relationship')->insert([
                'entityA' => $id, 'entityAType' => 'GoalItem', 'entityB' => $milestoneId,
                'entityBType' => 'Ticket', 'relationship' => 'tracked_by',
            ]);
        }
    }

    /**
     * The lookup as it was for one milestone, before the goals of many were read at once.
     *
     * @return array<int, int>
     */
    private function goalIdsOneMilestoneAtATime(int $milestoneId): array
    {
        if ($milestoneId <= 0) {
            return [];
        }

        $edgeLinked = $this->connection->table('zp_entity_relationship')
            ->where(['entityAType' => 'GoalItem', 'entityB' => $milestoneId, 'entityBType' => 'Ticket', 'relationship' => 'tracked_by'])
            ->pluck('entityA')->all();
        $columnLinked = $this->connection->table('zp_canvas_items')
            ->where('box', 'goal')->where('milestoneId', (string) $milestoneId)
            ->pluck('id')->all();
        $projectId = $this->connection->table('zp_tickets')
            ->where('id', $milestoneId)->where('type', 'milestone')->where('status', '<>', -1)
            ->value('projectId');
        if ($projectId === null) {
            return [];
        }

        return $this->connection->table('zp_canvas_items as ci')
            ->join('zp_canvas as cb', 'ci.canvasId', '=', 'cb.id')
            ->whereIn('ci.id', [...$edgeLinked, ...$columnLinked])
            ->where('ci.box', 'goal')->where('cb.type', 'goalcanvas')->where('cb.projectId', $projectId)
            ->orderBy('ci.id')
            ->pluck('ci.id')->all();
    }
}

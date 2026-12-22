<?php

namespace Unit\app\Domain\Goalcanvas\Repositories;

use Illuminate\Database\ConnectionInterface;
use Leantime\Domain\Blueprints\Repositories\Blueprints;
use Leantime\Domain\Goalcanvas\Repositories\Goalcanvas;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Unit\TestCase;

/**
 * Blueprints::editCanvasItem writes the whole row. Goalcanvas::editCanvasItem writes only
 * the columns its payload has, so a column the payload leaves out keeps its stored value.
 *
 * Faked connection, no DB: zp_canvas_items serves one stored goal row and records updates.
 */
class GoalcanvasEditKeepsColumnsTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    /** @var array<int, array<string, mixed>> update payloads on zp_canvas_items */
    private array $updates = [];

    /** @var array<int, array<string, mixed>> rows inserted into zp_goal_history */
    private array $history = [];

    /**
     * @param  array<string, mixed>  $storedRow  the goal as stored
     */
    private function repo(array $storedRow): Goalcanvas
    {
        $this->updates = [];
        $this->history = [];
        $updates = &$this->updates;
        $history = &$this->history;

        $builderFor = function (string $table) use ($storedRow, &$updates, &$history) {
            return new class($table, $storedRow, $updates, $history)
            {
                /** @var array<int, array<string, mixed>> */
                private array $updates;

                /** @var array<int, array<string, mixed>> */
                private array $history;

                /** @var array<int, string> */
                private array $columns = [];

                public function __construct(private string $table, private array $storedRow, array &$updates, array &$history)
                {
                    $this->updates = &$updates;
                    $this->history = &$history;
                }

                public function select($columns): static
                {
                    $this->columns = (array) $columns;

                    return $this;
                }

                public function where(...$a): static
                {
                    return $this;
                }

                public function first($columns = ['*']): ?object
                {
                    $columns = $columns === ['*'] && $this->columns !== [] ? $this->columns : (array) $columns;
                    if ($columns === ['*']) {
                        return (object) $this->storedRow;
                    }

                    return (object) array_intersect_key($this->storedRow, array_flip($columns));
                }

                public function value($column)
                {
                    return $this->storedRow[$column] ?? null;
                }

                public function update(array $values): int
                {
                    $this->updates[] = $values;

                    return 1;
                }

                public function insert(array $row): bool
                {
                    $this->history[] = $row;

                    return true;
                }
            };
        };

        $conn = Mockery::mock(ConnectionInterface::class);
        $conn->shouldReceive('table')->andReturnUsing($builderFor);

        $repo = (new \ReflectionClass(Goalcanvas::class))->newInstanceWithoutConstructor();
        foreach ([[Goalcanvas::class, 'dbConnection'], [Blueprints::class, 'connection']] as [$class, $property]) {
            $prop = new \ReflectionProperty($class, $property);
            $prop->setAccessible(true);
            $prop->setValue($repo, $conn);
        }

        return $repo;
    }

    /**
     * @return array<string, mixed>
     */
    private function storedGoal(): array
    {
        return [
            'id' => 5,
            'box' => 'goal',
            'title' => 'Grow revenue',
            'description' => 'Monthly revenue',
            'assumptions' => '',
            'data' => '',
            'conclusion' => '',
            'status' => 'status_ontrack',
            'relates' => 'relates_none',
            'milestoneId' => '101',
            'kpi' => 12,
            'data1' => '',
            'startDate' => '2026-11-02 00:00:00',
            'endDate' => '2027-03-31 23:59:59',
            'setting' => 'linkAndReport',
            'metricType' => 'currency',
            'startValue' => '0.00',
            'currentValue' => '10.00',
            'endValue' => '100.00',
            'impact' => 0,
            'effort' => 0,
            'probability' => 0,
            'action' => '',
            'assignedTo' => 3,
            'parent' => 9,
            'tags' => '',
        ];
    }

    public function test_columns_left_out_of_the_payload_keep_their_stored_values(): void
    {
        $repo = $this->repo($this->storedGoal());

        // What the goal window sends: no setting, parent, assignedTo, kpi or milestoneId.
        $repo->editCanvasItem([
            'itemId' => 5,
            'id' => 5,
            'title' => 'Grow revenue faster',
            'description' => 'Monthly revenue',
            'status' => 'status_atrisk',
            'relates' => 'relates_none',
            'metricType' => 'currency',
            'startValue' => '0',
            'currentValue' => '10.00',
            'endValue' => '100',
            'startDate' => '2026-11-02 00:00:00',
            'endDate' => '2027-03-31 23:59:59',
        ]);

        $this->assertCount(1, $this->updates, 'One update statement.');
        $written = $this->updates[0];

        // Columns the payload leaves out aren't written at all, so they keep their values
        // (also a NULL, and also a value another request changed in the meantime).
        foreach (['setting', 'parent', 'assignedTo', 'kpi', 'milestoneId', 'data', 'tags'] as $column) {
            $this->assertArrayNotHasKey($column, $written, "$column must not be written.");
        }
        $this->assertSame('Grow revenue faster', $written['title']);
        $this->assertArrayHasKey('modified', $written);
    }

    public function test_columns_in_the_payload_are_written_as_sent(): void
    {
        $repo = $this->repo($this->storedGoal());

        $repo->editCanvasItem([
            'itemId' => 5,
            'title' => 'Grow revenue faster',
            'description' => 'Weekly revenue',
            'status' => 'status_atrisk',
            'setting' => '',
            'kpi' => '',
        ]);

        $written = $this->updates[0];

        $this->assertSame('Grow revenue faster', $written['title']);
        $this->assertSame('Weekly revenue', $written['description']);
        $this->assertSame('status_atrisk', $written['status']);
        $this->assertSame('', $written['setting'], 'A field the caller sends empty is still cleared.');
        $this->assertSame('', $written['kpi']);
    }

    public function test_a_left_out_current_value_does_not_add_a_history_row(): void
    {
        $repo = $this->repo($this->storedGoal());

        $repo->editCanvasItem(['itemId' => 5, 'title' => 'Grow revenue faster']);

        $this->assertArrayNotHasKey('currentValue', $this->updates[0]);
        $this->assertSame([], $this->history);
    }

    public function test_a_blank_field_is_stored_as_an_empty_string(): void
    {
        $repo = $this->repo($this->storedGoal());

        // A blank input reaches the repository as null.
        $repo->editCanvasItem(['itemId' => 5, 'title' => 'Grow revenue', 'description' => null, 'status' => null]);

        $this->assertSame('', $this->updates[0]['description']);
        $this->assertSame('', $this->updates[0]['status']);
    }
}

<?php

namespace Unit\app\Domain\Blueprints\Repositories;

use Illuminate\Database\SQLiteConnection;
use Leantime\Core\Db\DatabaseHelper;
use Leantime\Core\Db\Db;
use Leantime\Core\Language;
use Leantime\Domain\Blueprints\Repositories\Blueprints as BlueprintsRepository;
use Leantime\Domain\Goalcanvas\Repositories\Goalcanvas;
use Leantime\Domain\Tickets\Repositories\Tickets;
use Unit\TestCase;

/**
 * Blueprints::addCanvasItems() against a real (SQLite) database: all items are saved in the
 * order given, or, when one insert fails, none.
 */
final class AddCanvasItemsTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private SQLiteConnection $connection;

    private function repository(bool $goals = false): BlueprintsRepository
    {
        $this->connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $columns = ['title', 'assumptions', 'data', 'conclusion', 'author', 'created', 'modified', 'canvasId', 'status', 'relates', 'milestoneId', 'kpi', 'data1', 'startDate', 'endDate', 'setting', 'metricType', 'impact', 'effort', 'probability', 'action', 'assignedTo', 'startValue', 'currentValue', 'endValue', 'parent', 'tags', 'why_this_matters', 'starting_picture'];
        // box is NOT NULL, as an item always has one: an item without it fails to insert.
        $this->connection->statement('CREATE TABLE zp_canvas_items (id INTEGER PRIMARY KEY, description TEXT, box TEXT NOT NULL, '.implode(', ', array_map(fn (string $column): string => $column.' TEXT NULL', $columns)).')');

        $db = $this->make(Db::class, ['getConnection' => fn (): SQLiteConnection => $this->connection]);

        [$tickets, $helper] = [$this->make(Tickets::class), $this->make(DatabaseHelper::class)];

        return $goals
            ? new Goalcanvas($db, $this->make(Language::class), $tickets, $helper)
            : new BlueprintsRepository($db, $tickets, $helper);
    }

    /**
     * @return array<string, mixed>
     */
    private static function item(string $description, ?string $box = 'strengths'): array
    {
        return ['description' => $description, 'box' => $box, 'author' => 3, 'canvasId' => 12];
    }

    public function test_items_are_saved_in_the_order_given(): void
    {
        $repo = $this->repository();

        $ids = $repo->addCanvasItems([self::item('First'), self::item('Second'), self::item('Third')]);

        $this->assertCount(3, $ids);
        $this->assertSame(
            ['First', 'Second', 'Third'],
            array_map(fn (int $id) => $this->connection->table('zp_canvas_items')->where('id', $id)->value('description'), $ids),
            'each id belongs to the item at its place',
        );
        $this->assertSame($ids, array_values(array_unique($ids)));
    }

    public function test_a_failing_insert_saves_none(): void
    {
        $repo = $this->repository();

        try {
            $repo->addCanvasItems([self::item('First'), self::item('No box', null), self::item('Third')]);
            $this->fail('Expected the insert without a box to fail');
        } catch (\Illuminate\Database\QueryException) {
        }

        $this->assertSame(0, $this->connection->table('zp_canvas_items')->count(), 'the first item is rolled back too');
    }

    /** MySQL stores '' as 0 in a number column, so only null leaves it empty. */
    public function test_null_numbers_stay_empty_and_missing_ones_are_stored_as_before(): void
    {
        $repo = $this->repository();

        [$empty, $missing] = $repo->addCanvasItems([
            ['impact' => null, 'currentValue' => null, 'endValue' => null] + self::item('Empty'),
            self::item('Missing'),
        ]);

        $this->assertSame([null, null, null], $this->numbers($empty));
        $this->assertSame(['', '', ''], $this->numbers($missing));
    }

    public function test_goals_store_null_numbers_as_before(): void
    {
        $repo = $this->repository(goals: true);

        $id = (int) $repo->addCanvasItem(['impact' => null, 'currentValue' => null, 'endValue' => null] + self::item('Goal', 'goal'));

        $this->assertSame(['', '', ''], $this->numbers($id));
    }

    /** @return list<?string> */
    private function numbers(int $id): array
    {
        $row = $this->connection->table('zp_canvas_items')->find($id);

        return [$row->impact, $row->currentValue, $row->endValue];
    }
}

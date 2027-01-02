<?php

namespace Unit\app\Domain\Blueprints\Repositories;

use Illuminate\Database\SQLiteConnection;
use Leantime\Domain\Blueprints\Repositories\Blueprints;
use Unit\TestCase;

/**
 * A board item's window shows a few of the item's columns. Saving it must keep the others.
 */
final class EditCanvasItemKeepsColumnsTest extends TestCase
{
    /** Every column a save can write, with a value that isn't its default. */
    private const STORED = [
        'title' => 'Short title', 'description' => 'Fast support', 'assumptions' => 'People call', 'data' => 'Survey',
        'conclusion' => 'Hire', 'status' => 'status_valid', 'relates' => 'relates_none', 'milestoneId' => '101', 'kpi' => 12,
        'data1' => 'Note', 'startDate' => '2026-11-02 00:00:00', 'endDate' => '2027-03-31 23:59:59', 'setting' => 'linkonly',
        'metricType' => 'number', 'startValue' => 1.5, 'currentValue' => 22.5, 'endValue' => 100.25, 'impact' => 2, 'effort' => 3,
        'probability' => 4, 'action' => 'Call', 'assignedTo' => 5, 'parent' => 9, 'tags' => 'grant',
    ];

    private SQLiteConnection $db;

    private Blueprints $repository;

    protected function setUp(): void
    {
        parent::setUp();

        $this->db = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $columns = implode(', ', array_map(static fn (string $column): string => '"'.$column.'"', array_keys(self::STORED)));
        $this->db->statement('CREATE TABLE zp_canvas_items (id INTEGER PRIMARY KEY, canvasId INTEGER, box TEXT, modified TEXT, '.$columns.')');
        $this->db->table('zp_canvas_items')->insert([['id' => 5, 'canvasId' => 2] + self::STORED, ['id' => 6, 'canvasId' => 2] + self::STORED]);

        $this->repository = (new \ReflectionClass(Blueprints::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Blueprints::class, 'connection'))->setValue($this->repository, $this->db);
    }

    public function test_columns_the_window_does_not_send_keep_their_values(): void
    {
        $sent = ['description' => 'Faster support', 'status' => 'status_hold', 'relates' => '', 'assumptions' => '', 'data' => 'New survey', 'conclusion' => 'Train', 'milestoneId' => '102'];

        $this->repository->editCanvasItem($sent + ['itemId' => 5, 'id' => 5, 'box' => 'swot_threats', 'author' => 1, 'canvasId' => 99, 'dependentMilstone' => '']);

        $this->assertEquals($sent + self::STORED, $this->stored(5), 'Sent columns are written, all others stay.');
        $this->assertEquals(self::STORED, $this->stored(6), 'Another item is left alone.');
        $row = $this->db->table('zp_canvas_items')->find(5);
        $this->assertNotEmpty($row->modified);
        $this->assertSame(2, (int) $row->canvasId, 'A save never moves the item to another board.');
    }

    public function test_a_field_sent_blank_is_cleared(): void
    {
        // A blank input reaches the repository as null.
        $this->repository->editCanvasItem(['itemId' => 5, 'description' => 'Fast support', 'conclusion' => null, 'data' => '']);

        $this->assertSame('', $this->stored(5)['conclusion']);
        $this->assertSame('', $this->stored(5)['data']);
    }

    /** @return array<string, mixed> */
    private function stored(int $id): array
    {
        return array_intersect_key((array) $this->db->table('zp_canvas_items')->find($id), self::STORED);
    }
}

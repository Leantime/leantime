<?php

namespace Unit\app\Domain\Blueprints\Repositories;

use Codeception\Test\Feature\Stub;
use Illuminate\Database\SQLiteConnection;
use Leantime\Core\Db\DatabaseHelper;
use Leantime\Domain\Blueprints\Repositories\Blueprints as BlueprintsRepository;
use Unit\TestCase;

/**
 * Copying a board and merging one board into another, against a real (SQLite) database: every item
 * arrives with its content, and the source board keeps its own.
 */
final class CopyBoardItemsTest extends TestCase
{
    use Stub;

    private SQLiteConnection $connection;

    private function repository(): BlueprintsRepository
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->sqliteCreateFunction('NOW', fn (): string => '2026-12-22 10:00:00', 0);
        $this->connection = new SQLiteConnection($pdo);
        $columns = ['title', 'description', 'assumptions', 'data', 'conclusion', 'box', 'author', 'created', 'modified', 'canvasId', 'status', 'relates', 'milestoneId', 'kpi', 'data1', 'startDate', 'endDate', 'setting', 'metricType', 'impact', 'effort', 'probability', 'action', 'assignedTo', 'startValue', 'currentValue', 'endValue'];
        $this->connection->statement('CREATE TABLE zp_canvas_items (id INTEGER PRIMARY KEY, sortindex INTEGER NULL, '.implode(', ', array_map(fn (string $column): string => $column.' TEXT NULL', $columns)).')');
        $this->connection->table('zp_canvas_items')->insert([
            ['title' => 'Strong team', 'box' => 'swot_strengths', 'canvasId' => 12, 'author' => 3, 'status' => 'valid', 'milestoneId' => '9', 'data1' => 'Notes', 'currentValue' => '4', 'endValue' => '10'],
            ['title' => 'New rules', 'box' => 'swot_risks', 'canvasId' => 12, 'author' => 4, 'status' => 'draft', 'milestoneId' => '', 'data1' => null, 'currentValue' => null, 'endValue' => null],
            ['title' => 'Already there', 'box' => 'swot_risks', 'canvasId' => 20, 'author' => 4, 'status' => 'draft', 'milestoneId' => '', 'data1' => null, 'currentValue' => null, 'endValue' => null],
        ]);

        return $this->make(BlueprintsRepository::class, [
            'connection' => $this->connection,
            'dbHelper' => new DatabaseHelper($this->connection),
            'addCanvas' => fn (): string => '30',
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function items(int $canvasId): array
    {
        return $this->connection->table('zp_canvas_items')->where('canvasId', $canvasId)->orderBy('id')
            ->get(['title', 'box', 'author', 'status', 'milestoneId', 'data1', 'currentValue', 'endValue'])
            ->map(fn (object $row): array => array_values((array) $row))->all();
    }

    public function test_a_copied_board_has_every_item_with_its_content(): void
    {
        $newBoard = $this->repository()->copyCanvas(2, 12, 3, 'Copy', 'swotcanvas');

        $this->assertSame(30, $newBoard);
        $this->assertSame([
            ['New rules', 'swot_risks', '4', 'draft', '', null, null, null],
            ['Strong team', 'swot_strengths', '3', 'valid', '', 'Notes', '4', '10'],
        ], $this->items(30), 'without the milestone');
        $this->assertCount(2, $this->items(12), 'the source board keeps its items');
    }

    public function test_merging_adds_the_items_to_the_ones_already_there(): void
    {
        $this->assertTrue($this->repository()->mergeCanvas(20, 12));

        $this->assertSame(['Already there', 'New rules', 'Strong team'], array_column($this->items(20), 0));
        $this->assertCount(2, $this->items(12));
    }

    public function test_items_people_reordered_keep_their_order(): void
    {
        $repository = $this->repository();
        $this->connection->table('zp_canvas_items')->where('title', 'Already there')->update(['sortindex' => 5]);
        // Same box, and the item added last comes first.
        $this->connection->table('zp_canvas_items')->where('title', 'Strong team')->update(['sortindex' => 2]);
        $this->connection->table('zp_canvas_items')->where('title', 'New rules')->update(['sortindex' => 1]);
        $titles = fn (int $canvasId) => $this->connection->table('zp_canvas_items')->where('canvasId', $canvasId)->orderBy('sortindex')->pluck('title')->all();

        $repository->copyCanvas(2, 12, 3, 'Copy', 'swotcanvas');
        $repository->mergeCanvas(20, 12);

        $this->assertSame(['New rules', 'Strong team'], $titles(30));
        $this->assertSame(['Already there', 'New rules', 'Strong team'], $titles(20), 'after the items already there');
    }

    public function test_merged_items_go_last_when_nobody_moved_any_item(): void
    {
        $repository = $this->repository();
        $this->connection->table('zp_canvas_items')->insert([['title' => 'Also there', 'box' => 'swot_risks', 'canvasId' => 20], ['title' => 'Newer risk', 'box' => 'swot_risks', 'canvasId' => 12]]);

        $repository->mergeCanvas(20, 12);

        $risks = $this->connection->table('zp_canvas_items')->where('canvasId', 20)->where('box', 'swot_risks')->orderBy('sortindex')->get(['title', 'sortindex']);
        $this->assertSame(['Already there', 'Also there', 'New rules', 'Newer risk'], $risks->pluck('title')->all());
        $this->assertNotContains(null, $risks->pluck('sortindex')->all(), 'every item has a position, so each database sorts them the same');
        $this->assertSame([null, null, null], $this->connection->table('zp_canvas_items')->where('canvasId', 12)->pluck('sortindex')->all(), 'the source board stays as it was');
    }
}

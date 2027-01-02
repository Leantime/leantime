<?php

namespace Unit\app\Domain\Tickets\Repositories;

use Illuminate\Database\SQLiteConnection;
use Leantime\Domain\Tickets\Repositories\Tickets;
use Unit\TestCase;

/**
 * Where a dragged card goes when the page shows only part of the column: a long column loads in
 * parts, and a filter or a lane hides cards. The cards that aren't on the page keep their order.
 *
 * Runs against a real in-memory SQLite database.
 */
final class MakeRoomInKanbanColumnTest extends TestCase
{
    private const PROJECT = 7;

    private const DOING = 4;

    private SQLiteConnection $connection;

    private Tickets $tickets;

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $this->connection->statement('CREATE TABLE zp_tickets (id INTEGER PRIMARY KEY, projectId INTEGER, status INTEGER, kanbanSortIndex INTEGER)');

        $this->tickets = (new \ReflectionClass(Tickets::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Tickets::class, 'connection'))->setValue($this->tickets, $this->connection);
    }

    /** @param array<int, int|null> $indexes card id => kanbanSortIndex */
    private function column(array $indexes, int $status = self::DOING, int $project = self::PROJECT): void
    {
        foreach ($indexes as $id => $index) {
            $this->connection->table('zp_tickets')->insert(['id' => $id, 'projectId' => $project, 'status' => $status, 'kanbanSortIndex' => $index]);
        }
    }

    /**
     * Drops the card, saves its index as the service does, and returns the column as the board shows it.
     *
     * @return int[]
     */
    private function drop(int $card, array $above, array $below): array
    {
        $index = $this->tickets->makeRoomInKanbanColumn($card, self::PROJECT, self::DOING, $above, $below);
        $this->connection->table('zp_tickets')->where('id', $card)->update(['status' => self::DOING, 'kanbanSortIndex' => $index]);

        return $this->connection->table('zp_tickets')
            ->where('projectId', self::PROJECT)->where('status', self::DOING)
            ->orderBy('kanbanSortIndex')->orderByDesc('id')->pluck('id')->all();
    }

    public function test_cards_that_are_not_loaded_stay_below_the_loaded_ones(): void
    {
        // The page has 1 and 2 of six cards; 9 comes from another column.
        $this->column([1 => 0, 2 => 1, 3 => 2, 4 => 3, 5 => 4, 6 => 5]);
        $this->column([9 => 0], status: 3);

        $this->assertSame([1, 9, 2, 3, 4, 5, 6], $this->drop(9, above: [1], below: [2]));
    }

    public function test_a_card_dropped_last_on_the_page_goes_before_the_cards_that_are_not_loaded(): void
    {
        $this->column([1 => 0, 2 => 100, 3 => 200, 4 => 300]);
        $this->column([9 => 0], status: 3);

        $this->assertSame([1, 2, 9, 3, 4], $this->drop(9, above: [1, 2], below: []));
    }

    public function test_a_card_can_move_within_a_partly_loaded_column(): void
    {
        $this->column([1 => 0, 2 => 100, 3 => 200, 4 => 300, 5 => 400]);

        $this->assertSame([2, 3, 1, 4, 5], $this->drop(1, above: [2, 3], below: []));
        $this->assertSame([3, 2, 1, 4, 5], $this->drop(3, above: [], below: [2, 1]));
    }

    public function test_cards_that_were_never_sorted_keep_the_order_the_board_shows(): void
    {
        // Same index: the board shows the newest first (5, 4, 3, 2, 1).
        $this->column([1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0]);
        $this->column([9 => 0], status: 3);

        $this->assertSame([5, 4, 9, 3, 2, 1], $this->drop(9, above: [5, 4], below: [3]));
    }

    public function test_cards_without_an_index_keep_their_order(): void
    {
        $this->column([1 => null, 2 => null, 3 => 100, 4 => 200]);
        $this->column([9 => 0], status: 3);

        $this->assertSame([2, 9, 1, 3, 4], $this->drop(9, above: [2], below: [1, 3]));
    }

    public function test_only_the_dragged_card_is_written_when_there_is_room(): void
    {
        $this->column([1 => 100, 2 => 200, 3 => 300]);
        $this->column([9 => 0], status: 3);

        $this->assertSame([1, 9, 2, 3], $this->drop(9, above: [1], below: [2]));
        $this->assertSame([1 => 100, 2 => 200, 3 => 300, 9 => 150], $this->connection->table('zp_tickets')->pluck('kanbanSortIndex', 'id')->all());
    }

    public function test_a_neighbour_that_left_the_column_is_skipped(): void
    {
        // Another tab moved 2 to a different column; this page still shows it above the drop.
        $this->column([1 => 100, 3 => 300, 4 => 400]);
        $this->column([2 => 200, 9 => 0], status: 3);

        $this->assertSame([1, 9, 3, 4], $this->drop(9, above: [1, 2], below: [3]));
    }

    public function test_an_empty_column_and_a_column_whose_cards_are_all_hidden(): void
    {
        $this->column([8 => 0, 9 => 0], status: 3);

        $this->assertSame([9], $this->drop(9, above: [], below: []));
        // 9 isn't on the page (a filter hides it): the card goes to the top.
        $this->assertSame([8, 9], $this->drop(8, above: [], below: []));
    }

    public function test_other_columns_and_projects_are_not_renumbered(): void
    {
        $this->column([1 => 0, 2 => 0]);
        $this->column([3 => 5, 9 => 0], status: 3);
        $this->column([4 => 6], project: 8);

        $this->drop(9, above: [2], below: [1]);

        $this->assertSame(5, $this->connection->table('zp_tickets')->where('id', 3)->value('kanbanSortIndex'));
        $this->assertSame(6, $this->connection->table('zp_tickets')->where('id', 4)->value('kanbanSortIndex'));
    }

    public function test_many_drops_in_one_place_keep_every_card_in_order(): void
    {
        $this->column(array_fill_keys(range(1, 600), 0));
        $this->column(array_fill_keys(range(1001, 1020), 0), status: 3);

        $expected = range(600, 1);
        foreach (range(1001, 1020) as $card) {
            array_splice($expected, 1, 0, [$card]);
            $this->assertSame($expected, $this->drop($card, above: [600], below: [$expected[2]]));
        }
    }
}

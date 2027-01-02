<?php

namespace Unit\app\Domain\Tickets\Support;

use Leantime\Domain\Tickets\Support\KanbanCells;
use Unit\TestCase;

final class KanbanCellsTest extends TestCase
{
    public function test_to_dos_go_to_their_lane_and_column_in_order(): void
    {
        $lanes = [
            'a' => ['items' => [['id' => 1, 'status' => 3], ['id' => 2, 'status' => '0'], ['id' => 3, 'status' => 3]]],
            'b' => ['items' => [['id' => 4, 'status' => 9]]],
        ];

        $cells = KanbanCells::fromLanes($lanes, [3, 0]);

        $this->assertSame([1, 3], array_column($cells['a'][3], 'id'));
        $this->assertSame([2], array_column($cells['a'][0], 'id'));
        $this->assertSame([3 => [], 0 => []], $cells['b'], 'a status without a column is not on the board');
    }

    public function test_the_program_board_places_to_dos_by_their_kind_of_status(): void
    {
        $cells = KanbanCells::fromLanes([['items' => [['id' => 1, 'status' => 3, 'statusType' => 'new']]]], ['new', 'done'], 'statusType');

        $this->assertSame([1], array_column($cells[0]['new'], 'id'));
    }

    public function test_many_lanes_start_with_fewer_cards_each(): void
    {
        $column = fn (int $cards): array => array_fill(0, $cards, []);

        $this->assertSame(KanbanCells::FIRST_CARDS, KanbanCells::firstCards([[$column(400), $column(2), $column(900)]]));
        // 30 long cells: 5 cards each.
        $this->assertSame(5, KanbanCells::firstCards(array_fill(0, 6, array_fill(0, 5, $column(50)))));
        // Lanes that are small anyway don't make the long ones shorter.
        $this->assertSame(KanbanCells::FIRST_CARDS, KanbanCells::firstCards(array_fill(0, 30, [$column(1), $column(2)])));
        $this->assertSame(KanbanCells::MIN_FIRST_CARDS, KanbanCells::firstCards(array_fill(0, 200, [$column(50)])));
        $this->assertSame(KanbanCells::FIRST_CARDS, KanbanCells::firstCards([]));
    }
}

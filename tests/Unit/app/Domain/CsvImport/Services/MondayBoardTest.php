<?php

namespace Unit\app\Domain\CsvImport\Services;

use Leantime\Domain\CsvImport\Services\MondayBoard;
use Unit\TestCase;

/**
 * A monday.com board export read as one table: groups, repeated headings, subitems, summaries.
 */
class MondayBoardTest extends TestCase
{
    /** A board as monday.com writes it, cleaned (no empty cells or rows), by sheet row number. */
    private function board(): array
    {
        return [
            1 => [0 => 'Garden club'],
            2 => [0 => "Volunteers: 12\nBudget: 400"],
            4 => [0 => 'Spring'],
            5 => [0 => 'Name', 1 => 'Subitems', 2 => 'Person', 3 => 'Status', 4 => 'Date'],
            6 => [0 => 'Fix the fence', 1 => 'Buy posts,Pick a colour', 2 => 'Sam Rivera', 3 => 'Working on it', 4 => '2027-03-01'],
            7 => [0 => 'Subitems', 1 => 'Name', 2 => 'Owner', 3 => 'Status', 4 => 'Due'],
            8 => [1 => 'Buy posts', 2 => 'Priya Nair', 3 => 'Done'],
            9 => [1 => 'Pick a colour', 4 => '2027-02-20'],
            10 => [0 => 'Order seeds'],
            11 => [4 => '2027-03-01 to 2027-03-01'],
            14 => [0 => 'Summer'],
            15 => [0 => 'Name', 1 => 'Subitems', 2 => 'Person', 3 => 'Status', 4 => 'Date'],
            16 => [0 => 'Harvest party', 2 => 'Ada Park', 3 => 'Stuck'],
        ];
    }

    public function test_a_board_is_recognised_and_a_plain_table_is_not(): void
    {
        $this->assertTrue(MondayBoard::isBoard($this->board()));
        $this->assertFalse(MondayBoard::isBoard([1 => [0 => 'Name', 1 => 'Subitems'], 2 => [0 => 'Fix the fence']]), 'no board or group above the headings');
        $this->assertFalse(MondayBoard::isBoard([1 => [0 => 'Plan name: Website'], 2 => [0 => 'Exported 2026-12-01'], 3 => [0 => 'Title', 1 => 'Due'], 4 => [0 => 'A', 1 => 'B']]), 'a title above a table isn\'t a board');
        $this->assertTrue(MondayBoard::isBoard([1 => [0 => 'Board'], 2 => [0 => 'Group A'], 3 => [0 => 'Name', 1 => 'Status'], 4 => [0 => 'A'], 6 => [0 => 'Group B'], 7 => [0 => 'Name', 1 => 'Status']]), 'headings that come again for another group');
    }

    public function test_groups_subitems_and_summaries_become_one_table(): void
    {
        $table = MondayBoard::table($this->board());

        $this->assertSame([0 => 'Name', 1 => 'Subitems', 2 => 'Person', 3 => 'Status', 4 => 'Date', 5 => 'Due', 6 => 'Group', 7 => 'Board', 8 => 'Parent item'], $table[5], 'the subitems\' own columns after the board\'s; Owner is the board\'s Person');
        $this->assertSame([5, 6, 8, 9, 10, 16], array_keys($table), 'heading, group and summary rows are left out; rows keep their sheet row');
        $this->assertSame(['Fix the fence', 'Spring', 'Garden club'], [$table[6][0], $table[6][6], $table[6][7]]);
        $this->assertArrayNotHasKey(8, $table[6], 'an item has no parent');
        $this->assertSame([0 => 'Buy posts', 2 => 'Priya Nair', 3 => 'Done', 6 => 'Spring', 7 => 'Garden club', 8 => 'Fix the fence'], $table[8], 'a subitem fills the board\'s columns of the same name or kind');
        $this->assertSame([0 => 'Pick a colour', 5 => '2027-02-20', 6 => 'Spring', 7 => 'Garden club', 8 => 'Fix the fence'], $table[9], '"Due" isn\'t one of the usual names: a column of its own');
        $this->assertSame([0 => 'Order seeds', 6 => 'Spring', 7 => 'Garden club'], $table[10], 'an item with only a name');
        $this->assertSame(['Harvest party', 'Summer'], [$table[16][0], $table[16][6]]);
    }
}

<?php

namespace Unit\app\Domain\CsvImport\Services;

use Leantime\Core\Language;
use Leantime\Domain\CsvImport\Services\MondayBoard;
use Leantime\Domain\CsvImport\Services\TableBuilder;
use Unit\TestCase;

/**
 * A monday.com board export read as one table: groups, repeated headings, subitems, summaries.
 */
final class MondayBoardTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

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

    public function test_a_tracker_with_sections_or_a_report_is_not_read_as_a_board(): void
    {
        // Title, note, sections with the heading repeated, but no Subitems and not monday's item column.
        $tracker = [1 => [0 => 'Team tracker'], 2 => [0 => 'Updated weekly'], 3 => [0 => 'Owner', 1 => 'Task'], 4 => [0 => 'Ada', 1 => 'Plan'], 5 => [0 => 'Phase 2'], 6 => [0 => 'Owner', 1 => 'Task']];
        $this->assertFalse(MondayBoard::isBoard($tracker));
        // A report that repeats its headings, not right after a group's name.
        $report = [1 => [0 => 'Report'], 2 => [0 => 'Q1'], 3 => [0 => 'Name', 1 => 'Hours'], 4 => [0 => 'Ada', 1 => '3'], 5 => [0 => 'Name', 1 => 'Hours']];
        $this->assertFalse(MondayBoard::isBoard($report));
    }

    public function test_a_renamed_item_column_still_gets_the_subitem_names(): void
    {
        $grid = [
            1 => [0 => 'Labels'], 2 => [0 => 'New designs'],
            3 => [0 => 'Label SKU', 1 => 'Subitems', 2 => 'Designer'],
            4 => [0 => 'CL3860', 1 => 'Proof', 2 => 'Sam Rivera', 5 => 'a note'],
            5 => [0 => 'Subitems', 1 => 'Name', 2 => 'Owner'],
            6 => [1 => 'Proof', 2 => 'Priya Nair'],
        ];

        $table = MondayBoard::table($grid);

        $this->assertSame([0 => 'Label SKU', 1 => 'Subitems', 2 => 'Designer', 6 => 'Owner', 7 => 'Group', 8 => 'Board', 9 => 'Parent item'], $table[3], 'no second Name column; new columns after a note right of the headings');
        $this->assertSame('a note', $table[4][5]);
        $this->assertSame([0 => 'Proof', 6 => 'Priya Nair', 7 => 'New designs', 8 => 'Labels', 9 => 'CL3860'], $table[6], '"Designer" isn\'t a usual person name: Owner is a column of its own');
    }

    public function test_a_subitem_column_named_like_the_renamed_item_column_keeps_the_subitem_name(): void
    {
        $grid = [
            1 => [0 => 'Labels'], 2 => [0 => 'New designs'],
            3 => [0 => 'Label SKU', 1 => 'Subitems'],
            4 => [0 => 'CL3860', 1 => 'Proof'],
            5 => [0 => 'Subitems', 1 => 'Name', 2 => 'Label SKU'],
            6 => [1 => 'Proof', 2 => 'CL3860-proof'],
        ];

        $table = MondayBoard::table($grid);

        $this->assertSame('Proof', $table[6][0], 'the subitem\'s name stays in the item column');
        $this->assertSame('CL3860-proof', $table[6][array_search('Label SKU', array_slice($table[3], 1, null, true), true)], 'its own Label SKU gets a column of its own');
    }

    public function test_a_column_named_like_an_added_one_with_invisible_characters_is_renamed_too(): void
    {
        $table = MondayBoard::table([
            1 => [0 => 'Garden club'], 2 => [0 => 'Spring'],
            3 => [0 => 'Name', 1 => 'Subitems', 2 => "Parent\u{00A0}item", 3 => "Bo\u{200B}ard"],
            4 => [0 => 'Fix the fence', 2 => 'Something else', 3 => 'Wood'],
        ]);

        $this->assertSame(['Name', 'Subitems', 'Parent item (column)', 'Board (column)', 'Group', 'Board', 'Parent item'], array_values($table[3]));
    }

    public function test_subitems_with_the_other_item_id_heading_fill_the_items_id_column(): void
    {
        $grid = [
            1 => [0 => 'Garden club'], 2 => [0 => 'Spring'],
            3 => [0 => 'Name', 1 => 'Subitems', 2 => 'Item ID (auto generated)'],
            4 => [0 => 'Fix the fence', 1 => 'Buy posts', 2 => '101'],
            5 => [0 => 'Subitems', 1 => 'Name', 2 => 'Item ID'],
            6 => [1 => 'Buy posts', 2 => '102'],
        ];

        $table = MondayBoard::table($grid);

        $this->assertNotContains('Item ID', $table[3], 'one ID column');
        $this->assertSame(['101', '102'], [$table[4][2], $table[6][2]]);
    }

    public function test_a_subitem_cell_right_of_its_last_heading_is_kept(): void
    {
        $grid = [
            1 => [0 => 'Garden club'], 2 => [0 => 'Spring'],
            3 => [0 => 'Name', 1 => 'Subitems', 2 => 'Person', 3 => 'Status', 4 => 'Date'],
            4 => [0 => 'Fix the fence', 1 => 'Buy posts', 2 => 'Sam Rivera'],
            5 => [0 => 'Subitems', 1 => 'Name', 2 => 'Owner'],
            6 => [1 => 'Buy posts', 2 => 'Priya Nair', 3 => 'ask for a discount', 5 => 'by Friday'],
        ];

        $table = MondayBoard::table($grid);

        $this->assertSame('Buy posts', $table[6][0]);
        $this->assertSame('by Friday', $table[6][5], 'no board heading there: the same column, as an item\'s note');
        $noteColumn = array_search('ask for a discount', $table[6], true);
        $this->assertNotFalse($noteColumn, 'under the board\'s Status heading: a column of its own');
        $this->assertNotSame(3, $noteColumn);
        $this->assertArrayNotHasKey($noteColumn, $table[3], 'a note has no heading, as an item\'s note');
    }

    public function test_an_item_wider_than_the_board_headings_is_not_taken_for_them(): void
    {
        $grid = [
            1 => [0 => 'Garden club'], 2 => [0 => 'Spring'],
            3 => [0 => 'Name', 1 => 'Subitems'],
            4 => [0 => 'Fix the fence', 2 => 'posts', 3 => 'paint', 4 => 'nails', 5 => 'gate', 6 => 'hinges', 7 => 'lock'],
            5 => [0 => 'Order seeds'],
        ];
        $language = $this->make(Language::class, ['__' => fn (string $index): string => $index]);

        $table = (new TableBuilder($language))->build($grid, 'xlsx');

        $this->assertSame('Name', $table->headers[0], 'the board\'s heading row, not its widest item');
        $this->assertSame(['Fix the fence', 'Order seeds'], array_column($table->rows, 'Name'));
    }

    public function test_a_row_without_a_name_is_kept_unless_it_ends_a_group(): void
    {
        $grid = [
            1 => [0 => 'Board'], 2 => [0 => 'Spring'], 3 => [0 => 'Name', 1 => 'Subitems', 2 => 'Status'],
            4 => [0 => 'Fix the fence', 2 => 'Done'],
            5 => [2 => 'Stuck'],
            6 => [0 => 'Order seeds'],
            7 => [2 => '1 of 2 done'],
        ];

        $table = MondayBoard::table($grid);

        $this->assertSame([2 => 'Stuck', 3 => 'Spring', 4 => 'Board'], $table[5], 'in the middle of a group: kept, the check step says its name is missing');
        $this->assertArrayNotHasKey(7, $table, 'the summary at the end');
    }

    public function test_a_board_column_named_like_an_added_one_keeps_its_values(): void
    {
        $grid = [1 => [0 => 'Sites'], 2 => [0 => 'North'], 3 => [0 => 'Name', 1 => 'Subitems', 2 => 'Board', 3 => 'Parent item'], 4 => [0 => 'Fence', 2 => 'Plywood', 3 => 'Garden']];

        $table = MondayBoard::table($grid);

        $this->assertSame([0 => 'Name', 1 => 'Subitems', 2 => 'Board (column)', 3 => 'Parent item (column)', 4 => 'Group', 5 => 'Board', 6 => 'Parent item'], $table[3]);
        $this->assertSame([0 => 'Fence', 2 => 'Plywood', 3 => 'Garden', 4 => 'North', 5 => 'Sites'], $table[4], 'the board is the board, not the column\'s value');
    }

    public function test_repeated_subitem_headings_unnamed_subitems_and_an_item_called_subitems(): void
    {
        $grid = [
            1 => [0 => 'Board'], 2 => [0 => 'Spring'], 3 => [0 => 'Name', 1 => 'Subitems', 2 => 'Status'],
            4 => [0 => 'Fix the fence'],
            5 => [0 => 'Subitems', 1 => 'Name', 2 => 'Status', 3 => 'Status'],
            6 => [3 => 'Waiting'],
            7 => [1 => 'Buy posts', 2 => 'Done', 3 => 'Paid'],
            // An item that is called "Subitems", followed by another item: not a heading.
            8 => [0 => 'Subitems', 1 => 'Buy posts', 2 => 'Done'],
            9 => [0 => 'Order seeds'],
        ];

        $table = MondayBoard::table($grid);

        $this->assertSame([0 => 'Name', 1 => 'Subitems', 2 => 'Status', 4 => 'Status', 5 => 'Group', 6 => 'Board', 7 => 'Parent item'], $table[3], 'the second Status gets a column of its own');
        $this->assertSame([4 => 'Waiting', 5 => 'Spring', 6 => 'Board', 7 => 'Fix the fence'], $table[6], 'a subitem without a name is kept as a subitem');
        $this->assertSame([0 => 'Buy posts', 2 => 'Done', 4 => 'Paid', 5 => 'Spring', 6 => 'Board', 7 => 'Fix the fence'], $table[7], 'and the next one still is one');
        $this->assertSame([0 => 'Subitems', 1 => 'Buy posts', 2 => 'Done', 5 => 'Spring', 6 => 'Board'], $table[8]);
        $this->assertArrayHasKey(9, $table);
    }

    public function test_subitem_columns_of_the_same_kind_and_added_names_keep_their_own_columns(): void
    {
        $grid = [
            1 => [0 => 'Sites'], 2 => [0 => 'North'],
            3 => [0 => 'Name', 1 => 'Subitems', 2 => 'Person', 3 => 'Board (2)'],
            4 => [0 => 'Fence', 3 => 'Plywood'],
            5 => [0 => 'Subitems', 1 => 'Name', 2 => 'Person', 3 => 'Owner', 4 => 'Board'],
            6 => [1 => 'Posts', 2 => 'Sam Rivera', 3 => 'Priya Nair', 4 => 'Oak'],
        ];

        $table = MondayBoard::table($grid);

        $this->assertSame([0 => 'Name', 1 => 'Subitems', 2 => 'Person', 3 => 'Board (2) (column)', 5 => 'Owner', 6 => 'Board (column)', 7 => 'Group', 8 => 'Board', 9 => 'Parent item'], $table[3]);
        $this->assertSame([0 => 'Posts', 2 => 'Sam Rivera', 5 => 'Priya Nair', 6 => 'Oak', 7 => 'North', 8 => 'Sites', 9 => 'Fence'], $table[6], 'Person fills Person; Owner keeps its own column; the subitems\' Board is no board');
    }
}

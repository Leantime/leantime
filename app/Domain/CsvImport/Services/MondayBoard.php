<?php

namespace Leantime\Domain\CsvImport\Services;

/**
 * Reads a monday.com board export (Excel, or saved as CSV) as one plain table.
 *
 * monday.com writes a board as blocks, not as one table:
 * - the board's name on the first row, sometimes a description below it;
 * - per group: the group's name on a row of its own, then the column headings, then its items;
 * - below an item with subitems: a "Subitems, Name, …" heading row and the subitems, whose first
 *   cell is empty;
 * - between groups: empty rows, and sometimes a summary row (totals and date ranges, no name).
 *
 * The table has the board's columns, the subitems' own columns after them (a subitem column
 * with the same heading as a board column fills that one, as does one of the same kind: the
 * subitems' "Owner" fills the items' "Person"), and three more: Group, Board and
 * Parent item (the item a subitem belongs to, by name). Heading and summary rows are left out;
 * every other row keeps its sheet row number.
 */
class MondayBoard
{
    /** The columns the table adds. */
    public const GROUP = 'Group';

    public const BOARD = 'Board';

    public const PARENT = 'Parent item';

    /**
     * monday.com's usual names for the same kind of column. A subitem column fills the board's
     * column of the same kind when the names differ (subitems' "Owner" fills the items' "Person").
     */
    private const SAME_KIND = [
        ['person', 'people', 'owner', 'assignee'],
        ['date', 'due date', 'deadline'],
        // Its two names for the Item ID column, which Leantime remembers (monday.yaml's key).
        ['item id', 'item id (auto generated)'],
    ];

    /** How many opening rows are searched for the board's first heading row. */
    private const SCAN_ROWS = 30;

    /** Columns only monday.com writes, besides Subitems. */
    private const MONDAY_COLUMNS = ['item id', 'item id (auto generated)', 'creation log', 'last updated'];

    /**
     * Whether cleaned rows are a monday.com board export: at least two rows with one value (the
     * board and a group) before the first heading row, and a heading row that has monday's
     * Subitems column. Without one (a board without subitems), the headings come again for each
     * group, each time right after the group's name, and the first heading is monday's item
     * column (Name, Item) or the board has a column only monday writes. A spreadsheet with a
     * title above a table, or a report that repeats its headings, isn't read as a board.
     *
     * @param  array<int, array<int, string>>  $grid  Cleaned rows by row number, without empty cells.
     */
    public static function isBoard(array $grid): bool
    {
        [$headerRow, $singles] = self::firstHeading($grid);
        if ($headerRow === null || $singles < 2) {
            return false;
        }

        $heading = self::lower($grid[$headerRow]);
        if (in_array('subitems', $heading, true)) {
            return true;
        }
        if (! in_array($heading[0] ?? '', ['name', 'item'], true) && array_intersect($heading, self::MONDAY_COLUMNS) === []) {
            return false;
        }
        $rowNumbers = array_keys($grid);
        $repeats = 0;
        foreach ($rowNumbers as $index => $rowNumber) {
            if ($rowNumber <= $headerRow || self::lower($grid[$rowNumber]) !== $heading) {
                continue;
            }
            $before = $grid[$rowNumbers[$index - 1]];
            if (count($before) !== 1 || ! isset($before[0])) {
                return false;
            }
            $repeats++;
        }

        return $repeats > 0;
    }

    /**
     * The board as one table: its heading row first, then every item and subitem.
     *
     * @param  array<int, array<int, string>>  $grid  Cleaned rows by row number; isBoard() is true for them.
     * @return array<int, array<int, string>> Rows by their sheet row number, the heading row first.
     */
    public static function table(array $grid): array
    {
        [$headerRow] = self::firstHeading($grid);
        $rowNumbers = array_keys($grid);
        $heading = $grid[$headerRow];
        $board = (string) reset($grid)[0];

        // A board or subitem column named like one the table adds ("Board", "Board (2)") keeps
        // its values, as "Board (column)".
        $heading = self::withoutAddedNames($heading);

        // The board's columns by heading and occurrence, so two "Status" columns stay apart.
        $columnOf = [];
        foreach (self::occurrences($heading) as $column => [$name, $occurrence]) {
            $columnOf[$name."\0".$occurrence] = $column;
        }
        // After the widest row, so a note typed right of the last heading keeps its own column.
        $next = max(array_map(fn (array $cells) => max(array_keys($cells)), $grid)) + 1;
        $extra = [];
        // The subitems' own columns by heading and occurrence, the same in every subitem block.
        $extraOf = [];
        // Per subitem heading row: the column each of its columns goes into. Column B is the
        // subitem's name: it goes into the board's item column, whatever that one is called.
        $subitemColumns = [];
        foreach ($rowNumbers as $index => $rowNumber) {
            if ($rowNumber <= $headerRow || ! self::isSubitemHeading($grid, $rowNumbers, $index)) {
                continue;
            }
            $subitemHeading = self::withoutAddedNames($grid[$rowNumber]);
            $occurrences = self::occurrences($subitemHeading);
            // First the columns the board has by name; then one of the same kind goes into the
            // board's column of that kind only when no other subitem column fills it already
            // (Person and Owner both present: Owner keeps a column of its own). A subitem column
            // named like the board's item column keeps its own column too: that one holds the
            // subitem's name.
            $targets = [1 => 0];
            foreach ($occurrences as $column => [$name, $occurrence]) {
                if ($column > 1 && ($columnOf[$name."\0".$occurrence] ?? 0) !== 0) {
                    $targets[$column] = $columnOf[$name."\0".$occurrence];
                }
            }
            foreach ($occurrences as $column => [$name, $occurrence]) {
                if ($column <= 1 || isset($targets[$column])) {
                    continue;
                }
                $sameKind = $occurrence === 1 ? self::sameKindColumn($name, $heading) : null;
                if ($sameKind !== null && ! in_array($sameKind, $targets, true)) {
                    $targets[$column] = $sameKind;

                    continue;
                }
                $key = $name."\0".$occurrence;
                if (! isset($extraOf[$key])) {
                    $extraOf[$key] = $next;
                    $extra[$next++] = $subitemHeading[$column];
                }
                $targets[$column] = $extraOf[$key];
            }
            // A subitem's cell right of its last heading (a note typed there) keeps its value too:
            // in that column when the board has no heading there, as an item's note does, else
            // in a column of its own.
            for ($below = $index + 1; isset($rowNumbers[$below]) && ! isset($grid[$rowNumbers[$below]][0]); $below++) {
                foreach (array_keys($grid[$rowNumbers[$below]]) as $column) {
                    if ($column <= 1 || isset($targets[$column])) {
                        continue;
                    }
                    if (! isset($heading[$column]) && ! in_array($column, $targets, true)) {
                        $targets[$column] = $column;
                    } else {
                        $extraOf["\0".$column] ??= $next++;
                        $targets[$column] = $extraOf["\0".$column];
                    }
                }
            }
            $subitemColumns[$rowNumber] = $targets;
        }
        $groupColumn = $next;
        $boardColumn = $next + 1;
        $parentColumn = $next + 2;

        $table = [$headerRow => $heading + $extra + [$groupColumn => self::GROUP, $boardColumn => self::BOARD, $parentColumn => self::PARENT]];
        $headingKey = self::lower($grid[$headerRow]);
        $group = '';
        $subitems = null;
        $parent = '';
        foreach ($rowNumbers as $index => $rowNumber) {
            $cells = $grid[$rowNumber];
            if ($rowNumber < $headerRow) {
                // The board, its description and the first group: the group is the last one.
                $group = (string) ($cells[0] ?? '');

                continue;
            }
            if ($rowNumber === $headerRow || self::lower($cells) === $headingKey) {
                $subitems = null;

                continue;
            }
            if (self::isGroupRow($grid, $rowNumbers, $index, $headingKey)) {
                $group = $cells[0];
                $subitems = null;

                continue;
            }
            if (isset($subitemColumns[$rowNumber])) {
                $subitems = $subitemColumns[$rowNumber];

                continue;
            }

            // At a group's end: before the next group, the board's headings or the end of the file.
            $nextRow = $rowNumbers[$index + 1] ?? null;
            $atEnd = $nextRow === null || self::lower($grid[$nextRow]) === $headingKey || self::isGroupRow($grid, $rowNumbers, $index + 1, $headingKey);
            $row = [];
            if (! isset($cells[0]) && $subitems !== null) {
                // A summary after the last subitem has no name; a subitem without a name is kept,
                // so the check step says what's missing, and the subitems after it stay subitems.
                if ($atEnd && ! isset($cells[1])) {
                    continue;
                }
                foreach ($cells as $column => $value) {
                    if (isset($subitems[$column])) {
                        $row[$subitems[$column]] = $value;
                    }
                }
                $row[$parentColumn] = $parent;
            } elseif (! isset($cells[0])) {
                // A group's summary row (totals, date ranges) at its end: left out. Elsewhere a
                // row without a name is kept, so the check step says what's missing.
                if ($atEnd) {
                    continue;
                }
                $row = $cells;
            } else {
                $row = $cells;
                $parent = $cells[0];
                $subitems = null;
            }
            if ($group !== '') {
                $row[$groupColumn] = $group;
            }
            $row[$boardColumn] = $board;
            ksort($row);
            $table[$rowNumber] = $row;
        }

        return $table;
    }

    /**
     * A heading row with any heading named like a column the table adds (Group, Board, Parent
     * item, also numbered: "Board (2)") renamed "… (column)", so the added ones stay the only ones.
     * Compared without invisible characters, as the table's headings are cleaned later.
     *
     * @param  array<int, string>  $cells
     * @return array<int, string>
     */
    private static function withoutAddedNames(array $cells): array
    {
        $added = array_map(mb_strtolower(...), [self::GROUP, self::BOARD, self::PARENT]);
        foreach ($cells as $column => $name) {
            $name = TableBuilder::cleanHeading($name);
            $isAdded = in_array(mb_strtolower(Presets::baseHeading($name)), $added, true);
            $cells[$column] = $isAdded ? $name.' (column)' : $name;
        }

        return $cells;
    }

    /**
     * Each heading of a row in lower case with how often it came before, counting itself
     * (status, 1; status, 2), so repeated headings can be told apart.
     *
     * @param  array<int, string>  $cells
     * @return array<int, array{0: string, 1: int}>
     */
    private static function occurrences(array $cells): array
    {
        $seen = [];
        $result = [];
        foreach ($cells as $column => $name) {
            $key = mb_strtolower($name);
            $seen[$key] = ($seen[$key] ?? 0) + 1;
            $result[$column] = [$key, $seen[$key]];
        }

        return $result;
    }

    /**
     * The first heading row (the first row with more than one value among the opening rows)
     * and how many rows with one value come before it.
     *
     * @param  array<int, array<int, string>>  $grid
     * @return array{0: int|null, 1: int}
     */
    private static function firstHeading(array $grid): array
    {
        $singles = 0;
        foreach (array_slice($grid, 0, self::SCAN_ROWS, true) as $rowNumber => $cells) {
            if (count($cells) === 1 && isset($cells[0])) {
                $singles++;

                continue;
            }

            return [(int) $rowNumber, $singles];
        }

        return [null, $singles];
    }

    /**
     * Whether the row at a position is a group's name: one value, with the board's headings on
     * the next row.
     *
     * @param  array<int, array<int, string>>  $grid
     * @param  array<int, int>  $rowNumbers  The grid's row numbers in order.
     * @param  int  $index  The row's position in $rowNumbers.
     * @param  array<int, string>  $headingKey  The board's headings in lower case.
     */
    private static function isGroupRow(array $grid, array $rowNumbers, int $index, array $headingKey): bool
    {
        $cells = isset($rowNumbers[$index]) ? $grid[$rowNumbers[$index]] : [];
        $next = $rowNumbers[$index + 1] ?? null;

        return count($cells) === 1 && isset($cells[0]) && $next !== null && self::lower($grid[$next]) === $headingKey;
    }

    /**
     * The board's column of the same kind as a subitem heading (see SAME_KIND), or null.
     *
     * @param  string  $name  A subitem heading, in lower case.
     * @param  array<int, string>  $heading  The board's heading row.
     */
    private static function sameKindColumn(string $name, array $heading): ?int
    {
        foreach (self::SAME_KIND as $names) {
            if (! in_array($name, $names, true)) {
                continue;
            }
            foreach ($heading as $column => $boardName) {
                if (in_array(mb_strtolower($boardName), $names, true)) {
                    return $column;
                }
            }
        }

        return null;
    }

    /**
     * Whether the row at a position is the heading row of a subitem block: "Subitems" and then
     * "Name", or the subitems' own name for it when a subitem (no first value) follows. An item
     * that is itself called "Subitems" is neither.
     *
     * @param  array<int, array<int, string>>  $grid
     * @param  array<int, int>  $rowNumbers  The grid's row numbers in order.
     * @param  int  $index  The row's position in $rowNumbers.
     */
    private static function isSubitemHeading(array $grid, array $rowNumbers, int $index): bool
    {
        $cells = $grid[$rowNumbers[$index]];
        if (mb_strtolower($cells[0] ?? '') !== 'subitems' || ! isset($cells[1])) {
            return false;
        }
        $next = isset($rowNumbers[$index + 1]) ? $grid[$rowNumbers[$index + 1]] : null;

        return mb_strtolower($cells[1]) === 'name' || ($next !== null && ! isset($next[0]) && isset($next[1]));
    }

    /**
     * A row's values in lower case, to compare headings.
     *
     * @param  array<int, string>  $cells
     * @return array<int, string>
     */
    private static function lower(array $cells): array
    {
        return array_map(fn (string $cell): string => mb_strtolower($cell), $cells);
    }
}

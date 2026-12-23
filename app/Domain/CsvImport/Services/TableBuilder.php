<?php

namespace Leantime\Domain\CsvImport\Services;

use Leantime\Core\Language;
use Leantime\Domain\Connector\Services\Connector;
use Leantime\Domain\CsvImport\Exceptions\ImportFileException;
use Leantime\Domain\CsvImport\Models\ImportTable;

/**
 * Turns the cells of a file into an ImportTable: finds the heading row, names every column
 * and builds the data rows.
 *
 * - Heading row: exports often start with a title or details about the export (Planner puts
 *   the plan name above its table). The heading row is the first of the opening rows that
 *   fills most of the table's width with text. The person can pick another one.
 * - Plan name: a "Plan name" row above the headings (Planner's export) becomes a column of
 *   its own with that name in every row, so the plan can name the project.
 * - Columns: only columns with a heading or a value become columns, so a heading far to the
 *   right doesn't turn every empty column before it into one.
 * - Headings: invisible characters are removed, a column with data but no heading is named
 *   by its letter ("Column F"), and repeated headings get a number ("Labels (2)"), so Jira's
 *   repeated Labels, Sprint and Comment columns can all be mapped.
 * - Cells: trimmed, including byte order marks, zero-width and non-breaking spaces at either
 *   end. Characters inside a value are kept (joiners belong to emoji and some scripts).
 * - Rows: empty rows are skipped; every row keeps its sheet row number for messages.
 * - monday.com boards: read as one table with Group, Board and Parent item columns (MondayBoard).
 */
class TableBuilder
{
    /** How many opening rows are searched for the headings. */
    public const HEADER_SCAN_ROWS = 20;

    /** The label of the row above the table that names the plan (Planner's export). */
    public const PLAN_NAME = 'Plan name';

    /** Bytes the stored table adds around each heading in a row: quotes, colon and comma. */
    private const KEY_OVERHEAD_BYTES = 6;

    public function __construct(private Language $language) {}

    /**
     * Builds the table.
     *
     * @param  array<int, array<int, string>>  $grid  Cells by sheet row number (1 = first row) and column index.
     * @param  string  $format  'csv', 'xlsx' or 'trello'.
     * @param  int|null  $headerRow  Row the headings are on; null to find it (a monday.com board's own heading row).
     * @param  int  $maxCells  Most cells the table may hold (rows times columns).
     * @param  int  $maxBytes  Most bytes the table may take as stored (see storedBytes()).
     *
     * @throws ImportFileException When there are no headings or no rows below them, or the
     *                             table would hold more than $maxCells cells or $maxBytes bytes.
     */
    public function build(array $grid, string $format, ?int $headerRow = null, int $maxCells = FileReader::MAX_CELLS, int $maxBytes = FileReader::MAX_UNPACKED_BYTES): ImportTable
    {
        $grid = $this->clean($grid);

        if ($grid === []) {
            throw new ImportFileException($this->language->__('notification.import_file_empty'));
        }

        // A monday.com board (groups, repeated headings, subitems) is read as one table first. Its
        // headings are that table's first row: an item with more cells than the board has
        // headings must not be taken for them.
        $knownHeaderRow = null;
        if (MondayBoard::isBoard($grid)) {
            $grid = MondayBoard::table($grid);
            $knownHeaderRow = array_key_first($grid);
        }

        if ($headerRow === null || ! isset($grid[$headerRow])) {
            $headerRow = $knownHeaderRow ?? $this->findHeaderRow($grid);
        }

        $columns = [];
        $dataRows = 0;
        foreach ($grid as $rowNumber => $cells) {
            if ($rowNumber >= $headerRow) {
                $columns += array_fill_keys(array_keys($cells), true);
                $dataRows += $rowNumber > $headerRow ? 1 : 0;
            }
        }
        ksort($columns);

        $headers = $this->headers($grid[$headerRow], array_keys($columns));
        // The plan's name as a column of its own, unless the table already has one of that name.
        // Decided before the size check, which counts the column only when it is added.
        $planName = $this->planName($grid, $headerRow);
        $planColumn = null;
        if ($planName !== null && ! in_array(mb_strtolower(self::PLAN_NAME), array_map(mb_strtolower(...), $headers), true)) {
            $planColumn = self::PLAN_NAME;
        }

        if ($dataRows * (count($columns) + ($planColumn !== null ? 1 : 0)) > $maxCells) {
            throw new ImportFileException(sprintf(
                $this->language->__('notification.import_file_too_large'),
                number_format($maxCells)
            ));
        }

        $planBytes = $planColumn !== null ? $dataRows * (self::jsonLength($planColumn) + self::KEY_OVERHEAD_BYTES + self::jsonLength((string) $planName)) : 0;
        if ($this->storedBytes($grid, $headerRow, $headers) + $planBytes > $maxBytes) {
            throw new ImportFileException(sprintf(
                $this->language->__('notification.import_file_too_large'),
                number_format($maxCells)
            ));
        }

        $rows = [];
        foreach ($grid as $rowNumber => $cells) {
            if ($rowNumber <= $headerRow) {
                continue;
            }

            $row = [];
            foreach ($headers as $column => $heading) {
                $row[$heading] = $cells[$column] ?? '';
            }
            if ($planColumn !== null) {
                $row[$planColumn] = (string) $planName;
            }
            $row[ImportTable::ROW_KEY] = (string) $rowNumber;
            $rows[] = $row;
        }

        if ($rows === []) {
            throw new ImportFileException($this->language->__('notification.import_file_no_rows'));
        }

        // Detection can't always tell a sparse heading row from a title above the table, so the
        // preview says when rows were left above the headings and the person can change it.
        $rowsAbove = count(array_filter(array_keys($grid), fn (int $rowNumber): bool => $rowNumber < $headerRow));

        return new ImportTable(
            format: $format,
            headers: $planColumn !== null ? [...array_values($headers), $planColumn] : array_values($headers),
            rows: $rows,
            headerRow: $headerRow,
            rowsAbove: $rowsAbove,
            headerRowChoices: $this->headerRowChoices($grid, $headerRow),
        );
    }

    /**
     * The plan's name when a row above the headings is "Plan name" and a name, as Planner's
     * export writes it above its table, or null.
     *
     * @param  array<int, array<int, string>>  $grid  Cleaned rows by row number.
     * @param  int  $headerRow  The heading row.
     */
    private function planName(array $grid, int $headerRow): ?string
    {
        foreach ($grid as $rowNumber => $cells) {
            if ($rowNumber >= $headerRow) {
                break;
            }
            $cells = array_values($cells);
            if (count($cells) === 2 && mb_strtolower(self::cleanHeading($cells[0])) === mb_strtolower(self::PLAN_NAME) && $cells[1] !== '') {
                return $cells[1];
            }
        }

        return null;
    }

    /**
     * About how many bytes the table takes as stored, before it is built: each row is stored
     * by heading, so every row repeats every heading. One long heading over many short rows
     * is a small file but a large table. Headings and values are measured as JSON, the way
     * they are stored, where a quote or control character takes more than one byte.
     *
     * @param  array<int, array<int, string>>  $grid  Cleaned rows by row number.
     * @param  array<int, string>  $headers  Column index => heading.
     */
    private function storedBytes(array $grid, int $headerRow, array $headers): int
    {
        $perRow = self::jsonLength(ImportTable::ROW_KEY) + self::KEY_OVERHEAD_BYTES + 10;
        foreach ($headers as $heading) {
            $perRow += self::jsonLength($heading) + self::KEY_OVERHEAD_BYTES;
        }

        $bytes = 0;
        foreach ($grid as $rowNumber => $cells) {
            if ($rowNumber > $headerRow) {
                $bytes += $perRow + array_sum(array_map([self::class, 'jsonLength'], $cells));
            }
        }

        return $bytes;
    }

    /**
     * Bytes a text takes inside a JSON string, as the table is stored (Unicode unescaped).
     */
    private static function jsonLength(string $text): int
    {
        return strlen((string) json_encode($text, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) - 2;
    }

    /**
     * The rows the person can pick as the heading row: the first rows that hold something (not
     * the last, which would leave nothing to import), by their row number in the file, each
     * with its first values so they can see which one has the headings. Blank rows and a table
     * further down the sheet keep their real row numbers, so the choice can't miss the row.
     *
     * @param  array<int, array<int, string>>  $grid  Cleaned rows by row number.
     * @param  int  $headerRow  The heading row in use; always among the choices.
     * @return array<int, string> Row number => its first values.
     */
    private function headerRowChoices(array $grid, int $headerRow): array
    {
        $rowNumbers = array_keys($grid);
        array_pop($rowNumbers);
        $rowNumbers = array_slice($rowNumbers, 0, self::HEADER_SCAN_ROWS);
        if (! in_array($headerRow, $rowNumbers, true)) {
            $rowNumbers[] = $headerRow;
            sort($rowNumbers);
        }

        $choices = [];
        foreach ($rowNumbers as $rowNumber) {
            $choices[$rowNumber] = mb_strimwidth(implode(', ', array_slice(array_values($grid[$rowNumber]), 0, 3)), 0, 60, '…');
        }

        return $choices;
    }

    /**
     * Rows that appear in the file, without empty cells and fully empty rows, in row order.
     *
     * @param  array<int, array<int, string>>  $grid
     * @return array<int, array<int, string>>
     */
    private function clean(array $grid): array
    {
        $clean = [];
        foreach ($grid as $rowNumber => $cells) {
            $kept = [];
            foreach ($cells as $column => $cell) {
                $cell = $this->trimCell((string) $cell);
                if ($cell !== '') {
                    $kept[(int) $column] = $cell;
                }
            }
            if ($kept !== []) {
                ksort($kept);
                $clean[(int) $rowNumber] = $kept;
            }
        }
        ksort($clean);

        return $clean;
    }

    /**
     * Trims a cell, including the invisible characters spreadsheets leave at either end: byte
     * order marks, zero-width spaces and non-breaking spaces. The inside is kept as it is.
     */
    private function trimCell(string $text): string
    {
        return preg_replace('/^[\s\x{FEFF}\x{200B}\x{00A0}]+|[\s\x{FEFF}\x{200B}\x{00A0}]+$/u', '', $text) ?? trim($text);
    }

    /**
     * A heading without byte order marks or zero-width spaces anywhere in it, and with plain
     * spaces for non-breaking ones, so "Due\u{00A0}date" matches "Due date".
     */
    public static function cleanHeading(string $text): string
    {
        $text = str_replace(["\u{FEFF}", "\u{200B}"], '', $text);

        return trim(str_replace("\u{00A0}", ' ', $text));
    }

    /**
     * The first opening row that fills at least 60% of the widest opening row with mostly
     * text. A title or "Plan name: Website" above the table fills only a cell or two.
     *
     * The last filled row is never the guess when there are others: headings need a row under
     * them, and a file whose only data row is taken for its headings would be rejected before
     * the person could pick the heading row on the preview ("Title,," above "One,Ada,note").
     *
     * @param  array<int, array<int, string>>  $grid  Cleaned rows.
     */
    private function findHeaderRow(array $grid): int
    {
        $candidates = $grid;
        if (count($candidates) > 1) {
            unset($candidates[array_key_last($candidates)]);
        }
        $opening = array_slice($candidates, 0, self::HEADER_SCAN_ROWS, true);
        $widest = max(array_map(count(...), $opening));
        $needed = max(1, (int) ceil($widest * 0.6));

        foreach ($opening as $rowNumber => $cells) {
            $numbers = count(array_filter($cells, fn (string $cell): bool => is_numeric($cell)));
            if (count($cells) >= $needed && $numbers <= count($cells) / 2) {
                return $rowNumber;
            }
        }

        return (int) array_key_first($grid);
    }

    /**
     * One unique heading per column.
     *
     * The mapping step separates a column from its Leantime field with "|", so a "|" in a
     * heading becomes "/".
     *
     * A heading is never the row number's key or the import's own Connector::IMPORTED_ID, and a
     * number is never given twice: for
     * "Labels, Labels, Labels (2)" the second column becomes "Labels (2)" and the third
     * "Labels (2) (2)".
     *
     * @param  array<int, string>  $cells  The heading row.
     * @param  array<int, int>  $columns  Column indexes that hold a heading or a value.
     * @return array<int, string> Heading per column index.
     */
    private function headers(array $cells, array $columns): array
    {
        $headers = [];
        // Reserved for the import itself: a file's heading never stands in for them.
        $taken = [mb_strtolower(ImportTable::ROW_KEY) => true, mb_strtolower(Connector::IMPORTED_ID) => true];
        // The next number to try per heading, so many columns with one heading don't each count up
        // from 2 again (20,000 of them took half a minute).
        $next = [];
        foreach ($columns as $column) {
            $name = str_replace('|', '/', self::cleanHeading($cells[$column] ?? ''));
            if ($name === '') {
                $name = sprintf($this->language->__('label.import_column_letter'), self::columnLetter($column));
            }

            $key = mb_strtolower($name);
            $unique = $name;
            $number = $next[$key] ?? 2;
            while (isset($taken[mb_strtolower($unique)])) {
                $unique = $name.' ('.$number.')';
                $number++;
            }
            $next[$key] = $number;
            $taken[mb_strtolower($unique)] = true;

            $headers[$column] = $unique;
        }

        return $headers;
    }

    /**
     * Spreadsheet column letter for a column index (0 = A, 26 = AA).
     */
    public static function columnLetter(int $column): string
    {
        $letter = '';
        for ($n = $column + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $letter = chr(65 + ($n - 1) % 26).$letter;
        }

        return $letter;
    }
}

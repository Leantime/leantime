<?php

namespace Leantime\Domain\CsvImport\Services;

use League\Csv\Reader;
use Leantime\Core\Language;
use Leantime\Domain\CsvImport\Exceptions\ImportFileException;
use Leantime\Domain\CsvImport\Models\ImportTable;
use Shuchkin\SimpleXLSX;

/**
 * Reads an uploaded file into an ImportTable: the Read step of an import.
 *
 * The format comes from the file's content, not its name: an .xlsx renamed to .csv is still
 * read as Excel, and an old .xls gets a message instead of garbage.
 *
 * - CSV (and TSV/TXT): the encoding (UTF-8, UTF-16 with BOM, Windows-1252) is converted to
 *   UTF-8 and the separator (comma, semicolon, tab, pipe) is detected.
 * - Excel (.xlsx): read with SimpleXLSX, cell by cell, so a sheet formatted across whole
 *   columns isn't padded to its declared size. Date cells become dates.
 * - JSON: a Trello board export, which TrelloBoard turns into rows. Other JSON is refused.
 *
 * All are capped (unpacked size, number of cells and, for Excel, the text the cells hold; JSON
 * also by MAX_JSON_BYTES, since it is decoded whole) so a small upload can't exhaust the
 * server's memory. TableBuilder then finds the headings and
 * builds the rows.
 */
class FileReader
{
    /**
     * Most bytes an Excel file may unpack to, most bytes of text its cells may hold, and most
     * bytes the table may take as stored. Cells can share one text and every stored row
     * repeats the headings, so each is counted on its own: one long text in many cells, or one
     * long heading over many rows, is a small file but a large table.
     */
    public const MAX_UNPACKED_BYTES = 50 * 1024 * 1024;

    /** Most cells (filled or not, up to the last filled one in each row) a file may hold. */
    public const MAX_CELLS = 500000;

    /** Separators tried for CSV files, most common first. */
    private const DELIMITERS = [',', ';', "\t", '|'];

    /** How many records of a CSV file the separator is detected from. */
    private const DELIMITER_SAMPLE_RECORDS = 20;

    /**
     * Most bytes a JSON file may hold. It is decoded whole before its cells are counted, and
     * decoded JSON takes several times its size; a Trello board with its 1,000 latest actions is
     * a few MB.
     */
    public const MAX_JSON_BYTES = 20 * 1024 * 1024;

    /** Deepest nesting a JSON file may have; a Trello board export nests about 8 levels. */
    private const JSON_DEPTH = 64;

    /** Sheet states Excel hides from the person ("veryHidden" can only be shown with VBA). */
    private const HIDDEN_SHEET_STATES = ['hidden', 'veryHidden'];

    /**
     * @param  int  $maxCells  Most cells a file may hold (lower in tests).
     * @param  int  $maxUnpackedBytes  Most bytes a CSV file may hold, an Excel file may unpack to,
     *                                 its cells' text and the stored table may take (lower in tests).
     */
    public function __construct(
        private readonly TableBuilder $tableBuilder,
        private Language $language,
        private readonly int $maxCells = self::MAX_CELLS,
        private readonly int $maxUnpackedBytes = self::MAX_UNPACKED_BYTES,
    ) {}

    /**
     * Reads CSV text into a table, as read() reads an uploaded CSV file: separators, encodings,
     * the heading row and repeated headings.
     *
     * @param  string  $text  The CSV text, with its heading row.
     *
     * @throws ImportFileException When the text can't be read; the message is for the person.
     */
    public function readText(string $text): ImportTable
    {
        $path = tempnam(sys_get_temp_dir(), 'lt-import-');
        if ($path === false) {
            throw new ImportFileException($this->language->__('notification.import_file_unreadable'));
        }

        try {
            file_put_contents($path, $text);

            // Text is always read as CSV: the MCP import tools pass CSV text, and a Trello board's
            // archived cards and other File step notes would be lost on the way.
            return $this->readCsv($path, null);
        } finally {
            @unlink($path);
        }
    }

    /**
     * Reads a file into a table.
     *
     * @param  string  $path  The uploaded file.
     * @param  int|null  $sheetIndex  Excel sheet to read; null for the first visible sheet with data.
     * @param  int|null  $headerRow  Row the headings are on; null to find it.
     *
     * @throws ImportFileException When the file can't be read; the message is for the person.
     */
    public function read(string $path, ?int $sheetIndex = null, ?int $headerRow = null): ImportTable
    {
        $start = (string) @file_get_contents($path, false, null, 0, 1024);

        if (str_starts_with($start, "\xD0\xCF\x11\xE0")) {
            throw new ImportFileException($this->language->__('notification.import_file_xls'));
        }

        if (str_starts_with($start, "PK\x03\x04")) {
            return $this->readXlsx($path, $sheetIndex, $headerRow);
        }

        // JSON: an object (a Trello board) or an array, which readTrello() refuses with how to
        // export a board. Only JSON's own openings count ({" [{ [" [[ {} []), so a CSV whose
        // first heading starts with a bracket, like "[Title],Status", is still read as CSV.
        $trimmed = ltrim(str_starts_with($start, "\xEF\xBB\xBF") ? substr($start, 3) : $start, " \t\r\n");
        if (preg_match('/^[\[{]\s*(["{\[\]}]|$)/', $trimmed) === 1) {
            return $this->readTrello($path);
        }

        return $this->readCsv($path, $headerRow);
    }

    /**
     * Reads a Trello board export. The headings are always on the first row.
     */
    private function readTrello(string $path): ImportTable
    {
        $maxBytes = min($this->maxUnpackedBytes, self::MAX_JSON_BYTES);
        $raw = (string) file_get_contents($path, false, null, 0, $maxBytes + 1);
        if (strlen($raw) > $maxBytes) {
            throw $this->tooLarge();
        }

        // Windows tools save UTF-8 with a byte order mark, which JSON doesn't allow.
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }
        $board = json_decode($raw, true, self::JSON_DEPTH);
        unset($raw);
        if (! TrelloBoard::isBoard($board)) {
            throw new ImportFileException($this->language->__('notification.import_file_json'));
        }

        $trello = new TrelloBoard;
        try {
            $grid = $trello->grid($board, $this->maxCells);
        } catch (\OverflowException) {
            throw $this->tooLarge();
        }
        unset($board);
        if (count($grid) < 2) {
            throw new ImportFileException($this->language->__('notification.import_trello_no_cards'));
        }
        $table = $this->tableBuilder->build($grid, 'trello', 1, $this->maxCells, $this->maxUnpackedBytes);
        $table->archived = $trello->archived();
        $table->linkCards = $trello->linkCards();

        return $table;
    }

    /**
     * Reads a CSV, TSV or text file.
     */
    private function readCsv(string $path, ?int $headerRow): ImportTable
    {
        // Read at most one byte past the limit, so a file too large for the table is refused
        // before it is held in memory and converted (UTF-16 or Latin-1 text grows when it is).
        $raw = (string) file_get_contents($path, false, null, 0, $this->maxUnpackedBytes + 1);
        if (strlen($raw) > $this->maxUnpackedBytes) {
            throw $this->tooLarge();
        }
        [$text, $encoding] = $this->toUtf8($raw);
        if (strlen($text) > $this->maxUnpackedBytes) {
            throw $this->tooLarge();
        }

        if (trim($text) === '') {
            throw new ImportFileException($this->language->__('notification.import_file_empty'));
        }

        $delimiter = $this->detectDelimiter($text);

        $csv = Reader::createFromString($text);
        $csv->setDelimiter($delimiter);
        $csv->setEscape('');

        $grid = [];
        $cells = 0;
        foreach ($csv->getRecords() as $index => $record) {
            $cells += count($record);
            if ($cells > $this->maxCells) {
                throw $this->tooLarge();
            }
            $grid[$index + 1] = array_map(fn ($cell): string => (string) $cell, array_values($record));
        }

        $table = $this->tableBuilder->build($grid, 'csv', $headerRow, $this->maxCells, $this->maxUnpackedBytes);
        $table->delimiter = $delimiter;
        $table->encoding = $encoding;

        return $table;
    }

    /**
     * Reads one sheet of an Excel workbook.
     */
    private function readXlsx(string $path, ?int $sheetIndex, ?int $headerRow): ImportTable
    {
        $copy = $this->checkedWorkbookCopy($path);
        try {
            $xlsx = SimpleXLSX::parseFile($copy);
        } finally {
            @unlink($copy);
        }
        if ($xlsx === false) {
            throw new ImportFileException($this->language->__('notification.import_file_unreadable'));
        }

        // Dates come as "2026-12-05 09:30:00", wall-clock time as typed in Excel (no time zone).
        $xlsx->setDateTimeFormat('Y-m-d H:i:s');

        $sheetNames = [];
        foreach ($xlsx->sheetNames() as $index => $name) {
            $state = (string) ($xlsx->sheetMeta($index)['state'] ?? '');
            if (! in_array($state, self::HIDDEN_SHEET_STATES, true)) {
                $sheetNames[(int) $index] = (string) $name;
            }
        }

        if ($sheetIndex === null || ! isset($sheetNames[$sheetIndex])) {
            $sheetIndex = $this->firstSheetWithData($xlsx, array_keys($sheetNames));
        }

        $grid = $this->sheetGrid($xlsx, $sheetIndex);
        $table = $this->tableBuilder->build($grid, 'xlsx', $headerRow, $this->maxCells, $this->maxUnpackedBytes);
        $table->sheetNames = $sheetNames;
        $table->sheetIndex = $sheetIndex;

        return $table;
    }

    /**
     * A copy of the workbook built from its checked contents, for SimpleXLSX to read.
     *
     * SimpleXLSX unpacks every record it finds in the file, with no limit, and the sizes an
     * archive declares can be false. So each file the archive lists is unpacked here while the
     * bytes are counted, the archive is refused past the limit, and SimpleXLSX only ever sees
     * the rebuilt copy: no undeclared records and no more than the limit unpacked. Only the XML
     * parts are copied (and counted): pictures, thumbnails, embedded files and macros are never
     * read, so a small sheet with a large screenshot in it isn't refused. A part that declares
     * a document type is refused (see mayDeclareEntities()).
     *
     * @return string Path of the copy; the caller removes it.
     *
     * @throws ImportFileException When the file isn't a readable workbook or unpacks to too much.
     */
    private function checkedWorkbookCopy(string $path): string
    {
        $zip = new \ZipArchive;
        if ($zip->open($path) !== true) {
            throw new ImportFileException($this->language->__('notification.import_file_unreadable'));
        }

        $copyPath = (string) tempnam(sys_get_temp_dir(), 'lt-xlsx');
        $copy = new \ZipArchive;
        $copyOpen = false;
        try {
            if ($zip->locateName('xl/workbook.xml') === false) {
                throw new ImportFileException($this->language->__('notification.import_file_not_workbook'));
            }

            if ($copy->open($copyPath, \ZipArchive::OVERWRITE) !== true) {
                throw new ImportFileException($this->language->__('notification.import_file_unreadable'));
            }
            $copyOpen = true;

            $unpacked = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if ($name === '' || str_ends_with($name, '/')) {
                    continue;
                }
                // Only the XML parts hold the workbook: pictures, thumbnails, embedded files and
                // macros are never read, so they are left out instead of counting toward the size.
                if (! preg_match('/\.(xml|rels)$/i', $name)) {
                    continue;
                }

                $stream = $zip->getStreamIndex($i);
                if ($stream === false) {
                    throw new ImportFileException($this->language->__('notification.import_file_unreadable'));
                }

                $contents = '';
                try {
                    while (! feof($stream)) {
                        $chunk = fread($stream, 1024 * 1024);
                        if ($chunk === false) {
                            throw new ImportFileException($this->language->__('notification.import_file_unreadable'));
                        }
                        $unpacked += strlen($chunk);
                        if ($unpacked > $this->maxUnpackedBytes) {
                            throw $this->tooLarge();
                        }
                        $contents .= $chunk;
                    }
                } finally {
                    fclose($stream);
                }

                if (self::mayDeclareEntities($contents)) {
                    throw new ImportFileException($this->language->__('notification.import_file_unreadable'));
                }

                // The 1904 date system is an XML boolean ("1" or "true"), but SimpleXLSX only reads
                // "1": with "true" every date would be 1,462 days (four years) early.
                if ($name === 'xl/workbook.xml') {
                    $contents = (string) preg_replace('/\bdate1904\s*=\s*(["\'])\s*true\s*\1/i', 'date1904="1"', $contents);
                }

                $copy->addFromString($name, $contents);
            }

            $copy->close();
            $copyOpen = false;
        } catch (\Throwable $e) {
            // An open archive is written when it is closed, also by its destructor after the file
            // was deleted: drop what was added first, or a refused file's copy stays in temp.
            if ($copyOpen) {
                $copy->unchangeAll();
                @$copy->close();
            }
            @unlink($copyPath);
            throw $e;
        } finally {
            $zip->close();
        }

        return $copyPath;
    }

    /**
     * Whether an XML part may declare a document type or entities, which Excel never writes.
     *
     * SimpleXLSX parses with LIBXML_PARSEHUGE, so entities that expand into each other would
     * grow a small part into more text than the server's memory holds, below every limit here.
     * The part is checked in the encoding the parser will read it in: UTF-16 is converted
     * first, and a part in an encoding whose markup isn't plain ASCII bytes (UTF-32, EBCDIC,
     * UTF-7, ...) can't be checked byte by byte, so it counts as declaring one.
     */
    private static function mayDeclareEntities(string $xml): bool
    {
        foreach (["\x00\x00\xFE\xFF", "\xFF\xFE\x00\x00", "\x00\x00\x00<", "<\x00\x00\x00", "\x4C\x6F\xA7\x94"] as $start) {
            if (str_starts_with($xml, $start)) {
                return true;
            }
        }

        if (str_starts_with($xml, "\xFF\xFE") || str_starts_with($xml, "<\x00")) {
            $xml = (string) mb_convert_encoding($xml, 'UTF-8', 'UTF-16LE');
        } elseif (str_starts_with($xml, "\xFE\xFF") || str_starts_with($xml, "\x00<")) {
            $xml = (string) mb_convert_encoding($xml, 'UTF-8', 'UTF-16BE');
        } elseif (preg_match('/^(?:\xEF\xBB\xBF)?\s*<\?xml[^>]*?encoding\s*=\s*["\']([^"\']*)/i', $xml, $declared) === 1
            && preg_match('/^(utf-?8|us-ascii|ascii|iso-8859-\d+|windows-125\d|latin-?1)$/i', trim($declared[1])) !== 1) {
            return true;
        }

        if (stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
            return true;
        }

        // SimpleXLSX rewrites the part before parsing it (namespaces, prefixed attributes and
        // tags, and in sheets empty rows): text removed there can join "<!DO" and "CTYPE". So
        // the part is checked as the parser may read it too, after each rewrite, where any "<!"
        // but a comment or CDATA counts.
        foreach (self::asSimpleXlsxReadsIt($xml) as $rewritten) {
            if (preg_match('/<!(?!--|\[CDATA\[)/i', $rewritten) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * An XML part after the rewriting SimpleXLSX::getEntryXML() does before it parses it, in the
     * same order (shuchkin/simplexlsx 1.1.x): after the namespace rewrites (every part), and
     * after the empty-row cleanup as well (sheets only).
     *
     * @return array{0: string, 1: string}
     */
    private static function asSimpleXlsxReadsIt(string $xml): array
    {
        foreach ([
            '/xmlns[^=]*="[^"]*"/i',
            '/[a-zA-Z0-9]+:([a-zA-Z0-9]+="[^"]+")/',
            '/<[a-zA-Z0-9]+:([^>]+)>/',
            '/<\/[a-zA-Z0-9]+:([^>]+)>/',
        ] as $index => $pattern) {
            $xml = (string) preg_replace($pattern, match ($index) {
                0 => '',
                1 => '$1',
                2 => '<$1>',
                default => '</$1>',
            }, $xml);
        }
        // The empty rows it removes from sheets.
        $sheet = $xml;
        foreach (['/<row[^>]+>\s*(<c[^\/]+\/>\s*)+<\/row>/', '/<row[^\/>]*\/>/', '/<row[^>]*><\/row>/', '/<dimension[^\/]+\/>/'] as $pattern) {
            $sheet = (string) preg_replace($pattern, '', $sheet);
        }

        return [$xml, $sheet];
    }

    /**
     * The sheet read when the person hasn't picked one: the first that holds a table (two rows
     * with a value: headings and at least one row), else the first with any value, else the
     * first sheet.
     *
     * A cover or notes sheet with only a title comes first in many workbooks; taking it would
     * refuse the whole file ("no rows") before the person could pick the sheet with the table.
     * A sheet can have rows only because cells were formatted or cleared; those rows don't count.
     *
     * @param  array<int, int>  $sheetIndexes  Visible sheets.
     */
    private function firstSheetWithData(SimpleXLSX $xlsx, array $sheetIndexes): int
    {
        $withValue = null;
        foreach ($sheetIndexes as $index) {
            $sheet = $xlsx->worksheet($index);
            if ($sheet === false || ! isset($sheet->sheetData->row)) {
                continue;
            }

            $rowsWithValue = 0;
            foreach ($sheet->sheetData->row as $row) {
                foreach ($row->c as $cell) {
                    if ($this->cellText($xlsx, $cell) !== '') {
                        $rowsWithValue++;
                        $withValue ??= $index;

                        break;
                    }
                }
                if ($rowsWithValue >= 2) {
                    return $index;
                }
            }
        }

        return $withValue ?? $sheetIndexes[0] ?? 0;
    }

    /**
     * The filled cells of a sheet, by sheet row number (1 = first row) and column index.
     *
     * @return array<int, array<int, string>>
     */
    private function sheetGrid(SimpleXLSX $xlsx, int $sheetIndex): array
    {
        $sheet = $xlsx->worksheet($sheetIndex);
        if ($sheet === false || ! isset($sheet->sheetData->row)) {
            return [];
        }

        $grid = [];
        $cells = 0;
        $bytes = 0;
        $rowNumber = 0;
        foreach ($sheet->sheetData->row as $row) {
            // Rows without an r attribute follow the previous one.
            $rowNumber = isset($row['r']) ? (int) $row['r'] : $rowNumber + 1;
            $column = -1;
            foreach ($row->c as $cell) {
                $index = $xlsx->getIndex((string) $cell['r']);
                $column = $index[0] > -1 ? $index[0] : $column + 1;

                $value = $this->cellText($xlsx, $cell);
                if ($value === '') {
                    continue;
                }

                // Each cell's text counts, also when cells share one text: the table holds it once per cell.
                $bytes += strlen($value);
                if (++$cells > $this->maxCells || $bytes > $this->maxUnpackedBytes) {
                    throw $this->tooLarge();
                }
                $grid[$rowNumber][$column] = $value;
            }
        }

        return $grid;
    }

    /**
     * A cell value as text.
     *
     * Excel keeps dates, times and durations as numbers; their number format says which. So a
     * number cell with a format is read by what the format shows (see numberKind()):
     * - a date stays a date (2026-12-05), with its time when the format shows one or the time
     *   isn't midnight (2026-11-25 09:30:00); day 0 is no date (empty, or only its time), and a
     *   negative number, which Excel can't show as a date, stays a number;
     * - a time of day is a time (12:00), a duration its hours (30:00), with seconds when shown;
     * - any other format is the number (12.5), even with an "m" in a colour like [Magenta].
     * Text and numbers without a format are kept as they are.
     */
    private function cellText(SimpleXLSX $xlsx, \SimpleXMLElement $cell): string
    {
        $type = (string) $cell['t'];
        $style = (int) $cell['s'];
        $format = (string) ($xlsx->cellFormats[$style]['format'] ?? '');
        // Style 0 is a format like any other (a cell without a style uses it). Excel makes it
        // General, so a plain number there is kept as written (long ids aren't rounded), but
        // another program may make it a date.
        $raw = trim((string) $cell->v);
        if (($type === '' || $type === 'n') && $format !== '' && is_numeric($raw)
            && ($style > 0 || self::numberKind($format)[0] !== 'number' || self::zeroPattern($format) > 0)) {
            // A whole number written as 123.0 or 1.23E2 (by programs other than Excel) is that
            // whole number, so a format of zeros pads it too. Within 15 digits, where a float is exact.
            if (self::zeroPattern($format) > 0 && preg_match('/^-?\d+$/', $raw) !== 1
                && (float) $raw === floor((float) $raw) && abs((float) $raw) < 1e15) {
                $raw = (string) (int) (float) $raw;
            }
            // A whole number shown as a number keeps its digits: through a float, an id past
            // 2^53 (9007199254740993) would change.
            if (self::numberKind($format)[0] === 'number' && preg_match('/^-?\d+$/', $raw) === 1) {
                return self::zeroPadded($raw, $format);
            }

            return $this->formattedNumber($xlsx, (float) $raw, $format);
        }

        // A number without a format of its own: whole numbers as written, others to Excel's 15
        // digits (the library would turn 123456789.123456 into a float of 14).
        if (($type === '' || $type === 'n') && is_numeric($raw)) {
            return preg_match('/^-?\d+$/', $raw) === 1 ? $raw : self::numberText((float) $raw);
        }

        $value = $xlsx->value($cell);
        if (is_bool($value)) {
            return $value ? 'TRUE' : 'FALSE';
        }

        return trim(self::unescaped((string) $value));
    }

    /**
     * Text with Excel's escapes read: _x000D_ is a carriage return, _x0009_ a tab, and so on
     * (characters XML can't hold as they are). _x005F_ is an underscore, so "_x005F_x000D_" is
     * the text "_x000D_". Read left to right, as Excel writes them.
     */
    private static function unescaped(string $text): string
    {
        if (! str_contains($text, '_x')) {
            return $text;
        }

        // A character beyond the basic plane (an emoji) is two escapes, a UTF-16 surrogate pair
        // (_xD83D__xDE00_ is 😀): read together. An escape that isn't a character stays as written.
        return (string) preg_replace_callback(
            '/_x(D[89AB][0-9A-F]{2})__x(D[C-F][0-9A-F]{2})_|_x([0-9A-F]{4})_/i',
            function (array $match): string {
                $codepoint = (int) ($match[1] !== ''
                    ? 0x10000 + ((hexdec($match[1]) - 0xD800) << 10) + (hexdec($match[2]) - 0xDC00)
                    : hexdec($match[3]));
                // Half a surrogate pair is no character.
                if ($codepoint >= 0xD800 && $codepoint <= 0xDFFF) {
                    return $match[0];
                }

                return (string) mb_chr($codepoint, 'UTF-8');
            },
            $text
        );
    }

    /**
     * A number cell as its format shows it: a date, a time of day, a duration or a number.
     */
    private function formattedNumber(SimpleXLSX $xlsx, float $number, string $format): string
    {
        [$kind, $seconds] = self::numberKind($format);

        if ($kind === 'date') {
            // Excel can't show a negative date (it shows ####): keep the number, so the check
            // step reports it instead of importing a date from 1899.
            if ($number < 0) {
                return (string) $number;
            }

            $days = floor($number);
            $time = (int) round(($number - $days) * 86400);
            if ($time >= 86400) {
                // 23:59:59.9 shows as the next day's 00:00 with a time, and as the same day without.
                $days += $seconds ? 1 : 0;
                $time = 0;
            }

            // Day 0 is no date (Excel shows 1900-01-00), often an empty cell a formula refers
            // to. Without a time it's empty; with one, it's that time of day. (In a workbook
            // that counts from 1904, day 0 is 1904-01-01, a real date.)
            if ($days < 1 && ! $xlsx->date1904) {
                return $time === 0 ? '' : sprintf('%02d:%02d:%02d', intdiv($time, 3600), intdiv($time % 3600, 60), $time % 60);
            }

            // Excel counts a 29 February 1900 that never was (day 60), so its days before
            // 1 March 1900 are one behind the calendar; day 60 itself shows as 1 March.
            if (! $xlsx->date1904 && $days <= 60) {
                $days++;
            }

            $text = gmdate('Y-m-d H:i:s', $xlsx->unixstamp($days) + $time);

            // A format without a time shows a date: midnight is no time of its own.
            return ! $seconds && str_ends_with($text, ' 00:00:00') ? substr($text, 0, 10) : $text;
        }

        if ($kind === 'time' || $kind === 'duration') {
            // A time of day is the part after the date; a duration counts all of it.
            $total = (int) round(($kind === 'time' ? $number - floor($number) : abs($number)) * 86400);
            if ($kind === 'time') {
                $total %= 86400;
            }
            $text = sprintf('%02d:%02d', intdiv($total, 3600), intdiv($total % 3600, 60)).($seconds ? sprintf(':%02d', $total % 60) : '');

            return $kind === 'duration' && $number < 0 ? '-'.$text : $text;
        }

        return self::numberText($number);
    }

    /**
     * A number as text: a whole number without decimals, any other to Excel's 15 significant
     * digits, written out.
     */
    private static function numberText(float $number): string
    {
        if ($number === floor($number) && abs($number) < PHP_INT_MAX) {
            return (string) (int) $number;
        }

        // Excel shows up to 15 significant digits; PHP's own float text stops at 14. Written out,
        // not as 1.0E-6: 0.000001 stays a number people (and the import's number checks) read.
        $text = sprintf('%.15G', $number);
        if (str_contains($text, 'E') && abs($number) < 1) {
            $decimals = min(30, 14 - (int) floor(log10(abs($number))));
            $text = rtrim(rtrim(number_format($number, $decimals, '.', ''), '0'), '.');
        }

        return $text;
    }

    /**
     * A whole number with the leading zeros its format shows: 123 in a "000000" cell (an id, a
     * postcode or a phone number kept as a number) is 000123, as Excel shows it. Other formats,
     * such as "00000-0000", keep the number as it is.
     */
    private static function zeroPadded(string $raw, string $format): string
    {
        $digits = self::zeroPattern($format);
        if ($digits === 0) {
            return $raw;
        }

        $negative = str_starts_with($raw, '-');

        return ($negative ? '-' : '').str_pad(ltrim($raw, '-'), $digits, '0', STR_PAD_LEFT);
    }

    /**
     * How many digits a format of only zeros shows ("000000" shows 6), or 0 for any other
     * format. Colours, quoted text and escaped characters aren't part of it.
     */
    private static function zeroPattern(string $format): int
    {
        $pattern = explode(';', (string) preg_replace('/"[^"]*"|\\\\.|[_*].|\[[^\]]*\]/', '', $format))[0];

        return preg_match('/^0+$/', $pattern) === 1 ? strlen($pattern) : 0;
    }

    /**
     * What a number format shows: a date, a time of day, a duration ([h]:mm) or a number, and
     * whether it shows a time (for a date) or seconds (for a time or duration).
     *
     * Only the format's first section counts. Quoted text, escaped and padding characters,
     * colours and locales ([Red], [$-409]) aren't part of the pattern. Then y or d is a date,
     * h or s a time of day (m beside them is minutes), m alone a month, so a date too.
     *
     * @return array{0: string, 1: bool} Kind (date, time, duration or number), and whether time or seconds show.
     */
    public static function numberKind(string $format): array
    {
        $pattern = (string) preg_replace('/"[^"]*"|\\\\.|[_*]./', '', $format);
        $pattern = explode(';', $pattern)[0];

        if (preg_match('/\[(h+|m+|s+)\]/i', $pattern) === 1) {
            return ['duration', preg_match('/s/i', (string) preg_replace('/\[[^\]]*\]/', '', $pattern)) === 1 || preg_match('/\[s+\]/i', $pattern) === 1];
        }

        $pattern = strtolower((string) preg_replace('/\[[^\]]*\]/', '', $pattern));
        $clock = preg_match('/am\/pm|a\/p/', $pattern) === 1;
        $pattern = (string) preg_replace('/am\/pm|a\/p/', '', $pattern);

        if (preg_match('/[yd]/', $pattern) === 1) {
            return ['date', $clock || preg_match('/[hs]/', $pattern) === 1];
        }
        if ($clock || preg_match('/[hs]/', $pattern) === 1) {
            return ['time', str_contains($pattern, 's')];
        }
        if (str_contains($pattern, 'm')) {
            return ['date', false];
        }

        return ['number', false];
    }

    /**
     * Converts a CSV file's bytes to UTF-8.
     *
     * @return array{0: string, 1: string} The text and the encoding it was read as.
     */
    private function toUtf8(string $raw): array
    {
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            return [substr($raw, 3), 'UTF-8'];
        }

        if (str_starts_with($raw, "\xFF\xFE")) {
            return [(string) mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16LE'), 'UTF-16LE'];
        }

        if (str_starts_with($raw, "\xFE\xFF")) {
            return [(string) mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16BE'), 'UTF-16BE'];
        }

        if (mb_check_encoding($raw, 'UTF-8')) {
            return [$raw, 'UTF-8'];
        }

        // Not UTF-8: older Excel versions save CSV in the Windows code page.
        return [(string) mb_convert_encoding($raw, 'UTF-8', 'Windows-1252'), 'Windows-1252'];
    }

    /**
     * Finds the separator: the candidate that splits the first records into the same number of
     * columns most consistently, preferring more columns.
     *
     * Each candidate reads the records with the CSV reader the import reads the file with, so
     * quotes count as they do there: a quoted cell (a description over several lines, a comma
     * in a value) is one cell, and a quote inside an unquoted cell (27" monitor) is a character.
     */
    private function detectDelimiter(string $text): string
    {
        $csv = Reader::createFromString($text);
        $csv->setEscape('');

        $best = ',';
        $bestScore = [0.0, 0];
        foreach (self::DELIMITERS as $delimiter) {
            $csv->setDelimiter($delimiter);
            $columns = $this->sampleColumnCounts($csv);
            // Records the candidate doesn't split say nothing for it.
            $split = array_values(array_filter($columns, fn (int $count): bool => $count > 1));
            if ($split === []) {
                continue;
            }

            $frequency = array_count_values($split);
            arsort($frequency);
            $mode = (int) array_key_first($frequency);
            $score = [$frequency[$mode] / count($columns), $mode];

            if ($score > $bestScore) {
                $best = $delimiter;
                $bestScore = $score;
            }
        }

        return $best;
    }

    /**
     * How many columns each of the first records has, read with the reader's separator.
     * Blank lines are no records.
     *
     * @return array<int, int>
     */
    private function sampleColumnCounts(Reader $csv): array
    {
        $counts = [];
        foreach ($csv->getRecords() as $record) {
            if (count($record) === 1 && trim((string) reset($record)) === '') {
                continue;
            }

            $counts[] = count($record);
            if (count($counts) >= self::DELIMITER_SAMPLE_RECORDS) {
                break;
            }
        }

        return $counts;
    }

    /**
     * The message for a file over the size or cell limit.
     */
    private function tooLarge(): ImportFileException
    {
        return new ImportFileException(sprintf(
            $this->language->__('notification.import_file_too_large'),
            number_format($this->maxCells)
        ));
    }
}

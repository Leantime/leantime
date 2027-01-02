<?php

namespace Unit\app\Domain\CsvImport\Services;

use Leantime\Core\Language;
use Leantime\Domain\CsvImport\Exceptions\ImportFileException;
use Leantime\Domain\CsvImport\Models\ImportTable;
use Leantime\Domain\CsvImport\Services\FileReader;
use Leantime\Domain\CsvImport\Services\TableBuilder;
use Unit\TestCase;

/**
 * The Read step: files as people export them become the same table.
 */
final class FileReaderTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /** @var array<int, string> Files written by the test. */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    /**
     * A Language stub that returns "key|%s", so messages can be asserted by key.
     */
    private function reader(int $maxCells = FileReader::MAX_CELLS, int $maxUnpackedBytes = FileReader::MAX_UNPACKED_BYTES): FileReader
    {
        $language = $this->make(Language::class, [
            '__' => fn (string $index, string $default = ''): string => $index.'|%s',
        ]);

        return new FileReader(new TableBuilder($language), $language, $maxCells, $maxUnpackedBytes);
    }

    private function file(string $bytes, string $extension = 'csv'): string
    {
        $path = sys_get_temp_dir().'/lt-import-'.uniqid().'.'.$extension;
        file_put_contents($path, $bytes);
        $this->files[] = $path;

        return $path;
    }

    /**
     * Builds an .xlsx workbook: shared strings, a date style (numFmt 14), a date-time style
     * (numFmt 22) and optional sheets.
     *
     * @param  array<string, array<int, array<int, mixed>>>  $sheets  Sheet name => rows of cells; a
     *                                                                ['date' => 46361.0] cell is a date,
     *                                                                ['datetime' => 46361.0] a date-time,
     *                                                                ['formatted' => true] a cell with a
     *                                                                style but no value,
     *                                                                ['number' => 0.5, 'format' => 'h:mm']
     *                                                                a number with its own format.
     * @param  array<int|string, string>  $hidden  Names of hidden sheets, or name => state ('veryHidden').
     */
    private function xlsx(array $sheets, array $hidden = [], string $extension = 'xlsx'): string
    {
        $strings = [];
        $customFormats = [];
        $sheetXml = [];
        $index = 0;
        foreach ($sheets as $rows) {
            $index++;
            $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><dimension ref="A1:XFD1048576"/><sheetData>';
            foreach ($rows as $r => $cells) {
                $xml .= '<row r="'.($r + 1).'">';
                foreach ($cells as $c => $value) {
                    $ref = TableBuilder::columnLetter($c).($r + 1);
                    if (is_array($value) && isset($value['format'])) {
                        // A number with its own format: styles 3 and up, numFmt 164 and up.
                        $style = array_search($value['format'], $customFormats, true);
                        if ($style === false) {
                            $customFormats[] = $value['format'];
                            $style = count($customFormats) - 1;
                        }
                        $xml .= '<c r="'.$ref.'" s="'.(3 + $style).'"><v>'.$value['number'].'</v></c>';
                    } elseif (is_array($value) && isset($value['formatted'])) {
                        $xml .= '<c r="'.$ref.'" s="1"/>';
                    } elseif (is_array($value) && isset($value['datetime'])) {
                        $xml .= '<c r="'.$ref.'" s="2"><v>'.$value['datetime'].'</v></c>';
                    } elseif (is_array($value)) {
                        $xml .= '<c r="'.$ref.'" s="1"><v>'.$value['date'].'</v></c>';
                    } elseif (is_bool($value)) {
                        $xml .= '<c r="'.$ref.'" t="b"><v>'.($value ? 1 : 0).'</v></c>';
                    } elseif (is_int($value) || is_float($value)) {
                        $xml .= '<c r="'.$ref.'"><v>'.$value.'</v></c>';
                    } else {
                        $strings[] = (string) $value;
                        $xml .= '<c r="'.$ref.'" t="s"><v>'.(count($strings) - 1).'</v></c>';
                    }
                }
                $xml .= '</row>';
            }
            $sheetXml[$index] = $xml.'</sheetData></worksheet>';
        }

        $workbookSheets = '';
        $rels = '';
        $types = '';
        $states = [];
        foreach ($hidden as $key => $value) {
            is_int($key) ? $states[$value] = 'hidden' : $states[$key] = $value;
        }
        $i = 0;
        foreach (array_keys($sheets) as $name) {
            $i++;
            $state = isset($states[$name]) ? ' state="'.$states[$name].'"' : '';
            $workbookSheets .= '<sheet name="'.$name.'" sheetId="'.$i.'"'.$state.' r:id="rId'.$i.'"/>';
            $rels .= '<Relationship Id="rId'.$i.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.$i.'.xml"/>';
            $types .= '<Override PartName="/xl/worksheets/sheet'.$i.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }
        $rels .= '<Relationship Id="rIdS" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/>';
        $rels .= '<Relationship Id="rIdY" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';

        $path = sys_get_temp_dir().'/lt-import-'.uniqid().'.'.$extension;
        $zip = new \ZipArchive;
        $zip->open($path, \ZipArchive::CREATE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'.$types.'<Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>'.$workbookSheets.'</sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$rels.'</Relationships>');
        $numFmts = '';
        $customXfs = '';
        foreach ($customFormats as $i => $format) {
            $numFmts .= '<numFmt numFmtId="'.(164 + $i).'" formatCode="'.htmlspecialchars($format, ENT_XML1 | ENT_QUOTES).'"/>';
            $customXfs .= '<xf numFmtId="'.(164 + $i).'" applyNumberFormat="1"/>';
        }
        $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'.($numFmts !== '' ? '<numFmts>'.$numFmts.'</numFmts>' : '').'<cellXfs count="'.(3 + count($customFormats)).'"><xf numFmtId="0"/><xf numFmtId="14" applyNumberFormat="1"/><xf numFmtId="22" applyNumberFormat="1"/>'.$customXfs.'</cellXfs></styleSheet>');
        $shared = '';
        foreach ($strings as $string) {
            $shared .= '<si><t xml:space="preserve">'.htmlspecialchars($string, ENT_XML1).'</t></si>';
        }
        $zip->addFromString('xl/sharedStrings.xml', '<?xml version="1.0" encoding="UTF-8"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="'.count($strings).'" uniqueCount="'.count($strings).'">'.$shared.'</sst>');
        foreach ($sheetXml as $i => $xml) {
            $zip->addFromString('xl/worksheets/sheet'.$i.'.xml', $xml);
        }
        $zip->close();
        $this->files[] = $path;

        return $path;
    }

    /**
     * Asserts that reading fails with the message key.
     */
    private function assertRefused(string $path, string $messageKey, ?FileReader $reader = null): void
    {
        try {
            ($reader ?? $this->reader())->read($path);
            $this->fail('expected '.$messageKey);
        } catch (ImportFileException $e) {
            $this->assertStringStartsWith($messageKey, $e->getMessage());
        }
    }

    public function test_jira_repeated_columns_get_numbered_headings(): void
    {
        $table = $this->reader()->read($this->file("Summary,Issue key,Labels,Labels,Labels\nFix login,WEB-1,auth,urgent,\nNew logo,WEB-2,design,,\n"));

        $this->assertSame(['Summary', 'Issue key', 'Labels', 'Labels (2)', 'Labels (3)'], $table->headers);
        $this->assertSame('urgent', $table->rows[0]['Labels (2)']);
        $this->assertSame(',', $table->delimiter);
        $this->assertSame('2', $table->rows[0][ImportTable::ROW_KEY]);
    }

    public function test_numbered_headings_never_collide_with_existing_ones_or_the_row_number(): void
    {
        $table = $this->reader()->read($this->file('Labels,Labels,Labels (2),'.ImportTable::ROW_KEY.'
a,b,c,d
'));

        $this->assertSame(['Labels', 'Labels (2)', 'Labels (2) (2)', ImportTable::ROW_KEY.' (2)'], $table->headers);
        $this->assertSame(['a', 'b', 'c', 'd'], array_values(array_diff_key($table->rows[0], [ImportTable::ROW_KEY => 0])), 'every column keeps its values');
        $this->assertSame('2', $table->rows[0][ImportTable::ROW_KEY]);
    }

    public function test_many_columns_with_one_heading_are_numbered_in_one_pass(): void
    {
        // A heading that is taken already, and one that differs only in case.
        $table = $this->reader()->read($this->file("Notes,Notes (2),Notes,notes\na,b,c,d\n"));
        $this->assertSame(['Notes', 'Notes (2)', 'Notes (3)', 'notes (4)'], $table->headers);

        // 20,000 columns named alike: counting up from 2 for each took half a minute before.
        $count = 20000;
        $start = microtime(true);
        $table = $this->reader()->read($this->file(implode(',', array_fill(0, $count, 'Notes'))."\n".implode(',', array_fill(0, $count, 'x'))."\n"));
        $this->assertSame('Notes ('.$count.')', end($table->headers));
        $this->assertCount($count, array_unique($table->headers));
        $this->assertLessThan(10.0, microtime(true) - $start, 'far below the time a quadratic count takes');
    }

    public function test_semicolons_tabs_and_quoted_separators(): void
    {
        $semicolons = $this->reader()->read($this->file("Titel;Projekt;Stunden\n\"Angebot, neu\";Website;2,5\nRechnung;Website;1\n"));
        $this->assertSame(';', $semicolons->delimiter);
        $this->assertSame('Angebot, neu', $semicolons->rows[0]['Titel'], 'a comma inside quotes is not a separator');
        $this->assertSame('2,5', $semicolons->rows[0]['Stunden']);

        $tabs = $this->reader()->read($this->file("Title\tStatus\nOne\tDone\n", 'tsv'));
        $this->assertSame("\t", $tabs->delimiter);
        $this->assertSame('Done', $tabs->rows[0]['Status']);

        $multiline = "Title,Description\nOne,\"Steps:\na;b\nc;d\ne;f\"\nTwo,\"x;y\nz;w\"\n";
        $this->assertSame(',', $this->reader()->read($this->file($multiline))->delimiter, 'separators in a quoted cell over several lines do not count');
    }

    public function test_a_quote_inside_an_unquoted_cell_does_not_hide_the_separators(): void
    {
        // Inch marks: a quote in the middle of a cell is a character, not the start of a quoted cell.
        $pair = "Screen 1\" model,first description\nOther 1,27\" monitor;desk;chair\n";
        $table = $this->reader()->read($this->file("Title,Description\n".str_repeat($pair, 5)));

        $this->assertSame(',', $table->delimiter);
        $this->assertSame(['Title', 'Description'], $table->headers);
        $this->assertSame('27" monitor;desk;chair', $table->rows[1]['Description']);
    }

    public function test_encodings_are_converted_to_utf8(): void
    {
        $windows = $this->reader()->read($this->file("Title,Owner\nCaf\xE9 menu,Ren\xE9e\n"));
        $this->assertSame('Windows-1252', $windows->encoding);
        $this->assertSame('Café menu', $windows->rows[0]['Title']);

        $utf16 = $this->reader()->read($this->file("\xFF\xFE".mb_convert_encoding("Title\tOwner\nNaïve plan\tZoë\n", 'UTF-16LE', 'UTF-8'), 'txt'));
        $this->assertSame('UTF-16LE', $utf16->encoding);
        $this->assertSame(['Title', 'Owner'], $utf16->headers);
        $this->assertSame('Zoë', $utf16->rows[0]['Owner']);

        $bom = $this->reader()->read($this->file("\xEF\xBB\xBFTitle,Owner\nOne,Ada\n"));
        $this->assertSame('Title', $bom->headers[0], 'the byte order mark is not part of the first heading');
    }

    public function test_rows_above_the_table_are_skipped_and_row_numbers_match_the_sheet(): void
    {
        $csv = "Plan name,Website relaunch\nExported,2026-11-23\n\nTask Name,Bucket Name,Progress,Assigned To\nHero image,Design,Not started,Ada\n,,,\nFooter,Build,In progress,Ben\n";
        $table = $this->reader()->read($this->file($csv));

        $this->assertSame(4, $table->headerRow);
        $this->assertSame(2, $table->rowsAbove, 'the preview says two filled rows are above the headings');
        $this->assertSame(['Task Name', 'Bucket Name', 'Progress', 'Assigned To', 'Plan name'], $table->headers, 'the plan\'s name above the table becomes a column');
        $this->assertSame(['Website relaunch', 'Website relaunch'], array_column($table->rows, 'Plan name'), 'in every row');
        $this->assertSame(2, $table->rowCount(), 'the empty row is skipped');
        $this->assertSame(['5', '7'], array_column($table->rows, ImportTable::ROW_KEY));

        $override = $this->reader()->read($this->file($csv), null, 1);
        $this->assertSame(1, $override->headerRow, 'the person can pick another heading row');
        $this->assertSame('Plan name', $override->headers[0]);
        $this->assertNotContains('Plan name (2)', $override->headers, 'no second Plan name column when the headings are that row');

        $titled = $this->reader()->read($this->file("Garden plan\nExported,2026-11-23\n\nTask Name,Bucket Name,Progress,Assigned To\nWeed,Beds,Not started,Ada\n"));
        $this->assertSame(['Task Name', 'Bucket Name', 'Progress', 'Assigned To'], $titled->headers, 'a title or other details above the table add no column');

        $own = $this->reader()->read($this->file("Plan name,Website relaunch\n\nTask Name,Plan Name,Progress,Assigned To\nHero image,Old site,Not started,Ada\n"));
        $this->assertSame(['Task Name', 'Plan Name', 'Progress', 'Assigned To'], $own->headers, 'a table with its own Plan name column keeps it');
        $this->assertSame('Old site', $own->rows[0]['Plan Name']);
    }

    public function test_a_sparse_heading_row_can_be_chosen_when_detection_skips_it(): void
    {
        $csv = "Title,,\nOne,Ada,note\nTwo,Ben,memo\n";

        $guessed = $this->reader()->read($this->file($csv));
        $this->assertSame(2, $guessed->headerRow, 'one heading of three looks like a title above the table');
        $this->assertSame(1, $guessed->rowsAbove, 'so the preview says a row is left above the headings');

        $chosen = $this->reader()->read($this->file($csv), null, 1);
        $this->assertSame(['Title', 'label.import_column_letter|B', 'label.import_column_letter|C'], $chosen->headers);
        $this->assertSame(2, $chosen->rowCount());
        $this->assertSame(0, $chosen->rowsAbove);
    }

    public function test_the_heading_row_choices_are_the_rows_that_hold_something_by_their_number(): void
    {
        // A title, 20 blank rows, then the table: the headings are on row 23.
        $csv = "Quarterly report\nQ4 2026\n".str_repeat("\n", 20)."Title,Owner,Project\nOne,Ada,Web\nTwo,Ben,Web\n";

        $table = $this->reader()->read($this->file($csv));

        $this->assertSame(23, $table->headerRow);
        $this->assertSame([1 => 'Quarterly report', 2 => 'Q4 2026', 23 => 'Title, Owner, Project', 24 => 'One, Ada, Web'], $table->headerRowChoices, 'blank rows are no choice and the last row would leave nothing to import');

        $stored = ImportTable::fromArray(json_decode((string) json_encode($table->toArray()), true));
        $this->assertSame($table->headerRowChoices, $stored->headerRowChoices, 'the choices survive between requests');

        // A row picked by hand far down is a choice too, so the page can show it as chosen.
        $grid = "Title,Owner\n".implode('', array_map(fn (int $n): string => "Row {$n},Ada\n", range(1, 30)));
        $this->assertArrayHasKey(26, $this->reader()->read($this->file($grid), null, 26)->headerRowChoices);
    }

    public function test_the_only_data_row_is_never_taken_for_the_headings(): void
    {
        // One heading of three looks like a title, but the row under it is the file's only data
        // row: taking that for the headings would leave nothing to import and reject the upload.
        $table = $this->reader()->read($this->file("Title,,\nOne,Ada,note\n"));

        $this->assertSame(1, $table->headerRow);
        $this->assertSame(['Title', 'label.import_column_letter|B', 'label.import_column_letter|C'], $table->headers);
        $this->assertSame(1, $table->rowCount());
    }

    public function test_a_heading_never_stands_in_for_the_imports_own_columns(): void
    {
        $table = $this->reader()->read($this->file("Title,__importedId\nOne,777\n"));

        $this->assertSame(['Title', '__importedId (2)'], $table->headers);
        $this->assertSame('777', $table->rows[0]['__importedId (2)']);
    }

    public function test_unnamed_columns_and_invisible_characters(): void
    {
        $table = $this->reader()->read($this->file("Title,\u{00A0}Owner\u{200B},,\nOne,Ada,,note\n"));

        $this->assertSame(['Title', 'Owner', 'label.import_column_letter|D'], $table->headers, 'column C has no heading and no value');
        $this->assertSame('note', $table->rows[0]['label.import_column_letter|D']);
    }

    public function test_values_keep_the_characters_inside_them(): void
    {
        $table = $this->reader()->read($this->file("Title,Owner\n\u{200B}Dev 👩\u{200D}💻\u{00A0},10\u{00A0}%\n"));

        $this->assertSame("Dev 👩\u{200D}💻", $table->rows[0]['Title'], 'invisible characters at the ends go, the emoji joiner stays');
        $this->assertSame("10\u{00A0}%", $table->rows[0]['Owner']);
    }

    public function test_a_heading_far_to_the_right_does_not_add_the_empty_columns_before_it(): void
    {
        $rows = [['Title'], ['One'], ['Two']];
        $rows[0][16383] = 'Notes';
        $table = $this->reader()->read($this->xlsx(['Sheet1' => $rows]));

        $this->assertSame(['Title', 'Notes'], $table->headers);
        $this->assertSame(['Title' => 'One', 'Notes' => '', ImportTable::ROW_KEY => '2'], $table->rows[0]);

        $wide = $this->file("A,B,C,D\n1\n2\n3\n");
        $this->assertRefused($wide, 'notification.import_file_too_large', $this->reader(maxCells: 10));
    }

    public function test_a_pipe_in_a_heading_does_not_break_mapping(): void
    {
        $table = $this->reader()->read($this->file("Title;Size | Effort\nOne;M\n"));

        $this->assertSame('Size / Effort', $table->headers[1]);
    }

    public function test_excel_workbooks_with_dates_hidden_sheets_and_rows_above_the_table(): void
    {
        $path = $this->xlsx([
            'Notes' => [],
            'Tasks' => [
                ['Plan name', 'Website relaunch'],
                ['Date of export', ['date' => 46349.0]],
                [],
                ['Task Name', 'Due date', 'Start', 'Effort', 'Done'],
                ['Hero image', ['date' => 46361.0], ['date' => 46351.395833333], 3, false],
                ['Footer', '', '', 2.5, true],
            ],
            'Archive' => [['Old', 'Stuff'], ['a', 'b']],
        ], ['Archive']);

        $table = $this->reader()->read($path);

        $this->assertSame('xlsx', $table->format);
        $this->assertSame([0 => 'Notes', 1 => 'Tasks'], $table->sheetNames, 'hidden sheets are not offered');
        $this->assertSame('Tasks', $table->sheetName(), 'the first sheet with data is read');
        $this->assertSame(4, $table->headerRow);
        $this->assertSame('2026-12-05', $table->rows[0]['Due date'], 'a date cell without a time is a date');
        $this->assertSame('2026-11-25 09:30:00', $table->rows[0]['Start']);
        $this->assertSame('3', $table->rows[0]['Effort']);
        $this->assertSame('2.5', $table->rows[1]['Effort']);
        $this->assertSame('FALSE', $table->rows[0]['Done']);
        $this->assertSame(['5', '6'], array_column($table->rows, ImportTable::ROW_KEY));
    }

    public function test_excel_dates_that_are_no_dates_or_round_up_read_as_excel_shows_them(): void
    {
        $date = fn (float $number): array => ['number' => $number, 'format' => 'yyyy-mm-dd'];
        $dateTime = fn (float $number): array => ['number' => $number, 'format' => 'yyyy-mm-dd hh:mm'];
        $table = $this->reader()->read($this->xlsx(['Tasks' => [
            ['Title', 'Due', 'Start'],
            ['Day 0', $date(0), $dateTime(0.5)],
            ['Negative', $date(-3), $dateTime(-3)],
            ['Almost midnight', $date(46361.9999999), $dateTime(46361.9999999)],
        ]]));

        $this->assertSame('', $table->rows[0]['Due'], 'day 0 (Excel shows 1900-01-00) is no date, not 1970-01-01');
        $this->assertSame('12:00:00', $table->rows[0]['Start'], 'day 0 with a time is that time of day');
        $this->assertSame('-3', $table->rows[1]['Due'], 'Excel can\'t show a negative date: the check step reports the number');
        $this->assertSame('2026-12-05', $table->rows[2]['Due'], 'without a time, the day Excel shows');
        $this->assertSame('2026-12-06 00:00:00', $table->rows[2]['Start'], 'with a time, rounded to the next midnight as Excel shows it');
    }

    public function test_very_hidden_and_formatted_only_sheets_are_not_picked(): void
    {
        $path = $this->xlsx([
            'Lookup' => [['Code', 'Name'], ['a', 'b']],
            'Blank' => [[['formatted' => true], ['formatted' => true]], [['formatted' => true]]],
            'Tasks' => [['Title'], ['One']],
        ], ['Lookup' => 'veryHidden']);

        $table = $this->reader()->read($path);

        $this->assertSame([1 => 'Blank', 2 => 'Tasks'], $table->sheetNames, 'a very hidden sheet is not offered');
        $this->assertSame('Tasks', $table->sheetName(), 'a sheet with formatting but no values is skipped');
    }

    public function test_times_durations_and_coloured_numbers_read_as_they_show(): void
    {
        $path = $this->xlsx(['Sheet1' => [
            ['Title', 'Meeting', 'Spent', 'Budget', 'Lap', 'Month', 'Year'],
            ['One', ['number' => 0.5, 'format' => 'h:mm AM/PM'], ['number' => 1.25, 'format' => '[h]:mm'], ['number' => 12.5, 'format' => '[Magenta]0.00'], ['number' => 0.0034722222, 'format' => 'mm:ss'], ['number' => 46357, 'format' => 'mmm yyyy'], ['number' => 46357, 'format' => 'yyyy']],
            ['Two', ['number' => 46357.75, 'format' => 'hh:mm'], ['number' => -0.5, 'format' => '[h]:mm:ss'], ['number' => 3, 'format' => '#,##0 "days"'], '', '', ''],
        ]]);

        $rows = $this->reader()->read($path)->rows;

        $this->assertSame('12:00', $rows[0]['Meeting'], 'a time of day, not 1970-01-01 12:00:00');
        $this->assertSame('18:00', $rows[1]['Meeting'], 'a date-time shown as a time is its time');
        $this->assertSame('30:00', $rows[0]['Spent'], 'a duration counts all its hours, not 1899-12-31 06:00:00');
        $this->assertSame('-12:00:00', $rows[1]['Spent']);
        $this->assertSame('12.5', $rows[0]['Budget'], 'the m in [Magenta] is no month');
        $this->assertSame('3', $rows[1]['Budget'], 'quoted text is no format');
        $this->assertSame('00:05:00', $rows[0]['Lap'], 'm next to s is minutes');
        $this->assertSame('2026-12-01', $rows[0]['Month']);
        $this->assertSame('2026-12-01', $rows[0]['Year'], 'a year-only format is a date too');
    }

    public function test_numbers_keep_the_leading_zeros_and_digits_excel_shows(): void
    {
        // Written as Excel stores them: the raw value in <v>, the look in the format.
        $path = $this->xlsx(['Sheet1' => [
            ['Title', 'Id', 'Phone', 'Zip', 'Amount', 'Plain'],
            ['One', ['number' => '123', 'format' => '000000'], ['number' => '1701234567', 'format' => '00000000000'], ['number' => '1234', 'format' => '00000-0000'], ['number' => '123456789.123456', 'format' => '0.000000'], ['number' => '42', 'format' => '0']],
            ['Two', ['number' => '-7', 'format' => '[Red]0000'], ['number' => '1234567', 'format' => '000'], '', ['number' => '12.199999999999999', 'format' => '0.0'], ['number' => '-1.0000000000000001E-6', 'format' => '0.000000']],
        ]]);

        $rows = $this->reader()->read($path)->rows;

        $this->assertSame('000123', $rows[0]['Id'], 'an id kept as a number with zeros in front reads as Excel shows it');
        $this->assertSame('01701234567', $rows[0]['Phone']);
        $this->assertSame('-0007', $rows[1]['Id'], 'a colour is no part of the zeros');
        $this->assertSame('1234567', $rows[1]['Phone'], 'a number longer than its zeros keeps all its digits');
        $this->assertSame('1234', $rows[0]['Zip'], 'a format with more than zeros keeps the number as it is');

        // Written as 123.0 or 1.23E2 by another program: still the whole number, padded.
        $other = $this->xlsx(['Sheet1' => [['Title', 'Id', 'Code'], ['One', ['number' => '123.0', 'format' => '000000'], ['number' => '1.23E2', 'format' => '00000']]]]);
        $row = $this->reader()->read($other)->rows[0];
        $this->assertSame(['000123', '00123'], [$row['Id'], $row['Code']]);
        $this->assertSame('42', $rows[0]['Plain']);
        $this->assertSame('123456789.123456', $rows[0]['Amount'], '15 significant digits, as Excel shows, not PHP\'s 14');
        $this->assertSame('12.2', $rows[1]['Amount'], 'the float noise past 15 digits is not shown');
        $this->assertSame('-0.000001', $rows[1]['Plain'], 'a small number is written out, not as -1.0E-6');
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: bool}>
     */
    public static function numberFormats(): array
    {
        return [
            'general' => ['General', 'number', false],
            'percent' => ['0.00%', 'number', false],
            'red negatives' => ['#,##0.00;[Red]-#,##0.00', 'number', false],
            'currency locale' => ['[$€-2] #,##0.00', 'number', false],
            'escaped h' => ['\\h0', 'number', false],
            'padding' => ['_(#,##0_)', 'number', false],
            'scientific' => ['0.00E+00', 'number', false],
            'date' => ['mm-dd-yy', 'date', false],
            'locale date' => ['[$-409]mmmm d, yyyy', 'date', false],
            'weekday' => ['dddd', 'date', false],
            'month name' => ['mmmm', 'date', false],
            'date-time' => ['m/d/yy h:mm', 'date', true],
            'date with AM/PM' => ['d/m/yyyy h AM/PM', 'date', true],
            'time' => ['h:mm', 'time', false],
            'time with seconds' => ['hh:mm:ss', 'time', true],
            'AM/PM time' => ['h:mm AM/PM', 'time', false],
            'minutes and seconds' => ['mm:ss', 'time', true],
            'hours elapsed' => ['[h]:mm', 'duration', false],
            'hours elapsed with seconds' => ['[h]:mm:ss', 'duration', true],
            'minutes elapsed' => ['[mm]:ss', 'duration', true],
        ];
    }

    /**
     * @dataProvider numberFormats
     */
    public function test_a_number_format_says_what_its_numbers_are(string $format, string $kind, bool $showsMore): void
    {
        $this->assertSame([$kind, $showsMore], FileReader::numberKind($format));
    }

    public function test_midnight_stays_a_time_when_the_cell_shows_one(): void
    {
        $path = $this->xlsx(['Sheet1' => [
            ['Title', 'Due', 'Starts', 'Typed'],
            ['One', ['date' => 46361.0], ['datetime' => 46361.0], '2026-12-05 00:00:00'],
        ]]);

        $row = $this->reader()->read($path)->rows[0];

        $this->assertSame('2026-12-05', $row['Due'], 'a date format: a date');
        $this->assertSame('2026-12-05 00:00:00', $row['Starts'], 'a date-time format: midnight is kept');
        $this->assertSame('2026-12-05 00:00:00', $row['Typed'], 'text is kept as typed');
    }

    public function test_the_person_can_pick_another_sheet(): void
    {
        $path = $this->xlsx(['First' => [['A', 'B'], ['1x', '2x']], 'Second' => [['C', 'D'], ['3x', '4x']]]);

        $table = $this->reader()->read($path, 1);

        $this->assertSame(['C', 'D'], $table->headers);
        $this->assertSame(1, $table->sheetIndex);
    }

    public function test_a_cover_sheet_with_only_a_title_does_not_block_the_workbook(): void
    {
        $path = $this->xlsx(['Cover' => [['Quarterly report']], 'Data' => [['Title', 'Owner'], ['Launch', 'Ada'], ['Ship', 'Ben']]]);

        $table = $this->reader()->read($path);

        $this->assertSame(1, $table->sheetIndex, 'the first sheet that holds a table');
        $this->assertSame(['Title', 'Owner'], $table->headers);
        $this->assertSame(['Cover', 'Data'], array_values($table->sheetNames), 'the cover stays a choice');

        // Without a table anywhere, the first sheet with a value is read (and says it has no rows).
        $this->assertRefused($this->xlsx(['Empty' => [], 'Cover' => [['Quarterly report']]]), 'notification.import_file_no_rows');
    }

    public function test_the_format_comes_from_the_content_not_the_name(): void
    {
        $renamed = $this->xlsx(['Sheet1' => [['Title'], ['From Excel']]], [], 'csv');
        $this->assertSame('xlsx', $this->reader()->read($renamed)->format);

        $this->assertRefused($this->file("\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1old excel", 'xls'), 'notification.import_file_xls');

        $zip = sys_get_temp_dir().'/lt-import-'.uniqid().'.xlsx';
        $archive = new \ZipArchive;
        $archive->open($zip, \ZipArchive::CREATE);
        $archive->addFromString('word/document.xml', '<document/>');
        $archive->close();
        $this->files[] = $zip;
        $this->assertRefused($zip, 'notification.import_file_not_workbook');
    }

    public function test_the_plan_name_column_counts_toward_the_cell_limit_only_when_it_is_added(): void
    {
        $language = $this->make(Language::class, ['__' => fn (string $index, string $default = ''): string => $index.'|%s']);
        $grid = fn (string $second): array => [1 => [0 => 'Plan name', 1 => 'Website'], 3 => [0 => 'Task Name', 1 => $second, 2 => 'Progress', 3 => 'Owner'], 4 => [0 => 'A', 1 => 'x', 2 => 'New', 3 => 'Ada'], 5 => [0 => 'B', 1 => 'y', 2 => 'New', 3 => 'Ben']];

        $own = (new TableBuilder($language))->build($grid('Plan Name'), 'csv', null, 8);
        $this->assertSame(['Task Name', 'Plan Name', 'Progress', 'Owner'], $own->headers, 'its own Plan name column: 2 rows of 4 cells fit 8');

        $added = (new TableBuilder($language))->build($grid('Bucket'), 'csv', null, 10);
        $this->assertSame('Plan name', $added->headers[4], 'the added column: 2 rows of 5 cells fit 10');

        $this->expectException(ImportFileException::class);
        (new TableBuilder($language))->build($grid('Bucket'), 'csv', null, 8);
    }

    public function test_files_over_the_limits_are_refused_before_they_are_read(): void
    {
        $this->assertRefused($this->file("Title,Owner\nOne,Ada\nTwo,Ben\n"), 'notification.import_file_too_large', $this->reader(maxCells: 4));

        $workbook = $this->xlsx(['Sheet1' => [['Title'], [str_repeat('x', 5000)]]]);
        $this->assertRefused($workbook, 'notification.import_file_too_large', $this->reader(maxUnpackedBytes: 2000));

        $cells = $this->xlsx(['Sheet1' => [['Title', 'Owner'], ['One', 'Ada'], ['Two', 'Ben']]]);
        $this->assertRefused($cells, 'notification.import_file_too_large', $this->reader(maxCells: 4));
    }

    public function test_one_long_text_in_many_cells_counts_once_per_cell(): void
    {
        // Every cell points at the same 5,000-character text: 5 KB in the file, 5 KB per cell in the table.
        $workbook = function (int $rows): string {
            $path = $this->xlsx(['Sheet1' => [['Title'], [str_repeat('x', 5000)]]]);
            $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="s"><v>0</v></c></row>';
            for ($r = 2; $r <= $rows + 1; $r++) {
                $xml .= '<row r="'.$r.'"><c r="A'.$r.'" t="s"><v>1</v></c></row>';
            }
            $zip = new \ZipArchive;
            $zip->open($path);
            $zip->addFromString('xl/worksheets/sheet1.xml', $xml.'</sheetData></worksheet>');
            $zip->close();

            return $path;
        };

        $this->assertCount(10, $this->reader(maxUnpackedBytes: 100000)->read($workbook(10))->rows);
        $this->assertRefused($workbook(40), 'notification.import_file_too_large', $this->reader(maxUnpackedBytes: 100000));
    }

    public function test_one_long_heading_over_many_rows_counts_once_per_row(): void
    {
        // Every stored row repeats the headings: a 6,000-character heading over 100 rows is a
        // 6 KB file but about 600 KB as stored.
        $file = fn (int $rows): string => $this->file(str_repeat('h', 6000)."\n".str_repeat("x\n", $rows));

        $this->assertCount(20, $this->reader(maxUnpackedBytes: 200000)->read($file(20))->rows);
        $this->assertRefused($file(100), 'notification.import_file_too_large', $this->reader(maxUnpackedBytes: 200000));

        // Stored as JSON, a control character takes six bytes: 30 rows of 2,000 of them are
        // 60 KB in the file but about 360 KB as stored.
        $escaped = $this->file("Title\n".str_repeat('"'.str_repeat("\x01", 2000)."\"\n", 30));
        $this->assertRefused($escaped, 'notification.import_file_too_large', $this->reader(maxUnpackedBytes: 200000));
    }

    public function test_dates_in_the_first_cell_style_read_as_dates_and_plain_numbers_stay_as_written(): void
    {
        // Another program than Excel made the first cell style a date: cells without a style use it.
        $dated = $this->workbookWithSecondColumn('<c r="B2"><v>46361</v></c><c r="C2" s="0"><v>46361</v></c>', '<xf numFmtId="14" applyNumberFormat="1"/>');
        $row = $this->reader()->read($dated)->rows[0];
        $this->assertSame('2026-12-05', $row['Due'], 'a cell without a style');
        $this->assertSame('2026-12-05', $row['Start'], 'a cell with style 0');

        // Excel's own style 0 is General: a long id stays as written, not rounded. So does one
        // in a style that only changes the font (still General).
        $general = $this->workbookWithSecondColumn('<c r="B2"><v>9007199254740993</v></c><c r="C2" s="1"><v>9007199254740993</v></c>', '<xf numFmtId="0"/><xf numFmtId="0" fontId="1" applyFont="1"/>');
        $row = $this->reader()->read($general)->rows[0];
        $this->assertSame('9007199254740993', $row['Due']);
        $this->assertSame('9007199254740993', $row['Start'], 'a styled cell in General');
    }

    public function test_unstyled_decimals_keep_excels_digits_and_early_dates_match_the_calendar(): void
    {
        $plain = $this->workbookWithSecondColumn('<c r="B2"><v>123456789.123456</v></c><c r="C2"><v>0.30000000000000004</v></c>', '<xf numFmtId="0"/>');
        $row = $this->reader()->read($plain)->rows[0];
        $this->assertSame('123456789.123456', $row['Due'], '15 significant digits, as Excel shows, without a style too');
        $this->assertSame('0.3', $row['Start']);

        // Excel counts a 29 February 1900 that never was: its day 1 is 1900-01-01, day 59 is
        // 28 February, and day 61 is 1 March.
        $early = $this->xlsx(['Sheet1' => [['Title', 'Due'], ['A', ['date' => 1]], ['B', ['date' => 59]], ['C', ['date' => 61]]]]);
        $this->assertSame(['1900-01-01', '1900-02-28', '1900-03-01'], array_column($this->reader()->read($early)->rows, 'Due'));
    }

    public function test_a_workbook_counting_from_1904_reads_its_dates_whichever_way_it_says_so(): void
    {
        foreach (['1', 'true'] as $flag) {
            $path = $this->xlsx(['Sheet1' => [['Title', 'Due'], ['Launch', ['date' => 44895]]]]);
            $zip = new \ZipArchive;
            $zip->open($path);
            $workbook = (string) $zip->getFromName('xl/workbook.xml');
            $zip->addFromString('xl/workbook.xml', str_replace('<sheets>', '<workbookPr date1904="'.$flag.'"/><sheets>', $workbook));
            $zip->close();

            $this->assertSame('2026-12-01', $this->reader()->read($path)->rows[0]['Due'], 'date1904="'.$flag.'"');
        }
    }

    public function test_excel_escapes_in_text_are_read(): void
    {
        $path = $this->xlsx(['Sheet1' => [
            ['Title', 'Notes'],
            ['Launch', "First line_x000D_\nSecond line"],
            ['Docs', 'Keep _x005F_x000D_ as written, and a_x0009_tab'],
            ['Fun', 'Launch _xD83D__xDE00_ at _x0030_9:00, _xD800_ alone'],
        ]]);

        $rows = $this->reader()->read($path)->rows;
        $this->assertSame("First line\r\nSecond line", $rows[0]['Notes'], 'a line break Excel wrote as _x000D_');
        $this->assertSame("Keep _x000D_ as written, and a\ttab", $rows[1]['Notes'], '_x005F_ is an underscore');
        $this->assertSame('Launch 😀 at 09:00, _xD800_ alone', $rows[2]['Notes'], 'an emoji is two escapes read together, 0 is a character, and half an emoji stays as written');
    }

    public function test_a_first_cell_style_of_zeros_keeps_the_leading_zeros(): void
    {
        // Another program than Excel gave the first cell style the format 000000.
        $zeros = $this->workbookWithSecondColumn('<c r="B2"><v>123</v></c><c r="C2" s="0"><v>1234567</v></c>', '<xf numFmtId="164" applyNumberFormat="1"/>', '<numFmts count="1"><numFmt numFmtId="164" formatCode="000000"/></numFmts>');
        $row = $this->reader()->read($zeros)->rows[0];
        $this->assertSame('000123', $row['Due'], 'a cell without a style');
        $this->assertSame('1234567', $row['Start'], 'longer than its zeros: all its digits');
    }

    /**
     * A workbook with headings Title, Due and Start, one row titled Launch whose Due and Start
     * cells are given, and one cell style (with its own number formats, when given).
     */
    private function workbookWithSecondColumn(string $cells, string $firstStyle, string $numFmts = ''): string
    {
        $path = $this->xlsx(['Sheet1' => [['Title', 'Due', 'Start'], ['Launch']]]);
        $zip = new \ZipArchive;
        $zip->open($path);
        $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'.$numFmts.'<cellXfs count="1">'.$firstStyle.'</cellXfs></styleSheet>');
        $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
            .'<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c><c r="C1" t="s"><v>2</v></c></row>'
            .'<row r="2"><c r="A2" t="s"><v>3</v></c>'.$cells.'</row>'
            .'</sheetData></worksheet>');
        $zip->close();

        return $path;
    }

    public function test_a_workbook_part_that_declares_entities_is_refused(): void
    {
        $laughs = '<?xml version="1.0" encoding="UTF-8"?><!DOCTYPE sst [<!ENTITY a "aaaaaaaaaa"><!ENTITY b "&a;&a;&a;&a;&a;&a;&a;&a;&a;&a;">]>'
            .'<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="2" uniqueCount="2"><si><t>Title</t></si><si><t>&b;</t></si></sst>';
        $withSharedStrings = function (string $sharedStrings): string {
            $path = $this->xlsx(['Sheet1' => [['Title'], ['Launch']]]);
            $zip = new \ZipArchive;
            $zip->open($path);
            $zip->addFromString('xl/sharedStrings.xml', $sharedStrings);
            $zip->close();

            return $path;
        };

        $this->assertRefused($withSharedStrings($laughs), 'notification.import_file_unreadable');
        // The same in UTF-16, with and without a byte order mark.
        $this->assertRefused($withSharedStrings("\xFF\xFE".mb_convert_encoding(str_replace('UTF-8', 'UTF-16', $laughs), 'UTF-16LE', 'UTF-8')), 'notification.import_file_unreadable');
        $this->assertRefused($withSharedStrings(mb_convert_encoding(str_replace('UTF-8', 'UTF-16', $laughs), 'UTF-16BE', 'UTF-8')), 'notification.import_file_unreadable');
        // An encoding whose markup can't be checked byte by byte.
        $this->assertRefused($withSharedStrings(str_replace('UTF-8', 'UTF-7', $laughs)), 'notification.import_file_unreadable');
        $this->assertRefused($withSharedStrings(mb_convert_encoding($laughs, 'UTF-32BE', 'UTF-8')), 'notification.import_file_unreadable');
        // Declarations hidden behind text SimpleXLSX removes before it parses ("xmlns=…").
        $hidden = str_replace(['<!DOCTYPE', '<!ENTITY'], ['<!DOxmlns="x"CTYPE', '<!ENTxmlns="x"ITY'], $laughs);
        $this->assertRefused($withSharedStrings($hidden), 'notification.import_file_unreadable');
        $this->assertRefused($withSharedStrings(str_replace('<!DOCTYPE', '<xmlns="x"!DOCTYPE', $laughs)), 'notification.import_file_unreadable');
        // A declaration the sheet-only cleanup would erase, in a part that cleanup never touches.
        // Still valid XML: the self-closing element the cleanup stops at sits inside the root.
        $behindDimension = str_replace(['<!DOCTYPE', '<!ENTITY', 'uniqueCount="2">'], ['<!-- <dimension --><!DOxmlns="x"CTYPE', '<!ENTxmlns="x"ITY', 'uniqueCount="2"><x/>'], $laughs);
        $this->assertRefused($withSharedStrings($behindDimension), 'notification.import_file_unreadable');

        // A workbook as Excel writes it reads as before.
        $this->assertSame('Launch', $this->reader()->read($withSharedStrings('<?xml version="1.0" encoding="UTF-8" standalone="yes"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="2" uniqueCount="2"><si><t>Title</t></si><si><t>Launch</t></si></sst>'))->rows[0]['Title']);
    }

    public function test_pictures_and_other_files_in_a_workbook_do_not_count_toward_its_size(): void
    {
        $path = $this->xlsx(['Sheet1' => [['Title', 'Owner'], ['Launch', 'Ada']]]);
        // A pasted screenshot, a thumbnail and an embedded file: none of them hold the table.
        $zip = new \ZipArchive;
        $zip->open($path);
        $zip->addFromString('xl/media/image1.png', random_bytes(150000));
        $zip->addFromString('docProps/thumbnail.jpeg', random_bytes(60000));
        $zip->addFromString('xl/embeddings/oleObject1.bin', random_bytes(60000));
        $zip->close();

        $table = $this->reader(maxUnpackedBytes: 100000)->read($path);

        $this->assertSame(['Title', 'Owner'], $table->headers);
        $this->assertSame('Ada', $table->rows[0]['Owner']);
    }

    public function test_a_csv_larger_than_the_limit_is_refused_before_it_is_read_whole(): void
    {
        $path = $this->file("Title\n".str_repeat("A long to-do title\n", 3000));

        try {
            $this->reader(maxUnpackedBytes: 50000)->read($path);
            $this->fail('expected the file to be refused');
        } catch (ImportFileException $e) {
            $this->assertStringStartsWith('notification.import_file_too_large', $e->getMessage());
        }

        $this->assertCount(3000, $this->reader()->read($path)->rows, 'under the usual limit it reads');
    }

    public function test_a_workbook_that_understates_its_size_is_refused_by_the_bytes_it_unpacks(): void
    {
        $path = $this->xlsx(['Sheet1' => [['Title'], [str_repeat('x', 200000)]]]);

        // Declare 100 bytes for every file, in the local headers and the central directory.
        $bytes = (string) file_get_contents($path);
        foreach (["PK\x03\x04" => 22, "PK\x01\x02" => 24] as $signature => $sizeOffset) {
            for ($at = strpos($bytes, $signature); $at !== false; $at = strpos($bytes, $signature, $at + 4)) {
                $bytes = substr_replace($bytes, pack('V', 100), $at + $sizeOffset, 4);
            }
        }
        file_put_contents($path, $bytes);

        try {
            $this->reader(maxUnpackedBytes: 50000)->read($path);
            $this->fail('expected the workbook to be refused');
        } catch (ImportFileException $e) {
            $this->assertMatchesRegularExpression('/^notification\.import_file_(too_large|unreadable)/', $e->getMessage());
        }
    }

    public function test_a_refused_workbook_leaves_no_copy_in_temp(): void
    {
        $copies = fn (): array => glob(sys_get_temp_dir().'/lt-xlsx*') ?: [];
        $before = $copies();

        // Refused while copying: the first parts were already added to the copy.
        $this->assertRefused($this->xlsx(['Sheet1' => [['Title'], [str_repeat('x', 5000)]]]), 'notification.import_file_too_large', $this->reader(maxUnpackedBytes: 2000));
        gc_collect_cycles();

        $this->assertSame([], array_values(array_diff($copies(), $before)));
    }

    public function test_empty_files_and_files_without_rows(): void
    {
        $this->assertRefused($this->file(" \n\n"), 'notification.import_file_empty');
        $this->assertRefused($this->file("Title,Owner\n"), 'notification.import_file_no_rows');
    }

    public function test_column_letters(): void
    {
        $this->assertSame(['A', 'Z', 'AA', 'AZ', 'ZZ', 'AAA'], array_map([TableBuilder::class, 'columnLetter'], [0, 25, 26, 51, 701, 702]));
    }

    public function test_csv_text_is_read_like_an_uploaded_file_and_leaves_no_copy(): void
    {
        $before = glob(sys_get_temp_dir().'/lt-import-*') ?: [];

        $table = $this->reader()->readText("Summary;Status\nLogin;To Do\n");

        $this->assertSame(['Summary', 'Status'], $table->headers, 'semicolons are read as in an upload');
        $this->assertSame((glob(sys_get_temp_dir().'/lt-import-*') ?: []), $before, 'no copy is left in temp');
    }

    public function test_a_monday_board_reads_as_one_table_with_its_headings_and_rows(): void
    {
        $csv = "Garden club,,,\n,,,\nSpring,,,\nName,Subitems,Person,Status\nFix the fence,Buy posts,Sam Rivera,Working on it\n"
            ."Subitems,Name,Owner,Status\n,Buy posts,Priya Nair,Done\n,,,\nSummer,,,\nName,Subitems,Person,Status\nHarvest party,,Ada Park,Stuck\n";

        $table = $this->reader()->readText($csv);

        $this->assertSame(['Name', 'Subitems', 'Person', 'Status', 'Group', 'Board', 'Parent item'], $table->headers);
        $this->assertSame(4, $table->headerRow);
        $this->assertSame(['5', '7', '11'], array_column($table->rows, ImportTable::ROW_KEY), 'every item and subitem with its sheet row');
        $this->assertSame(['Buy posts', 'Priya Nair', 'Done', 'Spring', 'Fix the fence'], [$table->rows[1]['Name'], $table->rows[1]['Person'], $table->rows[1]['Status'], $table->rows[1]['Group'], $table->rows[1]['Parent item']]);
        $this->assertSame('Summer', $table->rows[2]['Group']);
    }
}

<?php

namespace Unit\app\Domain\CsvImport\Services;

use Leantime\Core\Language;
use Leantime\Domain\Connector\Models\Integration;
use Leantime\Domain\Connector\Services\Integrations;
use Leantime\Domain\CsvImport\Exceptions\ImportFileException;
use Leantime\Domain\CsvImport\Services\CsvImport;
use Leantime\Domain\CsvImport\Services\FileReader;
use Leantime\Domain\CsvImport\Services\ImportFiles;
use Leantime\Domain\CsvImport\Services\TableBuilder;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Unit\TestCase;

/**
 * Unit tests for the CSV upload processing extracted from the
 * CsvImport Upload controller into the CsvImport service.
 */
final class CsvImportTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private ?string $tmpFile = null;

    protected function _after(): void
    {
        if ($this->tmpFile !== null && file_exists($this->tmpFile)) {
            unlink($this->tmpFile);
        }

        $this->tmpFile = null;
    }

    /**
     * Write the given CSV content to a temp file and wrap it in an UploadedFile.
     */
    private function makeCsvUpload(string $content): UploadedFile
    {
        $this->tmpFile = tempnam(sys_get_temp_dir(), 'csvimport_test_');
        file_put_contents($this->tmpFile, $content);

        return new UploadedFile($this->tmpFile, 'import.csv', 'text/csv', null, true);
    }

    /**
     * Build the service with a mocked Integrations dependency and the real reader and storage.
     */
    private function makeService(Integrations $integrationService): CsvImport
    {
        $language = $this->make(Language::class, ['__' => fn (string $index, string $default = ''): string => $index.'|%s']);

        return new CsvImport($integrationService, new FileReader(new TableBuilder($language), $language), new ImportFiles);
    }

    public function test_process_upload_keeps_the_rows_and_builds_the_integration_from_the_headings(): void
    {
        $captured = null;
        $integrationService = $this->make(Integrations::class, [
            'create' => function (object|array $object) use (&$captured): int {
                $captured = $object;

                return 77;
            },
        ]);

        $csv = "name,email,role\nAlice,alice@example.com,admin\nBob,bob@example.com,editor\n";
        $service = $this->makeService($integrationService);

        $id = $service->processUpload($this->makeCsvUpload($csv));

        $this->assertSame(77, $id);

        // Headings are stored as JSON: a heading may contain a comma.
        $this->assertInstanceOf(Integration::class, $captured);
        $this->assertSame('["name","email","role"]', $captured->fields);
        $this->assertSame(session(CsvImport::SESSION_FILE), $captured->meta, 'the record knows which upload it is for');

        // The rows live in a file named by the session, not in the session itself.
        $this->assertTrue(ImportFiles::isId(session(CsvImport::SESSION_FILE)));
        $this->assertNull(session('csv_records'));
        $records = $service->geValues();
        $this->assertCount(2, $records);
        $this->assertSame('Alice', $records[0]['name']);
        $this->assertSame('editor', $records[1]['role']);
        $this->assertSame(['name', 'email', 'role'], $service->getFields());
    }

    public function test_a_new_upload_replaces_the_previous_one(): void
    {
        $service = $this->makeService($this->make(Integrations::class, ['create' => fn (): int => 1]));

        $service->processUpload($this->makeCsvUpload("col\nfirst\n"));
        $first = session(CsvImport::SESSION_FILE);
        $service->processUpload($this->makeCsvUpload("col\nsecond\nthird\n"));

        $this->assertNull((new ImportFiles)->table($first), 'the earlier upload is removed');
        $this->assertSame(['second', 'third'], array_column($service->geValues(), 'col'));
    }

    public function test_the_person_can_read_the_upload_again_with_another_heading_row(): void
    {
        $patched = [];
        $service = $this->makeService($this->recordingIntegrations($patched));

        $id = $service->processUpload($this->makeCsvUpload("Report,Q4\nTitle,Owner\nOne,Ada\n"));
        $table = $service->rereadUpload($id, null, 2);

        $this->assertSame(['Title', 'Owner'], $table->headers);
        $this->assertSame([[$id, ['fields' => '["Title","Owner"]']]], $patched, 'the mapping step offers the new headings');
    }

    public function test_a_file_with_too_many_columns_is_refused_and_keeps_the_previous_upload(): void
    {
        $created = 0;
        $service = $this->makeService($this->make(Integrations::class, ['create' => function () use (&$created) {
            return ++$created;
        }]));
        $service->processUpload($this->makeCsvUpload("Title\nOne\n"));
        $previous = session(CsvImport::SESSION_FILE);

        // 6,000 headings take about 80 KB as stored; the record holds 64 KB.
        $headings = implode(',', array_map(fn (int $i): string => 'Heading '.$i, range(1, 6000)));
        try {
            $service->processUpload($this->makeCsvUpload($headings."\n".str_repeat('x,', 5999)."x\n"));
            $this->fail('expected the file to be refused');
        } catch (ImportFileException $e) {
            $this->assertSame(__('notification.import_file_too_many_columns'), $e->getMessage());
        }

        $this->assertSame(1, $created, 'no record for the refused file');
        $this->assertSame($previous, session(CsvImport::SESSION_FILE));
        $this->assertSame(['One'], array_column($service->geValues(), 'Title'), 'the previous upload is still there');
    }

    public function test_more_columns_than_the_matching_page_can_send_back_are_refused(): void
    {
        $max = CsvImport::maxMatchingColumns();
        if ($max === null) {
            $this->markTestSkipped('max_input_vars sets no limit here');
        }
        $service = $this->makeService($this->make(Integrations::class, ['create' => fn (): int => 1]));
        $file = fn (int $columns): UploadedFile => $this->makeCsvUpload(implode(',', array_map(fn (int $i): string => 'H'.$i, range(1, $columns)))."\n".str_repeat('x,', $columns - 1)."x\n");

        // Short headings, far below the stored size limit: only the number of columns counts.
        $this->assertSame(1, $service->processUpload($file($max)));
        try {
            $service->processUpload($file($max + 1));
            $this->fail('expected the file to be refused');
        } catch (ImportFileException $e) {
            $this->assertSame(__('notification.import_file_too_many_columns'), $e->getMessage());
        }
    }

    public function test_another_heading_row_with_too_many_columns_changes_nothing(): void
    {
        $patched = [];
        $service = $this->makeService($this->recordingIntegrations($patched));

        // Row 3 holds 30 headings of 3,000 characters: 90 KB as stored.
        $long = implode(',', array_map(fn (int $i): string => str_repeat((string) ($i % 10), 3000), range(1, 30)));
        $id = $service->processUpload($this->makeCsvUpload("Title,Owner\nOne,Ada\n".$long."\nTwo,Ben\n"));
        $before = $service->getFields();
        $patched = [];

        try {
            $service->rereadUpload($id, null, 3);
            $this->fail('expected the heading row to be refused');
        } catch (ImportFileException $e) {
            $this->assertSame(__('notification.import_file_too_many_columns'), $e->getMessage());
        }

        $this->assertSame([], $patched, 'the stored headings are unchanged');
        $this->assertSame($before, $service->getFields(), 'and so is the table they belong to');
    }

    public function test_an_upload_whose_record_cant_be_saved_keeps_the_previous_upload(): void
    {
        $results = [1, false];
        $service = $this->makeService($this->make(Integrations::class, ['create' => function () use (&$results) {
            return array_shift($results);
        }]));
        $service->processUpload($this->makeCsvUpload("Title\nOne\n"));
        $previous = session(CsvImport::SESSION_FILE);

        try {
            $service->processUpload($this->makeCsvUpload("Title\nTwo\n"));
            $this->fail('expected the upload to be refused');
        } catch (ImportFileException $e) {
            $this->assertSame(__('notification.import_file_not_saved'), $e->getMessage());
        }

        $this->assertSame($previous, session(CsvImport::SESSION_FILE), 'the session still names the previous upload');
        $this->assertSame(['One'], array_column($service->geValues(), 'Title'), 'and its files are still there');
    }

    public function test_a_heading_row_whose_headings_cant_be_saved_leaves_the_table_as_it_was(): void
    {
        $records = [];
        $service = $this->makeService($this->make(Integrations::class, [
            'create' => function (object|array $object) use (&$records): int {
                $records[1] = $object;

                return 1;
            },
            'get' => function (int $id) use (&$records) {
                return $records[$id] ?? false;
            },
            'patch' => fn (int $id, array $params): bool => false,
        ]));
        $id = $service->processUpload($this->makeCsvUpload("Report,Q4\nTitle,Owner\nOne,Ada\n"));
        $before = $service->getFields();

        try {
            $service->rereadUpload($id, null, 2);
            $this->fail('expected the change to be refused');
        } catch (ImportFileException $e) {
            $this->assertSame(__('notification.import_file_not_saved'), $e->getMessage());
        }

        $this->assertSame($before, $service->getFields(), 'the table is the one the stored headings belong to');
    }

    /**
     * Integrations that keep created records in memory, so get() returns what create() stored.
     *
     * @param  array<int, array{0: int, 1: array<string, mixed>}>  $patched  Filled with every patch.
     */
    private function recordingIntegrations(array &$patched): Integrations
    {
        $records = [];

        return $this->make(Integrations::class, [
            'create' => function (object|array $object) use (&$records): int {
                $id = count($records) + 1;
                $object->id = $id;
                $records[$id] = $object;

                return $id;
            },
            // A closure that uses $records by reference: an arrow function would copy it empty.
            'get' => function (int $id) use (&$records) {
                return $records[$id] ?? false;
            },
            'patch' => function (int $id, array $params) use (&$patched): bool {
                $patched[] = [$id, $params];

                return true;
            },
        ]);
    }

    public function test_each_upload_record_knows_its_file_and_only_the_newest_is_current(): void
    {
        $patched = [];
        $service = $this->makeService($this->recordingIntegrations($patched));

        $first = $service->processUpload($this->makeCsvUpload("Title\nOne\n"));
        $this->assertTrue($service->isCurrentUpload($first));

        // Another tab uploads a second file.
        $second = $service->processUpload($this->makeCsvUpload("Name\nTwo\n"));

        $this->assertFalse($service->isCurrentUpload($first), 'the first page is for a file that was replaced');
        $this->assertTrue($service->isCurrentUpload($second));
        $this->assertFalse($service->isCurrentUpload(99), 'an unknown record is never current');
    }

    public function test_a_page_of_an_earlier_upload_cannot_read_the_newer_file_again(): void
    {
        $patched = [];
        $service = $this->makeService($this->recordingIntegrations($patched));

        $first = $service->processUpload($this->makeCsvUpload("Report,Q4\nTitle,Owner\nOne,Ada\n"));
        $service->processUpload($this->makeCsvUpload("Name,Team\nTwo,Web\nThree,App\nFour,Ops\n"));

        try {
            $service->rereadUpload($first, null, 2);
            $this->fail('the earlier page must not change the newer upload');
        } catch (\Leantime\Domain\CsvImport\Exceptions\ImportFileException) {
        }

        $this->assertSame([], $patched, "the earlier record keeps its own headings, not the newer file's");
        $this->assertSame(1, $service->currentTable()->headerRow, 'the newer file keeps its own heading row');
    }

    public function test_the_table_fingerprint_changes_with_the_heading_row_and_the_file_only(): void
    {
        $patched = [];
        $service = $this->makeService($this->recordingIntegrations($patched));
        $this->assertNull($service->tableVersion(), 'no upload, no fingerprint');

        $id = $service->processUpload($this->makeCsvUpload("Report,Q4\nTitle,Owner\nOne,Ada\nTwo,Ben\n"));
        $first = $service->tableVersion();
        $this->assertSame($first, $service->tableVersion(), 'the same table, the same fingerprint');

        // Another tab picks another heading row: a matching page from before is for other columns.
        $service->rereadUpload($id, null, 2);
        $second = $service->tableVersion();
        $this->assertNotSame($first, $second);

        // Back to the first heading row: the columns are those of the first page again.
        $service->rereadUpload($id, null, 1);
        $this->assertSame($first, $service->tableVersion());

        // The same content uploaded again is another upload.
        $service->processUpload($this->makeCsvUpload("Report,Q4\nTitle,Owner\nOne,Ada\nTwo,Ben\n"));
        $this->assertNotSame($first, $service->tableVersion());
    }

    public function test_the_fingerprint_is_of_the_table_a_step_read(): void
    {
        $patched = [];
        $service = $this->makeService($this->recordingIntegrations($patched));
        $id = $service->processUpload($this->makeCsvUpload("Report,Q4\nTitle,Owner\nOne,Ada\nTwo,Ben\n"));

        // A step reads the table; before it reads again, another tab saves another heading row.
        $read = $service->currentTable();
        $this->assertSame($service->tableVersion(), $service->tableVersion($read));
        $service->rereadUpload($id, null, 2);

        $this->assertNotSame($service->tableVersion(), $service->tableVersion($read), 'the rows the step read are not the current table');
    }

    public function test_a_change_waits_for_another_change_to_the_same_upload(): void
    {
        $patched = [];
        $language = $this->make(Language::class, ['__' => fn (string $index, string $default = ''): string => $index.'|%s']);
        $reads = 0;
        $reader = new class(new TableBuilder($language), $language) extends FileReader
        {
            /** @var \Closure|null */
            public $onRead = null;

            public function read(string $path, ?int $sheetIndex = null, ?int $headerRow = null): \Leantime\Domain\CsvImport\Models\ImportTable
            {
                if ($this->onRead !== null) {
                    ($this->onRead)();
                }

                return parent::read($path, $sheetIndex, $headerRow);
            }
        };
        $service = new class($this->recordingIntegrations($patched), $reader, new ImportFiles) extends CsvImport
        {
            protected const TABLE_LOCK_WAIT = 0;
        };
        $id = $service->processUpload($this->makeCsvUpload("Report,Q4\nTitle,Owner\nOne,Ada\n"));
        $before = $service->tableVersion();
        $reader->onRead = function () use (&$reads): void {
            $reads++;
        };

        // Another tab is saving a change to this upload: the table and its headings are saved
        // together, so this change says so instead of mixing its table with the other's headings.
        $lock = \Illuminate\Support\Facades\Cache::lock('csvimport.table.'.session(CsvImport::SESSION_FILE), 60);
        $this->assertTrue($lock->get());
        try {
            $service->rereadUpload($id, null, 2);
            $this->fail('the change should wait for the other one');
        } catch (\Leantime\Domain\CsvImport\Exceptions\ImportFileException $e) {
            $this->assertSame(__('notification.import_file_busy'), $e->getMessage());
        } finally {
            $lock->release();
        }

        $this->assertSame([], $patched, 'the headings are unchanged');
        $this->assertSame($before, $service->tableVersion(), 'the table is unchanged');
        $this->assertSame(1, $reads, 'the file was read without waiting: only the save waits');

        $service->rereadUpload($id, null, 2);
        $this->assertSame([[$id, ['fields' => '["Title","Owner"]']]], $patched, 'once the other change is saved, this one goes through');
    }

    public function test_only_the_import_pages_can_read_or_change_an_upload(): void
    {
        // JSON-RPC only calls methods marked @api; these have no permission check of their own,
        // so they stay internal to the import pages, which check connector.manage.
        foreach (['currentTable', 'processUpload', 'rereadUpload', 'isCurrentUpload', 'tableVersion'] as $method) {
            $doc = (string) (new \ReflectionMethod(\Leantime\Domain\CsvImport\Services\CsvImport::class, $method))->getDocComment();
            $this->assertDoesNotMatchRegularExpression('/^\s*\*\s*@api\b/m', $doc, $method.' must not be callable over JSON-RPC');
        }
    }
}

<?php

namespace Unit\app\Domain\CsvImport\Services;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\PathPrefixing\PathPrefixedAdapter;
use Leantime\Domain\Connector\Services\ImportStorage;
use Leantime\Domain\CsvImport\Models\ImportTable;
use Leantime\Domain\CsvImport\Services\ImportFiles;
use Unit\TestCase;

/**
 * Uploaded import files are kept on the installation's file storage for a day, so every step
 * of an import finds them, whichever server it runs on.
 */
final class ImportFilesTest extends TestCase
{
    /** Folders of the stand-in remote disks, removed after each test. */
    private array $remoteRoots = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake((string) config('filesystems.default'));
    }

    protected function tearDown(): void
    {
        foreach ($this->remoteRoots as $root) {
            (new \Illuminate\Filesystem\Filesystem)->deleteDirectory($root);
        }
        parent::tearDown();
    }

    private function table(): ImportTable
    {
        return new ImportTable(format: 'csv', headers: ['Title'], rows: [['Title' => 'Café', ImportTable::ROW_KEY => '2']], delimiter: ',', encoding: 'UTF-8');
    }

    private function upload(string $contents = "Title\nCafé\n"): string
    {
        $upload = tempnam(sys_get_temp_dir(), 'lt-upload');
        file_put_contents($upload, $contents);

        return $upload;
    }

    /**
     * Swaps the default disk for one that isn't a folder on this server, as S3 isn't.
     */
    private function remoteDisk(): string
    {
        $root = $this->remoteRoots[] = sys_get_temp_dir().'/lt-remote-'.bin2hex(random_bytes(4));
        $adapter = new PathPrefixedAdapter(new LocalFilesystemAdapter($root), 'bucket');
        Storage::set((string) config('filesystems.default'), new FilesystemAdapter(new Filesystem($adapter), $adapter));

        return $root;
    }

    public function test_a_stored_file_and_its_table_are_on_the_file_storage_and_can_be_removed(): void
    {
        $upload = $this->upload();
        $files = new ImportFiles;

        $id = $files->store($upload, $this->table());

        $this->assertTrue(ImportFiles::isId($id));
        $this->assertSame("Title\nCafé\n", Storage::disk()->get('imports/'.$id.'.upload'), 'on the shared file storage, so another server finds it');
        $this->assertTrue($files->hasSource($id));
        $this->assertSame("Title\nCafé\n", $files->withSource($id, fn (string $path): string|false => file_get_contents($path)), 'the original is kept, to read it again');
        $this->assertSame($this->table()->toArray(), $files->table($id)?->toArray());

        $files->delete($id);
        $this->assertNull($files->table($id));
        $this->assertFalse($files->hasSource($id));
        @unlink($upload);
    }

    public function test_on_storage_that_is_not_a_local_folder_the_upload_is_read_from_a_temporary_copy(): void
    {
        $root = $this->remoteDisk();
        $upload = $this->upload();
        $files = new ImportFiles;

        $id = $files->store($upload, $this->table());
        $this->assertFileExists($root.'/bucket/imports/'.$id.'.upload');

        $copy = '';
        $read = $files->withSource($id, function (string $path) use (&$copy): string|false {
            $copy = $path;

            return file_get_contents($path);
        });

        $this->assertSame("Title\nCafé\n", $read);
        $this->assertStringNotContainsString($root, $copy, 'a copy on this server, not the stored file');
        $this->assertFileDoesNotExist($copy, 'the copy is removed afterwards');
        $this->assertSame(['Title'], $files->table($id)?->headers);

        $files->delete($id);
        $this->assertFileDoesNotExist($root.'/bucket/imports/'.$id.'.upload');
        @unlink($upload);
    }

    public function test_the_temporary_copy_is_removed_even_when_reading_it_fails(): void
    {
        $this->remoteDisk();
        $upload = $this->upload();
        $files = new ImportFiles;
        $id = $files->store($upload, $this->table());

        $copy = '';
        try {
            $files->withSource($id, function (string $path) use (&$copy): never {
                $copy = $path;
                throw new \RuntimeException('unreadable');
            });
            $this->fail('the reader\'s error comes through');
        } catch (\RuntimeException $e) {
            $this->assertSame('unreadable', $e->getMessage());
        }

        $this->assertFileDoesNotExist($copy);
        $files->delete($id);
        @unlink($upload);
    }

    public function test_a_new_table_replaces_the_file_whole_instead_of_rewriting_it(): void
    {
        $upload = $this->upload();
        $files = new ImportFiles;
        $id = $files->store($upload, $this->table());
        $path = Storage::disk()->path('imports/'.$id.'.json');

        // A step that opened the table before another tab saves a new heading row.
        $reader = fopen($path, 'r');
        $inode = fileinode($path);
        $files->saveTable($id, new ImportTable(format: 'csv', headers: ['Name'], rows: [['Name' => 'Ada', ImportTable::ROW_KEY => '3']]));
        clearstatcache();

        $this->assertNotSame($inode, fileinode($path), 'on a local disk a new file is renamed over the old one, never written in place');
        $this->assertStringContainsString('Café', (string) stream_get_contents($reader), 'the earlier read still gets the whole old table');
        $this->assertSame(['Name'], $files->table($id)?->headers, 'later reads get the whole new table');
        $left = Storage::disk()->files('imports');
        sort($left);
        $this->assertSame(['imports/'.$id.'.json', 'imports/'.$id.'.upload'], $left, 'nothing is left behind');

        fclose($reader);
        $files->delete($id);
        @unlink($upload);
    }

    public function test_files_older_than_a_day_are_removed_by_the_cleanup(): void
    {
        $upload = $this->upload();
        $files = new ImportFiles;
        $old = $files->store($upload, $this->table());
        $new = $files->store($upload, $this->table());
        touch(Storage::disk()->path('imports/'.$old.'.upload'), time() - 25 * 3600);
        touch(Storage::disk()->path('imports/'.$old.'.json'), time() - 25 * 3600);

        $this->assertSame(2, $files->deleteExpired());

        $this->assertNull($files->table($old));
        $this->assertFalse($files->hasSource($old));
        $this->assertNotNull($files->table($new));
        $files->delete($new);
        @unlink($upload);
    }

    public function test_ids_that_are_not_uuids_never_become_keys(): void
    {
        $files = new ImportFiles;

        $this->assertFalse(ImportFiles::isId('../../config/.env'));
        $this->assertNull($files->table('../../config/.env'));
        $this->assertFalse($files->hasSource('../../config/.env'));

        $this->expectException(\InvalidArgumentException::class);
        $files->withSource('../../config/.env', fn (string $path): string => $path);
    }

    public function test_the_cleanup_skips_a_file_the_storage_cannot_date_and_removes_the_rest(): void
    {
        $root = $this->remoteRoots[] = sys_get_temp_dir().'/lt-remote-'.bin2hex(random_bytes(4));
        $adapter = new LocalFilesystemAdapter($root);
        Storage::set((string) config('filesystems.default'), new class(new Filesystem($adapter), $adapter, ['root' => $root]) extends FilesystemAdapter
        {
            public function lastModified($path)
            {
                if (str_ends_with($path, '.broken')) {
                    throw new \RuntimeException('storage error');
                }

                return parent::lastModified($path);
            }
        });
        Storage::disk()->put('imports/a.broken', 'x');
        Storage::disk()->put('imports/old.json', 'x');
        touch($root.'/imports/old.json', time() - 25 * 3600);

        $this->assertSame(1, (new ImportFiles)->deleteExpired(), 'the old file is removed despite the broken one');
        $this->assertSame(['imports/a.broken'], Storage::disk()->files('imports'));
    }

    public function test_an_upload_that_cannot_be_opened_is_refused_and_nothing_is_stored(): void
    {
        try {
            (new ImportFiles)->store(sys_get_temp_dir().'/lt-missing-'.bin2hex(random_bytes(4)), $this->table());
            $this->fail('refused');
        } catch (\RuntimeException $e) {
            $this->assertSame('Could not store the import file.', $e->getMessage());
        }

        $this->assertSame([], Storage::disk()->files('imports'));
    }

    public function test_an_upload_whose_table_cannot_be_written_is_not_half_stored(): void
    {
        $failingTable = new class extends ImportStorage
        {
            public function write(string $key, $contents): void
            {
                if (str_ends_with($key, '.json')) {
                    throw new \RuntimeException('Could not write the import file.');
                }
                parent::write($key, $contents);
            }
        };
        $upload = $this->upload();

        try {
            (new ImportFiles($failingTable))->store($upload, $this->table());
            $this->fail('refused');
        } catch (\RuntimeException $e) {
            $this->assertSame('Could not store the import file.', $e->getMessage(), 'the same message however storing fails');
            $this->assertSame('Could not save the import table.', $e->getPrevious()?->getMessage(), 'with what went wrong attached');
            $this->assertSame('Could not write the import file.', $e->getPrevious()?->getPrevious()?->getMessage(), 'down to the storage error');
        }

        $this->assertSame([], Storage::disk()->files('imports'), 'the upload written before the table is removed');
        @unlink($upload);
    }

    public function test_a_file_a_throwing_disk_reports_as_not_found_reads_as_missing_without_a_warning(): void
    {
        $root = $this->remoteRoots[] = sys_get_temp_dir().'/lt-remote-'.bin2hex(random_bytes(4));
        $adapter = new LocalFilesystemAdapter($root);
        Storage::set((string) config('filesystems.default'), new class(new Filesystem($adapter), $adapter, ['root' => $root]) extends FilesystemAdapter
        {
            public function get($path)
            {
                throw new \Illuminate\Contracts\Filesystem\FileNotFoundException($path);
            }
        });
        \Illuminate\Support\Facades\Log::spy();

        $this->assertNull((new ImportFiles)->table('6f1c1f7e-3a3b-4f0e-9d36-6b1f0c2b8a11'));
        \Illuminate\Support\Facades\Log::shouldNotHaveReceived('warning');
    }
}

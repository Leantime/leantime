<?php

declare(strict_types=1);

namespace Tests\Unit\app\Domain\Connector\Services;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Support\Facades\Storage;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Domain\Connector\Services\FullImportUploads;
use Leantime\Domain\Connector\Support\FullExportFile;
use Unit\TestCase;

final class FullImportUploadsTest extends TestCase
{
    private string $folder;

    private string $zip;

    private Filesystem $disk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = sys_get_temp_dir().'/leantime-uploads-'.bin2hex(random_bytes(6));
        mkdir($this->folder);
        $this->zip = $this->folder.'.zip';
        $this->disk = Storage::build(['driver' => 'local', 'root' => $this->folder, 'throw' => false]);
    }

    protected function tearDown(): void
    {
        array_map('unlink', array_merge(glob($this->folder.'/*') ?: [], glob($this->zip) ?: []));
        rmdir($this->folder);
        parent::tearDown();
    }

    public function test_every_file_arrives_as_it_was(): void
    {
        $files = ['a.png' => random_bytes(200_000), 'empty.txt' => '', 'Straße 1.pdf' => 'text'];

        $this->assertSame([], $this->copy($files));

        $this->assertEquals($files, $this->stored());
    }

    public function test_nothing_is_written_without_enough_space(): void
    {
        $this->assertSame(strlen('{}picture'), $this->export(['a.png' => 'picture'])->unpackedSize());
        $refuse = new \ReflectionMethod(FullImportUploads::class, 'refuseWithoutSpace');
        $refuse->invoke(null, $this->disk, 9);

        $this->expectException(ValidationException::class);
        $refuse->invoke(null, $this->disk, PHP_INT_MAX);
    }

    public function test_a_file_that_is_there_already_is_never_changed(): void
    {
        $this->disk->put('b.png', 'mine');

        $this->assertRefused('notification.full_import_file_exists', ['a.png' => 'new', 'b.png' => 'other']);

        $this->assertSame(['b.png' => 'mine'], $this->stored());
    }

    public function test_the_same_file_from_an_import_that_was_cut_off_is_no_problem(): void
    {
        $this->disk->put('a.png', 'same');
        $uploads = $this->uploads();

        $uploads->copy($this->export(['a.png' => 'same', 'b.png' => 'new']));
        $this->assertSame(['a.png' => 'same', 'b.png' => 'new'], $this->stored());

        $uploads->takeBack();
        $this->assertSame(['a.png' => 'same'], $this->stored());
    }

    public function test_an_upload_that_arrives_at_the_same_moment_is_kept(): void
    {
        file_put_contents($this->folder.'/a.png', 'just uploaded');
        $disk = $this->createPartialMock(\Illuminate\Filesystem\FilesystemAdapter::class, ['exists', 'getAdapter', 'path', 'delete']);
        $disk->method('exists')->willReturn(false);
        $disk->method('getAdapter')->willReturn(new \League\Flysystem\Local\LocalFilesystemAdapter($this->folder));
        $disk->method('path')->willReturn($this->folder.'/a.png');
        $disk->expects($this->never())->method('delete');
        $this->disk = $disk;

        $this->assertRefused('notification.full_import_file_exists', ['a.png' => 'from the import']);
        $this->assertSame('just uploaded', file_get_contents($this->folder.'/a.png'));
    }

    public function test_a_damaged_file_leaves_nothing_behind(): void
    {
        $export = fn (): FullExportFile => $this->export(['a.png' => 'first', 'b.png' => 'DAMAGE-ME'], fn (string $zip): string => str_replace('DAMAGE-ME', 'DAMAGE-YO', $zip));

        try {
            $this->uploads()->copy($export());
            $this->fail('A damaged file was accepted.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('notification.full_import_damaged', json_encode($e->getErrorData()));
        }

        $this->assertSame([], $this->stored());
    }

    public function test_a_type_leantime_refuses_is_left_out_and_named(): void
    {
        $leftOut = $this->copy(['a.php' => '<?php', 'b.PHTML' => 'x', 'c.php.png' => 'x', 'd.php8' => 'x', 'f.pht' => 'x', 'g.php ' => 'x', 'e.SVG' => '<svg/>', 'graph.png' => 'ok', 'php.txt' => 'ok']);

        $this->assertSame(['a.php', 'b.PHTML', 'c.php.png', 'd.php8', 'f.pht', 'g.php ', 'e.SVG'], $leftOut);
        $this->assertSame(['graph.png' => 'ok', 'php.txt' => 'ok'], $this->stored());
    }

    public function test_a_storage_that_takes_nothing_is_an_error(): void
    {
        $disk = $this->createMock(\Illuminate\Filesystem\FilesystemAdapter::class);
        $disk->method('exists')->willReturn(false);
        $disk->method('writeStream')->willReturn(false);
        $disk->expects($this->once())->method('delete')->with('a.png')->willReturn(true);
        $this->disk = $disk;

        $this->expectException(\RuntimeException::class);
        $this->copy(['a.png' => 'x']);
    }

    /** @param  array<string, string>  $files */
    private function assertRefused(string $message, array $files): void
    {
        try {
            $this->copy($files);
            $this->fail('The files were accepted.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString($message, json_encode($e->getErrorData()));
        }
    }

    /**
     * @param  array<string, string>  $files
     * @return array<int, string>
     */
    private function copy(array $files): array
    {
        return $this->uploads()->copy($this->export($files));
    }

    private function uploads(): FullImportUploads
    {
        $storage = $this->createMock(FilesystemManager::class);
        $storage->method('disk')->willReturn($this->disk);

        return new FullImportUploads($storage);
    }

    /** @param  array<string, string>  $files */
    private function export(array $files, ?callable $change = null): FullExportFile
    {
        $zip = new \ZipArchive;
        $zip->open($this->zip, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('leantime.json', '{}');
        foreach ($files as $name => $content) {
            $zip->addFromString('files/'.$name, $content);
            $zip->setCompressionName('files/'.$name, \ZipArchive::CM_STORE);
        }
        $zip->close();
        if ($change !== null) {
            file_put_contents($this->zip, $change((string) file_get_contents($this->zip)));
        }

        return new FullExportFile($this->zip, '3.5.44');
    }

    /** @return array<string, string> */
    private function stored(): array
    {
        $stored = [];
        foreach ($this->disk->files() as $name) {
            $stored[$name] = $this->disk->get($name);
        }
        ksort($stored);

        return $stored;
    }
}

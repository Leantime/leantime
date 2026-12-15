<?php

namespace Unit\app\Core\Files;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Filesystem\FilesystemManager;
use Leantime\Core\Configuration\Environment;
use Leantime\Core\Files\FileManager;
use Unit\TestCase;

/**
 * readStart() reads at most the bytes asked for, from a stream, and reports the file's full size:
 * a large file (or one on S3) is never loaded or transferred whole.
 */
class FileManagerReadStartTest extends TestCase
{
    private function manager(?string $content): FileManager
    {
        $storage = $this->createMock(FilesystemAdapter::class);
        $storage->method('exists')->willReturn($content !== null);
        $storage->method('size')->willReturn(strlen((string) $content));
        $storage->method('mimeType')->willReturn('text/plain');
        $storage->method('get')->willReturnCallback(fn () => $this->fail('the whole file must not be read'));
        $storage->method('readStream')->willReturnCallback(function () use ($content) {
            $stream = fopen('php://memory', 'r+');
            fwrite($stream, (string) $content);
            rewind($stream);

            return $stream;
        });

        $filesystem = $this->createMock(FilesystemManager::class);
        $filesystem->method('getDefaultDriver')->willReturn('local');
        $filesystem->method('disk')->willReturn($storage);

        $config = $this->createMock(Environment::class);

        return new FileManager($filesystem, $config);
    }

    public function test_only_the_start_is_read_and_the_full_size_is_reported(): void
    {
        $start = $this->manager(str_repeat('a', 500_000))->readStart('abc.txt', 1000);

        $this->assertSame(1000, strlen($start['content']));
        $this->assertSame(500_000, $start['size']);
        $this->assertSame('text/plain', $start['mimeType']);
    }

    public function test_a_short_file_is_read_whole_and_a_missing_one_is_false(): void
    {
        $this->assertSame('hello', $this->manager('hello')->readStart('abc.txt', 1000)['content']);
        $this->assertFalse($this->manager(null)->readStart('gone.txt', 1000));
    }
}

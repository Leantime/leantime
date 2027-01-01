<?php

namespace Unit\app\Core\Files;

use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Filesystem\FilesystemManager;
use Leantime\Core\Configuration\Environment;
use Leantime\Core\Files\FileManager;
use Unit\TestCase;

/**
 * readStart() reads at most the bytes asked for, from a stream, and reports the file's full size:
 * a large file (or one on S3) is never loaded or transferred whole.
 */
final class FileManagerReadStartTest extends TestCase
{
    private function manager(?string $content): FileManager
    {
        $storage = $this->createMock(FilesystemAdapter::class);
        $storage->method('exists')->willReturn($content !== null);
        $storage->method('size')->willReturn(strlen((string) $content));
        $storage->method('mimeType')->willReturn('text/plain');
        $storage->method('get')->willReturnCallback(fn (): never => $this->fail('the whole file must not be read'));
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

    public function test_a_failed_read_is_false_not_a_partial_file(): void
    {
        if (! in_array('lt-failing', stream_get_wrappers(), true)) {
            stream_wrapper_register('lt-failing', FailingReadStream::class);
        }

        $storage = $this->createMock(FilesystemAdapter::class);
        $storage->method('exists')->willReturn(true);
        $storage->method('readStream')->willReturnCallback(fn () => fopen('lt-failing://file', 'r'));
        $filesystem = $this->createMock(FilesystemManager::class);
        $filesystem->method('getDefaultDriver')->willReturn('local');
        $filesystem->method('disk')->willReturn($storage);

        $this->assertFalse((new FileManager($filesystem, $this->createMock(Environment::class)))->readStart('abc.txt', 1000));
    }

    public function test_s3_asks_for_the_first_bytes_only(): void
    {
        $asked = [];
        $mock = new MockHandler;
        $mock->append(function (CommandInterface $command) use (&$asked): Result {
            $asked[] = [$command->getName(), $command['Bucket'], $command['Key'], $command['Range']];

            return new Result(['Body' => str_repeat('a', 1000), 'ContentRange' => 'bytes 0-999/48213', 'ContentType' => 'text/csv']);
        });
        $mock->append(fn (CommandInterface $command): S3Exception => new S3Exception('Not found', $command, ['response' => new \GuzzleHttp\Psr7\Response(404)]));

        $client = new S3Client(['region' => 'us-east-1', 'version' => 'latest', 'credentials' => ['key' => 'k', 'secret' => 's'], 'handler' => $mock]);
        $flysystem = new \League\Flysystem\AwsS3V3\AwsS3V3Adapter($client, 'files-bucket', 'tenant');
        $storage = new AwsS3V3Adapter(new \League\Flysystem\Filesystem($flysystem), $flysystem, ['bucket' => 'files-bucket', 'root' => 'tenant'], $client);

        $filesystem = $this->createMock(FilesystemManager::class);
        $filesystem->method('getDefaultDriver')->willReturn('s3');
        $filesystem->method('disk')->willReturn($storage);
        $manager = new FileManager($filesystem, $this->createMock(Environment::class));

        $start = $manager->readStart('abc.csv', 1000);
        $this->assertSame([['GetObject', 'files-bucket', 'tenant/abc.csv', 'bytes=0-999']], $asked);
        $this->assertSame(1000, strlen($start['content']));
        $this->assertSame(48213, $start['size']);
        $this->assertSame('text/csv', $start['mimeType']);

        $this->assertFalse($manager->readStart('gone.csv', 1000), 'a missing object is false');
    }
}

/**
 * A stream whose reads fail, like a dropped connection.
 */
class FailingReadStream
{
    /** @var resource|null */
    public $context;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_read(int $count): string|false
    {
        return false;
    }

    public function stream_eof(): bool
    {
        return false;
    }

    public function stream_close(): void {}
}

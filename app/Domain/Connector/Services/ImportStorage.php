<?php

namespace Leantime\Domain\Connector\Services;

use Illuminate\Contracts\Filesystem\FileNotFoundException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\UnableToReadFile;
use Leantime\Domain\Connector\Support\WhenCutOff;

/**
 * Where an import keeps its files between steps: the installation's file storage (S3 when it
 * is switched on, else the userfiles folder), under imports/.
 *
 * The steps of one import can run on different servers when Leantime runs behind a load
 * balancer, so the files can't live on one server's own disk.
 */
class ImportStorage
{
    /** Folder the import files are kept in. */
    public const FOLDER = 'imports';

    /**
     * The disk the files are kept on. Every disk Leantime configures (local, public, s3) is a
     * FilesystemAdapter, which isLocal() and withLocalFile() rely on for getAdapter() and path().
     *
     * @throws \RuntimeException When the default disk is some other Filesystem implementation.
     */
    public function disk(): FilesystemAdapter
    {
        $disk = Storage::disk((string) config('filesystems.default'));
        if (! $disk instanceof FilesystemAdapter) {
            throw new \RuntimeException('The file storage disk is not supported for imports.');
        }

        return $disk;
    }

    /**
     * Whether the disk is a folder on this server (renames are atomic and files have a path).
     *
     * Read from the adapter the disk really uses, not the configured driver: a disk swapped at
     * runtime (a fake, Storage::set) keeps its configured driver, and path() on a disk that isn't
     * a folder gives a path that doesn't exist. Leantime's local disk is a plain
     * LocalFilesystemAdapter; a wrapped one counts as remote, which is slower but still correct.
     */
    public function isLocal(): bool
    {
        return $this->disk()->getAdapter() instanceof LocalFilesystemAdapter;
    }

    /**
     * The key of a file in the import folder.
     */
    public function key(string $name): string
    {
        return self::FOLDER.'/'.$name;
    }

    /**
     * Writes a file whole. Readers see the old content or the new, never part of it: on S3 a
     * PUT replaces the object at once; on a local disk the content is written next to it and
     * renamed over it.
     *
     * @param  string|resource  $contents
     *
     * @throws \RuntimeException When it can't be written.
     */
    public function write(string $key, $contents): void
    {
        $disk = $this->disk();
        if (! $this->isLocal()) {
            if (! $disk->put($key, $contents)) {
                throw new \RuntimeException('Could not write the import file.');
            }

            return;
        }

        $temporary = $key.'.'.bin2hex(random_bytes(6)).'.tmp';
        if (! $disk->put($temporary, $contents) || ! $disk->move($temporary, $key)) {
            $disk->delete($temporary);

            throw new \RuntimeException('Could not write the import file.');
        }
    }

    /**
     * A file's content, or null when it is missing or can't be read (removed meanwhile, or the
     * storage failed): the steps then say the file is gone instead of failing.
     */
    public function read(string $key): ?string
    {
        // One request: get() returns null for a missing file on a disk that doesn't throw
        // (Leantime's), and throws a not-found exception on one that does.
        try {
            $contents = $this->disk()->get($key);
        } catch (UnableToReadFile|FileNotFoundException) {
            // Missing (cleaned up, or removed by another step): a normal case, not worth a log.
            return null;
        } catch (\Throwable $e) {
            Log::warning('Import file '.basename($key).' could not be read', ['exception' => $e]);

            return null;
        }

        return is_string($contents) ? $contents : null;
    }

    /**
     * Calls $read with a path to the file on this server: its own path on a local disk, else a
     * temporary copy, removed afterwards.
     *
     * @template T
     *
     * @param  callable(string): T  $read
     * @return T
     *
     * @throws \RuntimeException When the file is missing or can't be copied here.
     * @throws \Throwable What $read throws.
     */
    public function withLocalFile(string $key, callable $read): mixed
    {
        $disk = $this->disk();
        if ($this->isLocal()) {
            return $read($disk->path($key));
        }

        try {
            $stream = $disk->readStream($key);
        } catch (\Throwable $e) {
            throw new \RuntimeException('Could not read the import file.', 0, $e);
        }
        if (! is_resource($stream)) {
            throw new \RuntimeException('Could not read the import file.');
        }

        $path = tempnam(sys_get_temp_dir(), 'lt-import');
        $copy = false;
        $cutOff = new WhenCutOff(function () use ($path): void {
            @unlink((string) $path);
        });
        try {
            $copy = $path !== false ? fopen($path, 'wb') : false;
            if ($copy === false || stream_copy_to_stream($stream, $copy) === false) {
                throw new \RuntimeException('Could not copy the import file.');
            }
            fclose($copy);
            $copy = false;

            return $read($path);
        } finally {
            $cutOff->done();
            if ($copy !== false) {
                fclose($copy);
            }
            fclose($stream);
            if ($path !== false && is_file($path)) {
                @unlink($path);
            }
        }
    }

    /**
     * Removes the files in the import folder last changed before a time.
     *
     * @param  int  $before  Unix time.
     * @return int Number of files removed.
     */
    public function deleteOlderThan(int $before): int
    {
        $disk = $this->disk();
        $removed = 0;
        foreach ($disk->files(self::FOLDER) as $key) {
            // One file the storage can't date or remove doesn't stop the rest of the cleanup.
            try {
                if ($disk->lastModified($key) < $before && $disk->delete($key)) {
                    $removed++;
                }
            } catch (\Throwable $e) {
                Log::error('Import cleanup skipped '.basename($key), ['exception' => $e]);
            }
        }

        return $removed;
    }
}

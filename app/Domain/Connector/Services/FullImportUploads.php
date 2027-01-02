<?php

declare(strict_types=1);

namespace Leantime\Domain\Connector\Services;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Core\Files\FileManager;
use Leantime\Domain\Connector\Support\FullExportFile;

/**
 * Puts the uploaded files of a full export where this Leantime keeps its own: on the server or in S3.
 *
 * Nothing that is there already is changed. The files can't be part of the database transaction, so
 * takeBack() removes them when the import fails after this.
 *
 * Carries no @api tags on purpose: it is only for setting up a Leantime.
 */
class FullImportUploads
{
    /** How much of the free space an import may use. */
    private const MAY_FILL = 0.9;

    /** @var array<int, string> The files that this import wrote. */
    private array $written = [];

    /** How many files of the export are in the storage now, with the ones that were there already. */
    private int $stored = 0;

    public function __construct(private readonly FilesystemManager $storage) {}

    /**
     * Copies all uploaded files, or none when anything goes wrong.
     *
     * @return array<int, string> The stored names of files that were left out because Leantime refuses their type.
     *
     * @throws ValidationException When a file is damaged, or another one with its name is there already.
     */
    public function copy(FullExportFile $export): array
    {
        $this->written = [];
        $this->stored = 0;
        $leftOut = [];
        $disk = $this->storage->disk();
        self::refuseWithoutSpace($disk, $export->unpackedSize());

        try {
            $export->eachUpload(function (string $name, $content) use ($disk, &$leftOut): void {
                if (self::isRefused($name)) {
                    $leftOut[] = $name;

                    return;
                }
                $this->store($disk, $name, $content);
                $this->stored++;
            });
        } catch (\Throwable $e) {
            $this->takeBack();

            throw $e;
        }

        return $leftOut;
    }

    /** A full disk would stop more than the import, such as a database on the same server. */
    private static function refuseWithoutSpace(Filesystem $disk, int $size): void
    {
        if (! $disk instanceof FilesystemAdapter || ! $disk->getAdapter() instanceof LocalFilesystemAdapter) {
            return;
        }
        $folder = $disk->path('');
        // Some hosts turn the function off.
        $free = function_exists('disk_free_space') && is_dir($folder) ? @disk_free_space($folder) : false;
        if ($free !== false && $size > $free * self::MAY_FILL) {
            throw new ValidationException(['file' => ['notification.full_import_no_space']]);
        }
    }

    /** How many files the last copy() stored. */
    public function stored(): int
    {
        return $this->stored;
    }

    /** Whether Leantime refuses this type as an upload: a server might run it, or it can hold scripts. */
    private static function isRefused(string $name): bool
    {
        $extensions = array_map(trim(...), array_slice(explode('.', strtolower($name)), 1));

        return array_intersect($extensions, [...FileManager::DENIED_EXTENSIONS, 'svg', 'svgz', 'pht', 'phps']) !== [] || preg_grep('/^php\d+$/', $extensions) !== [];
    }

    /** The import is saved, so takeBack() has nothing to remove anymore. */
    public function keep(): void
    {
        $this->written = [];
    }

    /** Removes the files that copy() wrote, and only those. */
    public function takeBack(): void
    {
        foreach ($this->written as $name) {
            try {
                $removed = $this->storage->disk()->delete($name);
            } catch (\Throwable) {
                $removed = false;
            }
            if (! $removed) {
                Log::error('A file of an import that failed could not be removed.', ['file' => $name]);
            }
        }
        $this->written = [];
    }

    /** @param  resource  $content */
    private function store(Filesystem $disk, string $name, $content): void
    {
        if ($disk->exists($name)) {
            // The same file is fine: an import that was cut off may have left it.
            if (! self::same($disk->readStream($name), $content)) {
                throw new ValidationException(['file' => ['notification.full_import_file_exists']]);
            }

            return;
        }

        $size = fstat($content)['size'] ?? null;
        if ($disk instanceof FilesystemAdapter && $disk->getAdapter() instanceof LocalFilesystemAdapter) {
            $this->storeHere($disk->path($name), $name, $content, $size);

            return;
        }

        // Before writing, because a full disk can leave a part of it.
        $this->written[] = $name;
        if (! $disk->writeStream($name, $content) || $disk->size($name) !== $size) {
            throw new \RuntimeException('Could not store an uploaded file of the import.');
        }
    }

    /**
     * Stores a file in a folder of this server, only when there is none with its name at that moment.
     *
     * @param  resource  $content
     */
    private function storeHere(string $path, string $name, $content, ?int $size): void
    {
        File::ensureDirectoryExists(dirname($path));
        $file = @fopen($path, 'xb');
        if ($file === false) {
            throw is_file($path) ? new ValidationException(['file' => ['notification.full_import_file_exists']]) : new \RuntimeException('Could not store an uploaded file of the import.');
        }
        $this->written[] = $name;
        $copied = stream_copy_to_stream($content, $file);
        if (! fclose($file) || $copied !== $size) {
            throw new \RuntimeException('Could not store an uploaded file of the import.');
        }
    }

    /**
     * @param  resource|null  $stored
     * @param  resource  $content
     */
    private static function same($stored, $content): bool
    {
        if (! is_resource($stored)) {
            return false;
        }
        [$old, $new] = [hash_init('sha256'), hash_init('sha256')];
        hash_update_stream($old, $stored);
        hash_update_stream($new, $content);
        fclose($stored);

        return hash_final($old) === hash_final($new);
    }
}

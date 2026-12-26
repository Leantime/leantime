<?php

namespace Leantime\Domain\CsvImport\Services;

use Illuminate\Support\Facades\Log;
use Leantime\Domain\Connector\Services\ImportStorage;
use Leantime\Domain\CsvImport\Models\ImportTable;
use Ramsey\Uuid\Uuid;

/**
 * Keeps an uploaded import file and its table between the steps of an import.
 *
 * Files live on the installation's file storage (S3 when it is switched on, else the userfiles
 * folder), under imports/: behind a load balancer the next step may run on another server, so
 * one server's own disk won't do. They are temporary: an upload replaces the previous one of the
 * same session, and files older than a day are removed by the daily cleanup.
 *
 * Each upload has an id (a UUID). The original file is kept so the person can pick another
 * sheet or heading row without uploading again.
 */
class ImportFiles
{
    /** Hours an import file is kept. */
    public const KEEP_HOURS = 24;

    private readonly ImportStorage $storage;

    public function __construct(?ImportStorage $storage = null)
    {
        $this->storage = $storage ?? new ImportStorage;
    }

    /**
     * Stores an uploaded file and its table, and returns its id.
     *
     * @param  string  $uploadedPath  The file as uploaded (PHP's temporary file).
     *
     * @throws \RuntimeException When the file or its table can't be stored.
     */
    public function store(string $uploadedPath, ImportTable $table): string
    {
        $id = Uuid::uuid4()->toString();

        // Cleared first, so the reason logged below is this call's and not an earlier warning's.
        error_clear_last();
        $stream = @fopen($uploadedPath, 'rb');
        if ($stream === false) {
            // PHP's reason (permissions, missing file), without the temporary upload's path.
            $reason = str_replace($uploadedPath, '[upload]', (string) (error_get_last()['message'] ?? 'unknown'));
            Log::error('Import upload could not be opened: '.$reason);

            throw new \RuntimeException('Could not store the import file.');
        }
        try {
            $this->storage->write($this->sourceKey($id), $stream);
            $this->saveTable($id, $table);
        } catch (\RuntimeException $e) {
            // Nothing half-stored: an upload without its table (or a cut-off one) is no use.
            Log::error('Import upload could not be stored', ['exception' => $e]);
            $this->delete($id);

            throw new \RuntimeException('Could not store the import file.', 0, $e);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return $id;
    }

    /**
     * Replaces the table of a stored file (another sheet or heading row was picked). A step
     * reading the table meanwhile reads the old table or the new one, never a cut-off file
     * (which would read as "the uploaded file isn't available").
     *
     * @throws \RuntimeException When the table can't be written.
     */
    public function saveTable(string $id, ImportTable $table): void
    {
        $json = json_encode($table->toArray(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        try {
            $this->storage->write($this->tableKey($id), $json);
        } catch (\RuntimeException $e) {
            throw new \RuntimeException('Could not save the import table.', 0, $e);
        }
    }

    /**
     * The table of a stored file, or null when it is gone (cleaned up or never stored).
     */
    public function table(string $id): ?ImportTable
    {
        if (! self::isId($id)) {
            return null;
        }

        $json = $this->storage->read($this->tableKey($id));
        if ($json === null) {
            return null;
        }

        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            Log::warning('Unreadable import table '.$id);

            return null;
        }

        return is_array($data) ? ImportTable::fromArray($data) : null;
    }

    /**
     * Whether the original upload is still there.
     */
    public function hasSource(string $id): bool
    {
        return self::isId($id) && $this->storage->disk()->exists($this->sourceKey($id));
    }

    /**
     * Calls $read with a path to the original upload on this server (a temporary copy when the
     * files are on S3, removed afterwards), and returns what it returns.
     *
     * @template T
     *
     * @param  callable(string): T  $read
     * @return T
     *
     * @throws \RuntimeException When the upload is gone or can't be copied here.
     */
    public function withSource(string $id, callable $read): mixed
    {
        return $this->storage->withLocalFile($this->sourceKey($id), $read);
    }

    /**
     * Removes a stored file and its table.
     */
    public function delete(string $id): void
    {
        if (! self::isId($id)) {
            return;
        }

        $this->storage->disk()->delete([$this->sourceKey($id), $this->tableKey($id)]);
    }

    /**
     * Removes import files older than KEEP_HOURS (uploads, tables and reviewed rows). Run daily.
     *
     * @return int Number of files removed.
     */
    public function deleteExpired(): int
    {
        return $this->storage->deleteOlderThan(time() - self::KEEP_HOURS * 3600);
    }

    /**
     * Whether a value is a file id (guards the keys built from it).
     */
    public static function isId(mixed $id): bool
    {
        return is_string($id) && Uuid::isValid($id);
    }

    private function sourceKey(string $id): string
    {
        return $this->storage->key($this->checkedId($id).'.upload');
    }

    private function tableKey(string $id): string
    {
        return $this->storage->key($this->checkedId($id).'.json');
    }

    private function checkedId(string $id): string
    {
        if (! self::isId($id)) {
            throw new \InvalidArgumentException('Not an import file id.');
        }

        return $id;
    }
}

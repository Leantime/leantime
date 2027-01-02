<?php

namespace Leantime\Domain\CsvImport\Services;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Leantime\Core\Controller\Frontcontroller;
use Leantime\Domain\Connector\Models\Entity;
use Leantime\Domain\Connector\Models\Integration;
use Leantime\Domain\Connector\Models\Provider;
use Leantime\Domain\Connector\Services\Integrations;
use Leantime\Domain\Connector\Services\ProviderIntegration;
use Leantime\Domain\CsvImport\Exceptions\ImportFileException;
use Leantime\Domain\CsvImport\Models\ImportTable;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

class CsvImport extends Provider implements ProviderIntegration
{
    /**
     * @var array|array[]
     */
    public array $entities;

    public array $methods;

    // The file step (upload and preview) also asks what each row is, so there is no entity step.
    public array $steps = [
        'connect',
        'fields',
        'parse',
        'import',
    ];

    public array $button = [
        'url' => '',
        'text' => 'Import CSV or Excel',
    ];

    /**
     * Constructor - initializes provider metadata and dependencies.
     *
     * @param  Integrations  $integrationService  Connector integrations service used to persist the integration.
     */
    /** Session key of the current upload's file id. */
    public const SESSION_FILE = 'csvImporter.fileId';

    /** Seconds a change to the table waits for another change to the same upload to finish. */
    protected const TABLE_LOCK_WAIT = 10;

    /** The import docs page. */
    public const DOCS_URL = 'https://docs.leantime.io/using-leantime/import-csv';

    /** Most bytes the headings may take as stored: the integration's fields column is a TEXT. */
    public const MAX_FIELDS_BYTES = 65535;

    /**
     * Form fields the matching page sends besides one per column (its hidden fields and a
     * margin): PHP drops every field past max_input_vars without an error.
     */
    public const MATCHING_FORM_OTHER_FIELDS = 10;

    public function __construct(
        private readonly Integrations $integrationService,
        private readonly FileReader $fileReader,
        private readonly ImportFiles $importFiles,
    ) {

        $this->id = 'csv_importer';
        $this->name = 'CSV or Excel file';
        $this->image = '/dist/images/svg/csv-icon.svg';
        $this->description = "Import data from a CSV or Excel file. To learn more, see our <a href='".self::DOCS_URL."' target='_blank'>documentation</a>";

        $this->methods[] = 'import, update';

        // CSVs can be anyting but are always one file.
        $this->entities = [
            'default' => [
                'name' => 'Sheet',
                'fields' => [],
            ],
        ];

        $this->button['url'] = BASE_URL.'/csvImport/upload';

        $this->stepDetails['connect']['title'] = 'label.import_step_file';
        $this->stepDetails['fields']['title'] = 'label.import_step_match';
        $this->stepDetails['import']['title'] = 'label.import_step_done';
    }

    /**
     * The file step is the upload page, or the file's preview once there is one.
     *
     * @param  string  $step  A step of $steps.
     * @param  int|null  $integrationId  The upload's integration record, if there is one.
     */
    public function stepUrl(string $step, ?int $integrationId = null): string
    {
        if ($step === 'connect') {
            return $integrationId !== null
                ? BASE_URL.'/csvImport/preview?integrationId='.$integrationId
                : BASE_URL.'/csvImport/upload';
        }

        return parent::stepUrl($step, $integrationId);
    }

    // Logic to connect to provider goes here.
    // Needs to manage new connection as well as existing connections.
    // Should return bool so we can drive logic in the frontend.
    public function connect(): Response
    {
        // Connection done. Send to next step.
        // May just want to add a nextStep() method to provider model or so.
        return Frontcontroller::redirect(BASE_URL.'/csvImport/upload');
    }

    // Sync the entities from the db

    /**
     * @return true
     */
    public function sync(Entity $Entity): bool
    {

        return true;
    }

    // Get available fields

    /**
     * @return array|mixed
     */
    public function getFields(): mixed
    {
        return $this->currentTable()->headers ?? [];
    }

    public function setFields(array $fields): void {}

    // Get available entities
    public function getEntities(): array
    {
        return $this->entities;
    }

    /**
     * The rows of the current upload (a CSV or Excel file is one entity, its sheet).
     *
     * @return array<int, array<string, string>>|false
     */
    public function getValues(Entity $Entity): mixed
    {
        return $this->currentTable()->rows ?? false;
    }

    /**
     * The rows of the current upload, each with its sheet row number (ImportTable::ROW_KEY).
     *
     * @return array<int, array<string, string>>
     */
    public function geValues()
    {
        return $this->currentTable()->rows ?? [];
    }

    /**
     * The id of the session's current upload, or null. The import pages send it along, so a page
     * built for an earlier upload (another tab uploaded since) checks nothing.
     */
    public function currentUploadId(): ?string
    {
        $id = session(self::SESSION_FILE);

        return ImportFiles::isId($id) ? (string) $id : null;
    }

    /**
     * Whether an integration record belongs to the session's current upload. Each upload keeps
     * its file id on its record (meta), so a page of an earlier upload (another tab, or the back
     * button) can't read or change the newer file under its own record.
     *
     * Not exposed over JSON-RPC: only the import pages use it, and they check connector.manage.
     *
     * @param  int  $integrationId  The upload's integration record.
     */
    public function isCurrentUpload(int $integrationId): bool
    {
        $upload = $this->currentUploadId();
        if ($upload === null || $integrationId <= 0) {
            return false;
        }

        $integration = $this->integrationService->get($integrationId);

        return is_object($integration) && (string) ($integration->meta ?? '') === $upload;
    }

    /**
     * A fingerprint of the current upload's table: the file, sheet, heading row and headings.
     * The matching page sends it along; when the sheet or heading row was changed since (in
     * another tab), its matching is for other columns and nothing is checked.
     *
     * Pass the table a step already read, so the fingerprint and the rows it uses come from the
     * same read: another tab can save another sheet or heading row in between two reads.
     *
     * Not exposed over JSON-RPC: only the import pages use it, and they check connector.manage.
     *
     * @param  ImportTable|null  $table  The table to fingerprint; null reads the current one.
     * @return string|null Null when there is no upload.
     */
    public function tableVersion(?ImportTable $table = null): ?string
    {
        $upload = session(self::SESSION_FILE);
        $table ??= $this->currentTable();
        if (! ImportFiles::isId($upload) || $table === null) {
            return null;
        }

        return sha1(json_encode([$upload, $table->sheetIndex, $table->headerRow, $table->headers], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '');
    }

    /**
     * The table of the current upload, or null when there is none (or it was cleaned up).
     *
     * Not exposed over JSON-RPC: only the import pages use it, and they check connector.manage.
     */
    public function currentTable(): ?ImportTable
    {
        $id = session(self::SESSION_FILE);

        return ImportFiles::isId($id) ? $this->importFiles->table($id) : null;
    }

    /**
     * Reads an uploaded file, keeps it for the next steps and creates the Connector
     * integration record with its headings.
     *
     * Any format FileReader reads works: CSV, TSV, text, Excel (.xlsx) and a Trello board export
     * (.json). The upload replaces
     * the session's previous one.
     *
     * Not exposed over JSON-RPC: it has no permission check of its own, and only the upload
     * page, which checks connector.manage, calls it. (It was marked @api before, but a JSON-RPC
     * call can't send an uploaded file, so no API client could have used it.)
     *
     * @param  UploadedFile  $file  The uploaded file.
     * @return int The id of the created integration record.
     *
     * @throws ImportFileException When the file can't be read, or it or its record can't be saved; the
     *                             message is for the person.
     */
    public function processUpload(UploadedFile $file): int
    {
        $table = $this->fileReader->read($file->getRealPath());
        $table->fileName = $file->getClientOriginalName();
        // Checked before anything changes, so a file with too many columns keeps the previous upload.
        $fields = $this->encodeFields($table->headers);

        // The new upload and its record are saved before the previous upload is removed: if
        // saving fails, the previous one is still there for the page that shows it (another tab).
        try {
            $upload = $this->importFiles->store($file->getRealPath(), $table);
        } catch (\RuntimeException $e) {
            Log::error($e);

            throw new ImportFileException(__('notification.import_file_not_saved'), previous: $e);
        }

        $integration = new Integration;
        $integration->fields = $fields;
        // Which upload the record is for: see isCurrentUpload().
        $integration->meta = $upload;

        $id = (int) $this->integrationService->create($integration);
        if ($id <= 0) {
            $this->importFiles->delete($upload);

            throw new ImportFileException(__('notification.import_file_not_saved'));
        }

        $previous = session(self::SESSION_FILE);
        session([self::SESSION_FILE => $upload]);
        if (ImportFiles::isId($previous) && $previous !== $upload) {
            $this->importFiles->delete($previous);
        }

        return $id;
    }

    /**
     * Reads the current upload again with another sheet or heading row.
     *
     * Not exposed over JSON-RPC: it changes an integration record by id, and only the import
     * pages, which check connector.manage, call it.
     *
     * @param  int  $integrationId  The upload's integration record, whose headings are updated.
     * @param  int|null  $sheetIndex  Excel sheet to read; null keeps the detected one.
     * @param  int|null  $headerRow  Row the headings are on; null to find it.
     *
     * The table and the record's headings are saved under one lock per upload: two changes
     * at once (two tabs) would otherwise leave the table of one and the headings of the other,
     * and the matching page would then call its columns out of date on every refresh.
     *
     * @throws ImportFileException When there is no upload, the record is for an earlier upload,
     *                             that sheet or row can't be used, another change to the same
     *                             upload is still being saved, or the change can't be saved (the
     *                             table and headings are then left as they were).
     */
    public function rereadUpload(int $integrationId, ?int $sheetIndex, ?int $headerRow): ImportTable
    {
        $id = session(self::SESSION_FILE);
        if (! ImportFiles::isId($id) || ! $this->importFiles->hasSource($id)) {
            throw new ImportFileException(__('notification.import_file_gone'));
        }
        if (! $this->isCurrentUpload($integrationId)) {
            throw new ImportFileException(__('notification.import_file_replaced'));
        }

        // Read and checked before the lock: an upload never changes once stored, so this needs no
        // lock, and a large file downloaded from S3 and parsed doesn't keep another tab waiting.
        // Only saving the table and its headings as a pair is locked.
        try {
            $table = $this->importFiles->withSource($id, fn (string $path): ImportTable => $this->fileReader->read($path, $sheetIndex, $headerRow));
        } catch (ImportFileException $e) {
            // The reader's own message (that sheet or row can't be used): not "file gone",
            // which the next catch would make of it, since it is a RuntimeException too.
            throw $e;
        } catch (\RuntimeException $e) {
            // Removed (the daily cleanup) or unreadable on the file storage since the check.
            Log::warning('Import file '.$id.' could not be read again', ['exception' => $e]);

            throw new ImportFileException(__('notification.import_file_gone'), previous: $e);
        }
        // The file's own name, as the upload stored it (the reader doesn't know it).
        $table->fileName = $this->importFiles->table($id)?->fileName;
        $fields = $this->encodeFields($table->headers);

        try {
            return Cache::lock('csvimport.table.'.$id, 120)->block(static::TABLE_LOCK_WAIT, function () use ($id, $integrationId, $table, $fields): ImportTable {
                $previousTable = $this->importFiles->table($id);
                try {
                    $this->importFiles->saveTable($id, $table);
                    $patched = $this->integrationService->patch($integrationId, ['fields' => $fields]);
                } catch (\RuntimeException|\PDOException $e) {
                    Log::error($e);
                    $patched = false;
                }

                // Headings that weren't saved with the table: the table goes back to the one
                // they belong to, so the matching page doesn't call its columns out of date.
                if (! $patched) {
                    if ($previousTable !== null) {
                        $this->importFiles->saveTable($id, $previousTable);
                    }

                    throw new ImportFileException(__('notification.import_file_not_saved'));
                }

                return $table;
            });
        } catch (LockTimeoutException $e) {
            throw new ImportFileException(__('notification.import_file_busy'), previous: $e);
        }
    }

    /**
     * Headings as stored on the integration record: JSON, because headings may contain commas.
     *
     * @param  array<int, string>  $headers
     *
     * @throws ImportFileException When they don't fit the record, or the matching page would
     *                             have more columns than the server accepts from one form.
     */
    private function encodeFields(array $headers): string
    {
        $fields = json_encode(array_values($headers), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $maxColumns = self::maxMatchingColumns();
        if (strlen($fields) > self::MAX_FIELDS_BYTES || ($maxColumns !== null && count($headers) > $maxColumns)) {
            throw new ImportFileException(__('notification.import_file_too_many_columns'));
        }

        return $fields;
    }

    /**
     * Most columns the matching page can send back: one field per column, and PHP drops the
     * fields past max_input_vars without an error, so later columns' matching would be lost.
     * Null when the server sets no limit.
     */
    public static function maxMatchingColumns(): ?int
    {
        $limit = (int) ini_get('max_input_vars');

        return $limit > 0 ? max(1, $limit - self::MATCHING_FORM_OTHER_FIELDS) : null;
    }
}

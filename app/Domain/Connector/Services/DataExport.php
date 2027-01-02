<?php

declare(strict_types=1);

namespace Leantime\Domain\Connector\Services;

use Leantime\Core\Domains\BaseService;
use Leantime\Domain\Audit\Repositories\Audit as AuditRepository;
use Leantime\Domain\Connector\Permissions\ConnectorPermissions;
use Leantime\Domain\Tickets\Services\TodoExport;

/**
 * The download of the to-dos on the Import & export page: one CSV file, or a ZIP with the comments in a second one.
 * It is complete before it is handed over; anything that goes wrong is an exception.
 */
class DataExport extends BaseService
{
    /** What can be exported => its part of the file name. */
    public const CONTENTS = ['todos' => 'to-dos', 'comments' => 'comments'];

    /**
     * @param  TodoExport  $todoExport  Writes the CSV files and checks what the person may see.
     * @param  AuditRepository  $audit  Keeps who exported, and when.
     */
    public function __construct(private readonly TodoExport $todoExport, private readonly AuditRepository $audit) {}

    /**
     * Makes the file to download. Needs connector.manage and users.view.
     *
     * @param  array<int, string>  $contents  Keys of CONTENTS, at least one.
     * @return array{name: string, type: string, file: resource} The file, at its start. It is removed when it is closed.
     */
    public function create(array $contents): array
    {
        $this->authorize(ConnectorPermissions::MANAGE, forceGlobal: true);

        // A large Leantime takes longer than the usual limit.
        if (function_exists('set_time_limit')) {
            set_time_limit(300);
        }

        $date = dtHelper()->userNow()->format('Y-m-d');
        $files = [];
        foreach ($contents as $content) {
            $files['leantime-'.self::CONTENTS[$content].'-'.$date.'.csv'] = $content === 'comments' ? $this->todoExport->comments() : $this->todoExport->todos();
        }

        $export = count($files) === 1
            ? ['name' => array_key_first($files), 'type' => 'text/csv; charset=utf-8', 'file' => reset($files)]
            : ['name' => 'leantime-export-'.$date.'.zip', 'type' => 'application/zip', 'file' => self::zip($files)];
        $this->audit->storeEvent('connector.export', implode(',', $contents), 'export', 0, (int) $this->currentUserId());

        return $export;
    }

    /**
     * Puts the files into one ZIP.
     *
     * @param  array<string, resource>  $files  Temporary files by the name they get in the ZIP.
     * @return resource
     */
    private static function zip(array $files)
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'lt-export');
        $zip = new \ZipArchive;
        try {
            $complete = $zip->open($path, \ZipArchive::OVERWRITE) === true;
            foreach ($files as $name => $file) {
                $complete = $complete && $zip->addFile(stream_get_meta_data($file)['uri'], $name);
            }

            // close() reads and writes the files, so this is where a full disk shows.
            return $complete && $zip->close() ? fopen($path, 'rb') : throw new \RuntimeException('Could not write the export file.');
        } finally {
            // A ZIP that wasn't closed is still written when it goes, so that comes first. The open
            // file stays readable, and nothing is left behind if the download stops halfway.
            unset($zip);
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
}

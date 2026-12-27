<?php

declare(strict_types=1);

namespace Leantime\Domain\Connector\Services;

use Leantime\Core\Domains\BaseService;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Domain\Connector\Permissions\ConnectorPermissions;
use Leantime\Domain\Tickets\Services\TodoExport;

/**
 * The download of the "Export data" page: one CSV file, or a ZIP when several things are ticked.
 *
 * Every file is complete before it is handed over; anything that goes wrong is an exception.
 */
class DataExport extends BaseService
{
    /** What can be exported => its part of the file name. */
    public const CONTENTS = ['todos' => 'to-dos', 'comments' => 'comments'];

    /** @param  TodoExport  $todoExport  Writes the CSV files and checks what the person may see. */
    public function __construct(private readonly TodoExport $todoExport) {}

    /**
     * Makes the file to download.
     *
     * @param  array<int, string>  $contents  Keys of CONTENTS, at least one.
     * @return array{name: string, type: string, file: resource} The file, at its start. It is removed when it is closed.
     *
     * @throws AuthorizationException Without connector.manage or users.view.
     */
    public function create(array $contents): array
    {
        $this->authorize(ConnectorPermissions::MANAGE, forceGlobal: true);

        $date = dtHelper()->userNow()->format('Y-m-d');
        $files = [];
        foreach ($contents as $content) {
            $files['leantime-'.self::CONTENTS[$content].'-'.$date.'.csv'] = match ($content) {
                'todos' => $this->todoExport->todos(),
                'comments' => $this->todoExport->comments(),
            };
        }

        return count($files) === 1
            ? ['name' => array_key_first($files), 'type' => 'text/csv; charset=utf-8', 'file' => reset($files)]
            : ['name' => 'leantime-export-'.$date.'.zip', 'type' => 'application/zip', 'file' => self::zip($files)];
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

            // The files are read and written here, so this is where a full disk shows.
            $file = $complete && $zip->close() ? fopen($path, 'rb') : false;
            if ($file === false) {
                throw new \RuntimeException('Could not write the export file.');
            }

            return $file;
        } finally {
            // A ZIP that wasn't closed is still written when it goes, so that comes first. An open file
            // stays readable, and nothing is left behind if the download stops halfway.
            unset($zip);
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
}

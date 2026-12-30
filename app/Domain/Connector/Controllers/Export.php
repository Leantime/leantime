<?php

declare(strict_types=1);

namespace Leantime\Domain\Connector\Controllers;

use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\Controller;
use Leantime\Core\Controller\Frontcontroller;
use Leantime\Core\Files\FileManager;
use Leantime\Domain\Connector\Permissions\ConnectorPermissions;
use Leantime\Domain\Connector\Services\DataExport;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The download of the "Export your data" section on the Integrations page.
 */
class Export extends Controller
{
    /** How much of the file is sent at once, in bytes. */
    private const PART = 1024 * 1024;

    private DataExport $export;

    /** @param  DataExport  $export  Makes the file. */
    public function init(DataExport $export): void
    {
        $this->export = $export;
    }

    /** @param  array<string, mixed>  $params  The form: contents[], keys of DataExport::CONTENTS to download. */
    #[RequiresPermission(ConnectorPermissions::MANAGE, global: true)]
    public function post(array $params): Response
    {
        $ticked = (array) ($params['contents'] ?? []);
        $contents = array_values(array_filter(array_keys(DataExport::CONTENTS), fn (string $content): bool => in_array($content, $ticked, true)));
        if ($contents === []) {
            $this->tpl->setNotification('notification.export_nothing_chosen', 'error');

            return Frontcontroller::redirect(BASE_URL.'/connector/show');
        }

        ['name' => $name, 'type' => $type, 'file' => $file] = $this->export->create($contents);

        return new StreamedResponse(function () use ($file): void {
            // In parts: where PHP buffers its output, fpassthru() needs as much memory as the file is large.
            while (! feof($file)) {
                echo fread($file, self::PART);
                if (ob_get_level() > 0) {
                    ob_flush();
                }
                flush();
            }
            fclose($file);
        }, Response::HTTP_OK, [
            'Content-Type' => $type,
            // Lets the browser tell a download that stopped halfway from a complete one.
            'Content-Length' => (string) fstat($file)['size'],
            'Content-Disposition' => FileManager::contentDisposition('attachment', $name),
            'Cache-Control' => 'no-store, private',
        ]);
    }
}

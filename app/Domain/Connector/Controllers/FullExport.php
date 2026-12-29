<?php

declare(strict_types=1);

namespace Leantime\Domain\Connector\Controllers;

use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\Controller;
use Leantime\Core\Controller\Frontcontroller;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Core\Files\FileManager;
use Leantime\Domain\Connector\Permissions\ConnectorPermissions;
use Leantime\Domain\Connector\Services\FullExport as FullExportService;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The download of the "Export everything" section on the Integrations page.
 */
class FullExport extends Controller
{
    /** How much of the file is sent at once, in bytes. */
    private const PART = 1024 * 1024;

    private FullExportService $export;

    /** @param  FullExportService  $export  Makes the file. */
    public function init(FullExportService $export): void
    {
        $this->export = $export;
    }

    /** @param  array<string, mixed>  $params  The form: the person's password. */
    #[RequiresPermission(ConnectorPermissions::MANAGE, global: true)]
    public function post(array $params): Response
    {
        $password = $params['password'] ?? '';

        try {
            ['name' => $name, 'type' => $type, 'file' => $file] = $this->export->create(is_string($password) ? $password : '');
        } catch (ValidationException $e) {
            $this->tpl->setNotification($e->getErrorData()['password'][0], 'error');

            return Frontcontroller::redirect(BASE_URL.'/connector/show');
        }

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

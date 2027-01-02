<?php

declare(strict_types=1);

namespace Leantime\Domain\Connector\Controllers;

use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\Controller;
use Leantime\Core\Controller\Frontcontroller;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Core\Files\FileManager;
use Leantime\Core\Http\ApiRequest;
use Leantime\Domain\Connector\Permissions\ConnectorPermissions;
use Leantime\Domain\Connector\Services\FullExport as FullExportService;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * "Export everything" on the Import & export page: its window, and the download.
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

    /** The window that asks for the password. */
    #[RequiresPermission(ConnectorPermissions::MANAGE, global: true)]
    public function get(): Response
    {
        if (! $this->isAllowed()) {
            return $this->tpl->display('errors.error403', responseCode: 403);
        }
        $this->tpl->assign('exportAsksForPassword', $this->export->asksForPassword());

        return $this->tpl->displayPartial('connector::partials.fullExportWindow');
    }

    /** @param  array<string, mixed>  $params  The form: the person's password. */
    #[RequiresPermission(ConnectorPermissions::MANAGE, global: true)]
    public function post(array $params): Response
    {
        if (! $this->isAllowed()) {
            return $this->tpl->display('errors.error403', responseCode: 403);
        }
        $password = $params['password'] ?? '';

        try {
            ['name' => $name, 'type' => $type, 'file' => $file] = $this->export->create(is_string($password) ? $password : '');
        } catch (ValidationException $e) {
            $this->tpl->setNotification($e->getErrorData()['password'][0], 'error');

            return Frontcontroller::redirect(BASE_URL.'/connector/show?tab=export');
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

    /** An admin or owner who is signed in here. An API key or access token is for an app, and gets no full copy. */
    private function isAllowed(): bool
    {
        return ! $this->incomingRequest instanceof ApiRequest && FullExportService::isForAdmins();
    }
}

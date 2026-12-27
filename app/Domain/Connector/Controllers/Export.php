<?php

declare(strict_types=1);

namespace Leantime\Domain\Connector\Controllers;

use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\Controller;
use Leantime\Core\Files\FileManager;
use Leantime\Domain\Connector\Permissions\ConnectorPermissions;
use Leantime\Domain\Connector\Services\DataExport;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The "Export data" page (Administration): choose what to export and download it.
 */
class Export extends Controller
{
    private DataExport $export;

    /** @param  DataExport  $export  Makes the file. */
    public function init(DataExport $export): void
    {
        $this->export = $export;
    }

    /**
     * The page, with the to-dos ticked.
     *
     * @param  array<string, mixed>  $params  Request parameters.
     */
    #[RequiresPermission(ConnectorPermissions::MANAGE, global: true)]
    public function get(array $params): Response
    {
        return $this->page(['todos']);
    }

    /**
     * Downloads what is ticked.
     *
     * @param  array<string, mixed>  $params  The form: contents[], keys of DataExport::CONTENTS.
     */
    #[RequiresPermission(ConnectorPermissions::MANAGE, global: true)]
    public function post(array $params): Response
    {
        $ticked = (array) ($params['contents'] ?? []);
        $contents = array_values(array_filter(array_keys(DataExport::CONTENTS), fn (string $content): bool => in_array($content, $ticked, true)));
        if ($contents === []) {
            $this->tpl->setNotification('notification.export_nothing_chosen', 'error');

            return $this->page([], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        ['name' => $name, 'type' => $type, 'file' => $file] = $this->export->create($contents);

        return new StreamedResponse(function () use ($file): void {
            fpassthru($file);
            fclose($file);
        }, Response::HTTP_OK, [
            'Content-Type' => $type,
            // Lets the browser tell a download that stopped halfway from a complete one.
            'Content-Length' => (string) fstat($file)['size'],
            'Content-Disposition' => FileManager::contentDisposition('attachment', $name),
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /** @param  array<int, string>  $ticked  Keys of DataExport::CONTENTS. */
    private function page(array $ticked, int $status = Response::HTTP_OK): Response
    {
        $this->tpl->assign('ticked', $ticked);

        return $this->tpl->display('connector.export', responseCode: $status);
    }
}

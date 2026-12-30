<?php

namespace Leantime\Domain\Connector\Controllers;

use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\Controller;
use Leantime\Core\Files\FileManager;
use Leantime\Domain\Auth\Models\Roles;
use Leantime\Domain\Auth\Services\Auth;
use Leantime\Domain\Connector\Permissions\ConnectorPermissions;
use Leantime\Domain\Connector\Services;

class Show extends Controller
{
    private Services\Providers $providerService;

    private Services\FullExport $fullExport;

    private Services\FullImportRun $fullImport;

    /**
     * constructor - initialize private variables
     */
    public function init(Services\Providers $projectService, Services\FullExport $fullExport, Services\FullImportRun $fullImport): void
    {
        $this->providerService = $projectService;
        $this->fullExport = $fullExport;
        $this->fullImport = $fullImport;
    }

    /**
     * get - handle get requests
     */
    #[RequiresPermission(ConnectorPermissions::MANAGE, global: true)]
    public function get($params)
    {
        $providers = $this->providerService->getProviders();

        $this->tpl->assign('providers', $providers);
        $this->tpl->assign('exportAsksForPassword', $this->fullExport->asksForPassword());

        // Only the owner can import, so nobody else waits for this look at the database.
        $isOwner = Auth::userIsAtLeast(Roles::$owner, true);
        $whyNot = $isOwner ? $this->fullImport->whyNot() : null;
        $this->tpl->assign('importWhyNot', $whyNot);
        $this->tpl->assign('importLimit', round(FileManager::getMaximumFileUploadSize() / 1024 / 1024).' MB');
        $this->tpl->assign('showFullImport', $isOwner && $whyNot !== 'notification.full_import_off');

        return $this->tpl->display('connector.show');
    }

    /**
     * post - handle post requests
     */
    #[RequiresPermission(ConnectorPermissions::MANAGE, global: true)]
    public function post($params)
    {
        // Redirect.
    }
}

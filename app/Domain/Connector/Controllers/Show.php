<?php

namespace Leantime\Domain\Connector\Controllers;

use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\Controller;
use Leantime\Domain\Auth\Models\Roles;
use Leantime\Domain\Auth\Services\Auth;
use Leantime\Domain\Connector\Permissions\ConnectorPermissions;
use Leantime\Domain\Connector\Services;
use Leantime\Domain\CsvImport\Services\Presets;
use Symfony\Component\HttpFoundation\Response;

/**
 * The Import & export page: every way to bring data in or take it out.
 */
class Show extends Controller
{
    private Services\Providers $providerService;

    private Presets $presets;

    private Services\FullImportRun $fullImport;

    /** @param  Presets  $presets  The tools whose files the CSV import recognises. */
    public function init(Services\Providers $providerService, Presets $presets, Services\FullImportRun $fullImport): void
    {
        $this->providerService = $providerService;
        $this->presets = $presets;
        $this->fullImport = $fullImport;
    }

    /** @param  array<string, mixed>  $params  "tab" is import (when left out) or export. */
    #[RequiresPermission(ConnectorPermissions::MANAGE, global: true)]
    public function get(array $params): Response
    {
        $this->tpl->assign('tab', ($params['tab'] ?? '') === 'export' ? 'export' : 'import');
        $this->tpl->assign('tools', $this->presets->tools($this->language));
        // The CSV import has a card of its own; these are what plugins add.
        $this->tpl->assign('providers', array_diff_key($this->providerService->getProviders(), ['csv_importer' => true]));

        // Only the owner can import, and only on this tab, so nobody else waits for this look at the database.
        $whyNot = ($params['tab'] ?? '') !== 'export' && Auth::userIsAtLeast(Roles::$owner, true) ? $this->fullImport->whyNot() : 'notification.full_import_off';
        $this->tpl->assign('importWhyNot', $whyNot);
        $this->tpl->assign('showFullImport', $whyNot !== 'notification.full_import_off');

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

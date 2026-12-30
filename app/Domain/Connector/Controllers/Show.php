<?php

namespace Leantime\Domain\Connector\Controllers;

use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\Controller;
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

    /** @param  Presets  $presets  The tools whose files the CSV import recognises. */
    public function init(Services\Providers $providerService, Presets $presets): void
    {
        $this->providerService = $providerService;
        $this->presets = $presets;
    }

    /** @param  array<string, mixed>  $params  "tab" is import (when left out) or export. */
    #[RequiresPermission(ConnectorPermissions::MANAGE, global: true)]
    public function get(array $params): Response
    {
        $this->tpl->assign('tab', ($params['tab'] ?? '') === 'export' ? 'export' : 'import');
        $this->tpl->assign('tools', $this->presets->tools($this->language));
        // The CSV import has a card of its own; these are what plugins add.
        $this->tpl->assign('providers', array_diff_key($this->providerService->getProviders(), ['csv_importer' => true]));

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

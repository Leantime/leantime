<?php

namespace Leantime\Domain\CsvImport\Controllers;

use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\Controller;
use Leantime\Core\Controller\Frontcontroller;
use Leantime\Domain\Connector\Permissions\ConnectorPermissions;
use Leantime\Domain\Connector\Services\Integrations;
use Leantime\Domain\CsvImport\Exceptions\ImportFileException;
use Leantime\Domain\CsvImport\Services\CsvImport as CsvImportService;
use Leantime\Domain\CsvImport\Services\Presets;
use Leantime\Domain\Plugins\Services\Plugins;
use Symfony\Component\HttpFoundation\Response;

/**
 * Shows what was found in an uploaded file before anything is mapped: format, sheet, rows,
 * heading row, columns and the first rows. The person can pick another sheet or heading row.
 */
class Preview extends Controller
{
    /** Rows shown in the preview. */
    private const PREVIEW_ROWS = 5;

    /** Above this many rows the page says the import may take a while. */
    public const LARGE_FILE_ROWS = 1000;

    /** The plugin that lets an AI assistant do a more complicated move. */
    public const MCP_PLUGIN = 'McpServer';

    private CsvImportService $csvImport;

    private Plugins $plugins;

    private Integrations $integrations;

    private Presets $presets;

    /**
     * Initializes the controller dependencies.
     */
    public function init(CsvImportService $csvImport, Plugins $plugins, Integrations $integrations, Presets $presets): void
    {
        $this->csvImport = $csvImport;
        $this->plugins = $plugins;
        $this->integrations = $integrations;
        $this->presets = $presets;
    }

    /**
     * Shows the file summary and preview.
     *
     * @param  array  $params  Request parameters; integrationId is the upload's integration record.
     */
    #[RequiresPermission(ConnectorPermissions::MANAGE, global: true)]
    public function get(array $params): Response
    {
        $table = $this->csvImport->currentTable();
        $integrationId = (int) ($params['integrationId'] ?? 0);

        if ($table === null || $integrationId <= 0) {
            $this->tpl->setNotification($this->language->__('notification.import_file_gone'), 'error');

            return Frontcontroller::redirect(BASE_URL.'/connector/integration?provider='.$this->csvImport->id);
        }

        // A newer file was uploaded since this page's record was made: don't show it under this one.
        if (! $this->csvImport->isCurrentUpload($integrationId)) {
            return $this->toNewerUpload();
        }

        $this->tpl->assign('provider', $this->csvImport);
        $this->tpl->assign('table', $table);
        $this->tpl->assign('preview', $table->preview(self::PREVIEW_ROWS));
        $this->tpl->assign('integrationId', $integrationId);
        $this->tpl->assign('largeFile', $table->rowCount() > self::LARGE_FILE_ROWS);
        $this->tpl->assign('mcpServerEnabled', $this->plugins->isEnabled(self::MCP_PLUGIN));
        // What each row is: asked here. A choice already made for this upload is shown as chosen.
        $entities = $this->integrations->getAvailableEntities();
        $this->tpl->assign('leantimeEntities', $entities);
        $integration = $this->integrations->get($integrationId);
        $chosenEntity = is_object($integration) ? (string) ($integration->entity ?? '') : '';
        // A file from a tool Leantime knows: the hint says so.
        $preset = $this->presets->recognise(array_map(strval(...), $table->headers));
        $this->tpl->assign('preset', $preset);
        // Nothing chosen yet and the tool's rows can only be one thing (to-dos): the select starts
        // on it and the hint says why, so the person sees the choice and can change it.
        $suggestedEntity = $chosenEntity === '' ? $this->presets->defaultEntity($preset) : null;
        if ($suggestedEntity !== null && isset($entities[$suggestedEntity])) {
            $chosenEntity = $suggestedEntity;
        } else {
            $suggestedEntity = null;
        }
        $this->tpl->assign('chosenEntity', $chosenEntity);
        $this->tpl->assign('suggestedEntity', $suggestedEntity);
        // A tool's export without the column that names each row: how to get it next time.
        $this->tpl->assign('missingKeyHint', $this->presets->missingKeyHint($preset, array_map(strval(...), $table->headers), $table->rows));

        return $this->tpl->display('csvImport.preview');
    }

    /**
     * Reads the file again with the sheet or heading row the person picked.
     *
     * @param  array  $params  Request parameters: integrationId, sheetIndex, headerRow.
     */
    #[RequiresPermission(ConnectorPermissions::MANAGE, global: true)]
    public function post(array $params): Response
    {
        $integrationId = (int) ($params['integrationId'] ?? 0);
        $sheetIndex = isset($params['sheetIndex']) && is_numeric($params['sheetIndex']) ? (int) $params['sheetIndex'] : null;
        $headerRow = isset($params['headerRow']) && is_numeric($params['headerRow']) && (int) $params['headerRow'] > 0 ? (int) $params['headerRow'] : null;

        // A page of an earlier upload must not read the newer file again under its own record.
        if (! $this->csvImport->isCurrentUpload($integrationId)) {
            return $this->toNewerUpload();
        }

        // A different sheet has its own heading row: find it again.
        $current = $this->csvImport->currentTable();
        if ($current !== null && $sheetIndex !== null && $sheetIndex !== $current->sheetIndex) {
            $headerRow = null;
        }

        try {
            $this->csvImport->rereadUpload($integrationId, $sheetIndex, $headerRow);
        } catch (ImportFileException $e) {
            $this->tpl->setNotification($e->getMessage(), 'error');
        }

        return Frontcontroller::redirect(BASE_URL.'/csvImport/preview?integrationId='.$integrationId);
    }

    /**
     * Back to the upload page, saying a newer file was uploaded and nothing was changed.
     */
    private function toNewerUpload(): Response
    {
        $this->tpl->setNotification($this->language->__('notification.import_file_replaced'), 'error');

        return Frontcontroller::redirect($this->csvImport->stepUrl('connect'));
    }
}

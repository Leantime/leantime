<?php

declare(strict_types=1);

namespace Leantime\Command;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Domain\Connector\Services\FullImportRun;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Imports the file of "Export everything" into a new Leantime, for files too large for the page.
 *
 * Usage:
 *   php bin/leantime system:import leantime-everything-2027-01-11.zip
 */
#[AsCommand(name: 'system:import', description: 'Imports the ZIP of Export everything into a new Leantime')]
class ImportEverythingCommand extends Command
{
    protected $signature = 'system:import {file : The ZIP from Export everything} {--force : Import without asking}';

    /** Shows what is in the file, asks, and imports it. */
    public function handle(FullImportRun $import): int
    {
        $path = (string) $this->argument('file');
        if (! is_file($path)) {
            $this->error('There is no file at '.$path);

            return self::FAILURE;
        }

        try {
            $why = $import->whyNot();
            if ($why !== null) {
                throw new ValidationException(['file' => [$why]]);
            }

            $about = $import->check($path);
            $replaced = $import->replaced();
            $this->table(['In the file', 'Number'], array_map(null, array_keys($about['counts']), array_values($about['counts'])));
            $this->line(sprintf(__('text.import_everything_replaces'), $replaced['projects'], $replaced['todos']));
            if (! $this->option('force') && ! $this->confirm(__('label.import_everything_confirm').'?')) {
                return self::FAILURE;
            }

            $result = $import->run($path);
        } catch (ValidationException $e) {
            $this->error(__($e->getErrorData()['file'][0] ?? 'notification.full_import_failed'));

            return self::FAILURE;
        } catch (\Throwable $e) {
            Log::error($e);
            $this->error(__('notification.full_import_failed'));

            return self::FAILURE;
        }

        $this->info($result['uploadsLeftOut'] === []
            ? __('notification.full_import_done')
            : sprintf(__('notification.full_import_done_without'), implode(', ', $result['uploadsLeftOut'])));

        return self::SUCCESS;
    }
}

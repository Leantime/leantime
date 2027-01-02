<?php

declare(strict_types=1);

namespace Leantime\Command;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Core\Http\TrustedAppUrl;
use Leantime\Domain\Connector\Services\FullImportRun;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;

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
    public function handle(FullImportRun $import, TrustedAppUrl $trustedUrl): int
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

            // Links and images in the texts get this address. A command doesn't have one of its own.
            $address = $trustedUrl->get();
            if ($address === null) {
                throw new ValidationException(['file' => ['notification.full_import_no_address']]);
            }
            $this->useCachesOf($address);

            $about = $import->check($path);
            $replaced = $import->replaced();
            $this->table(['In the file', 'Number'], array_map(null, array_keys($about['counts']), array_values($about['counts'])));
            if ($about['unknown'] !== []) {
                $this->warn(self::plain(FullImportRun::unknownText($about['unknown'])));
            }
            if ($about['admins'] !== []) {
                $this->line(self::plain(__('label.import_everything_admins').': '.implode(', ', $about['admins'])));
            }
            if ($about['missingRoles'] !== []) {
                $this->warn(self::plain(FullImportRun::missingRolesText('text.import_everything_roles', $about['missingRoles'])));
            }
            $overwrite = sprintf(__('label.import_everything_confirm'), $replaced['projects'], $replaced['todos']);
            if ($this->option('force')) {
                $this->line($overwrite);
            } elseif (! $this->confirm($overwrite)) {
                return self::FAILURE;
            }

            // Ctrl+C ends like a normal stop, so the clean-up runs.
            $this->trap(fn (): array => [SIGINT, SIGTERM], function (): void {
                exit(self::FAILURE);
            });
            $result = $import->run($path, $address);
        } catch (ValidationException $e) {
            $this->error(__($e->getErrorData()['file'][0] ?? 'notification.full_import_failed'));

            return self::FAILURE;
        } catch (\Throwable $e) {
            // Without the message: a database error repeats the values, and they are private.
            Log::error('The full import failed.', ['type' => $e::class, 'code' => $e->getCode(), 'at' => basename($e->getFile()).':'.$e->getLine()]);
            $this->error(__('notification.full_import_failed'));

            return self::FAILURE;
        }

        $this->info(self::plain(FullImportRun::report($result)));

        return self::SUCCESS;
    }

    /** Names come from the file. They can't change how the rest of the screen looks. */
    private static function plain(string $text): string
    {
        return OutputFormatter::escape((string) preg_replace('/\p{C}+/u', '', $text));
    }

    /** Caches are kept by address. The website would go on with old settings if this forgot only its own. */
    private function useCachesOf(string $address): void
    {
        if ((string) config('app.url') === $address) {
            return;
        }
        config(['app.url' => $address]);
        foreach (['cache', 'cache.store'] as $name) {
            app()->forgetInstance($name);
        }
        Cache::clearResolvedInstance('cache');
    }
}

<?php

namespace Leantime\Command;

use Illuminate\Console\Command;
use Illuminate\Contracts\Container\BindingResolutionException;
use Leantime\Core\Db\DatabaseBackup;
use Leantime\Core\Events\EventDispatcher;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Class BackupDbCommand
 *
 * Command to back up the database.
 *
 * Usage:
 *   php bin/leantime db:backup
 */
#[AsCommand(
    name: 'db:backup',
    description: 'Backs up database',
)]
class BackupDbCommand extends Command
{
    protected function configure(): void
    {
        parent::configure();
    }

    /**
     * Execute the command
     *
     *
     * @return int 0 if everything went fine, or an exit code.
     *
     * @throws BindingResolutionException
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $file = app()->make(DatabaseBackup::class)->create();
        } catch (\Throwable $e) {
            $io->error(array_filter([
                'The database backup failed. No backup file was made.',
                $e->getMessage(),
                EventDispatcher::dispatch_filter('problemHelp', '', ['problem' => 'backup', 'format' => 'text'], 'leantime.command'),
            ]));

            return Command::FAILURE;
        }

        $io->success(['The database is backed up.', $file]);

        return Command::SUCCESS;
    }
}

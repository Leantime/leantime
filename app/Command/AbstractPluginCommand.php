<?php

namespace Leantime\Command;

use Illuminate\Console\Command;
use Leantime\Domain\Plugins\Exceptions\PluginChangeRefusedException;
use Leantime\Domain\Plugins\Models\InstalledPlugin;
use Leantime\Domain\Plugins\Services\Plugins;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Class AbstractPluginCommand
 */
abstract class AbstractPluginCommand extends Command
{
    protected SymfonyStyle $io;

    /**
     * Constructor.
     */
    public function __construct(
        protected readonly Plugins $plugins
    ) {
        parent::__construct();
    }

    /**
     * Execute the command
     *
     * @return int 0 if everything went fine, or an exit code.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->input = $input;
        $this->io = new SymfonyStyle($input, $output);

        return $this->executeCommand();
    }

    /**
     * Execute the actual command.
     */
    abstract protected function executeCommand(): int;

    /**
     * Asks a confirmation question.
     */
    public function confirm($question, $default = false): bool
    {
        return $this->io->confirm($question, ! $this->input->isInteractive());
    }

    /**
     * Says why a plugin was not installed or deleted.
     *
     * @param  string  $hint  What to do about it. Without one, the setting is named when that is the reason.
     */
    protected function refused(PluginChangeRefusedException $exception, string $hint = ''): int
    {
        if ($hint === '' && $this->plugins->isPluginFolderReadOnly()) {
            $hint = 'LEAN_PLUGINS_READ_ONLY is on in the configuration of this install.';
        }

        $this->io->error(array_values(array_filter([$exception->getMessage(), $hint])));

        return Command::FAILURE;
    }

    /**
     * @return array|InstalledPlugin[]
     */
    protected function getAllPlugins(): array
    {
        return array_values(
            array_merge(
                $this->plugins->getAllPlugins() ?: [],
                $this->plugins->discoverNewPlugins(),
            )
        );
    }

    protected function getPlugin(string $name): InstalledPlugin
    {
        foreach ($this->getAllPlugins() as $plugin) {
            if ($name === $plugin->name) {
                return $plugin;
            }
        }

        throw new RuntimeException(sprintf('Invalid plugin name: %s', $name));
    }
}

<?php

namespace Leantime\Command;

use Illuminate\Console\Command;
use Leantime\Domain\Plugins\Exceptions\PluginChangeRefusedException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;

/**
 * Class RemovePluginCommand
 *
 * This class represents a command that deletes plugins, with their files and data.
 */
#[AsCommand(
    name: 'plugin:remove',
    description: 'Delete a plugin with its files in app/Plugins. This can delete the data it saved too',
)]
class RemovePluginCommand extends AbstractPluginCommand
{
    /**
     * {@inheritdoc}
     */
    protected function configure(): void
    {
        $this->addArgument('plugin', InputArgument::REQUIRED, 'The plugin name');
        $this->addOption('force', 'f', InputOption::VALUE_NONE, 'Delete it without asking. Needed with --no-interaction.');
        $this->setHelp(<<<'HELP'
            Deletes a plugin from this server. <comment>This deletes its files in app/Plugins</comment> and can delete the data it saved.
            It can't be undone.

            Turn the plugin off first with <info>plugin:disable</info>. A plugin that is off keeps its files and its data,
            so leave it off if you may want them later.

            It asks before it deletes anything. A script needs <info>--force</info>: <info>--no-interaction</info> alone deletes nothing.
            HELP);
    }

    /**
     * {@inheritdoc}
     */
    protected function executeCommand(): int
    {
        $name = $this->input->getArgument('plugin');
        $plugin = $this->getPlugin($name);

        if (! isset($plugin->id)) {
            throw new RuntimeException(sprintf('Plugin %s is not installed', $plugin->name));
        }

        // The service refuses these too. Here it is said before the question.
        if ($this->plugins->isPluginFolderReadOnly()) {
            return $this->refused(PluginChangeRefusedException::readOnly());
        }

        if ($plugin->type === 'system') {
            $this->io->error(__('text.system_plugin_locked'));

            return Command::FAILURE;
        }

        if ($plugin->enabled) {
            return $this->refused(PluginChangeRefusedException::stillOn($plugin->name), sprintf('To turn it off: plugin:disable %s', $plugin->name));
        }

        $this->io->warning(sprintf(
            'This deletes the files of plugin %s in app/Plugins/%s and can delete the data it saved. It can\'t be undone.',
            $plugin->name,
            $plugin->foldername
        ));

        if (! $this->input->getOption('force')) {
            // plugin:remove used to leave the files, so a script that runs it has to ask for this.
            if (! $this->input->isInteractive()) {
                $this->io->error('Nothing was deleted. Add --force to delete it without a question.');

                return Command::FAILURE;
            }

            if (! $this->confirm(sprintf('Delete plugin %s and its files', $plugin->name))) {
                $this->io->text('Nothing was deleted. To stop using the plugin and keep its data, leave it turned off.');

                return Command::SUCCESS;
            }
        }

        try {
            [$message, $result] = $this->plugins->performPluginAction('remove', $plugin->id);
        } catch (PluginChangeRefusedException $e) {
            return $this->refused($e);
        }

        if ($result !== 'success') {
            $this->io->error(__($message));

            return Command::FAILURE;
        }

        $this->io->success(__($message));

        return Command::SUCCESS;
    }
}

<?php

namespace Unit\app\Command;

use Codeception\Test\Feature\Stub;
use Illuminate\Console\Command;
use Leantime\Command\InstallPluginCommand;
use Leantime\Command\RemovePluginCommand;
use Leantime\Domain\Plugins\Models\InstalledPlugin;
use Leantime\Domain\Plugins\Services\Plugins;
use Symfony\Component\Console\Tester\CommandTester;
use Unit\TestCase;

/**
 * plugin:remove deletes the plugin's files. It says so, asks first, and a script has to ask for it with
 * --force. Like the page, it leaves a plugin alone that is on, or a plugin folder that is read-only.
 */
final class RemovePluginCommandTest extends TestCase
{
    use Stub;

    /** @var array<int, array<int, mixed>> The changes that were asked for. */
    private array $changes = [];

    private function tester(string $command, array $plugin = [], bool $readOnly = false, array $result = ['notification.plugin_remove_success', 'success']): CommandTester
    {
        $this->changes = [];
        $installed = new InstalledPlugin;
        foreach ($plugin + ['id' => 3, 'name' => 'acme/notes', 'foldername' => 'Notes', 'enabled' => false, 'type' => 'custom'] as $property => $value) {
            $installed->{$property} = $value;
        }

        $command = new $command($this->make(Plugins::class, [
            'getAllPlugins' => ['Notes' => $installed],
            'discoverNewPlugins' => [],
            'isPluginFolderReadOnly' => $readOnly,
            'performPluginAction' => function (string $action, mixed $id) use ($result): array {
                $this->changes[] = [$action, $id];

                return $result;
            },
            'installPlugin' => function (string $folder): string {
                $this->changes[] = ['install', $folder];

                return '3';
            },
        ]));
        $command->setLaravel(app());

        return new CommandTester($command);
    }

    private function outputOf(CommandTester $tester): string
    {
        return trim((string) preg_replace('/\s+/', ' ', str_replace('!', ' ', $tester->getDisplay())));
    }

    public function test_the_help_says_that_it_deletes_the_files(): void
    {
        $command = new RemovePluginCommand($this->make(Plugins::class));

        $this->assertStringContainsString('Delete a plugin with its files in app/Plugins', $command->getDescription());
        $this->assertStringContainsString('This deletes its files in app/Plugins', $command->getHelp());
    }

    public function test_it_says_what_it_deletes_and_deletes_only_after_a_yes(): void
    {
        foreach (['no' => [], '' => [], 'yes' => [['remove', 3]]] as $answer => $changes) {
            $tester = $this->tester(RemovePluginCommand::class);
            $tester->setInputs([(string) $answer]);

            $this->assertSame(Command::SUCCESS, $tester->execute(['plugin' => 'acme/notes'], ['interactive' => true]));
            $this->assertStringContainsString('This deletes the files of plugin acme/notes in app/Plugins/Notes', $this->outputOf($tester));
            $this->assertStringContainsString($changes === [] ? 'Nothing was deleted.' : __('notification.plugin_remove_success'), $this->outputOf($tester));
            $this->assertSame($changes, $this->changes);
        }
    }

    public function test_a_script_deletes_only_with_force(): void
    {
        $tester = $this->tester(RemovePluginCommand::class);
        $this->assertSame(Command::FAILURE, $tester->execute(['plugin' => 'acme/notes'], ['interactive' => false]));
        $this->assertStringContainsString('Nothing was deleted. Add --force', $this->outputOf($tester));
        $this->assertSame([], $this->changes);

        $tester = $this->tester(RemovePluginCommand::class);
        $this->assertSame(Command::SUCCESS, $tester->execute(['plugin' => 'acme/notes', '--force' => true], ['interactive' => false]));
        $this->assertStringContainsString('This deletes the files', $this->outputOf($tester));
        $this->assertSame([['remove', 3]], $this->changes);
    }

    public function test_what_can_not_be_deleted_is_said_before_the_question(): void
    {
        foreach ([
            [['enabled' => true], false, 'acme/notes is still on, so it was not deleted. Turn it off first, then delete it. To turn it off: plugin:disable acme/notes'],
            [['enabled' => true], true, 'LEAN_PLUGINS_READ_ONLY is on'],
            [[], true, __('notification.plugins_read_only')],
            [['enabled' => true, 'type' => 'system'], false, __('text.system_plugin_locked')],
        ] as [$plugin, $readOnly, $message]) {
            $tester = $this->tester(RemovePluginCommand::class, $plugin, $readOnly);

            $this->assertSame(Command::FAILURE, $tester->execute(['plugin' => 'acme/notes', '--force' => true]));
            $this->assertStringContainsString($message, $this->outputOf($tester));
            $this->assertSame([], $this->changes);
        }
    }

    public function test_it_fails_when_the_plugin_could_not_be_deleted(): void
    {
        $tester = $this->tester(RemovePluginCommand::class, result: ['notification.plugin_remove_error', 'error']);

        $this->assertSame(Command::FAILURE, $tester->execute(['plugin' => 'acme/notes', '--force' => true]));
        $this->assertStringContainsString(__('notification.plugin_remove_error'), $this->outputOf($tester));
    }

    public function test_installing_is_refused_where_plugins_are_read_only(): void
    {
        $tester = $this->tester(InstallPluginCommand::class, readOnly: true);
        $this->assertSame(Command::FAILURE, $tester->execute(['plugin' => 'acme/notes'], ['interactive' => false]));
        $this->assertStringContainsString(__('notification.plugins_read_only').' LEAN_PLUGINS_READ_ONLY is on', $this->outputOf($tester));
        $this->assertSame([], $this->changes);

        $tester = $this->tester(InstallPluginCommand::class);
        $this->assertSame(Command::SUCCESS, $tester->execute(['plugin' => 'acme/notes'], ['interactive' => false]));
        $this->assertSame([['install', 'Notes']], $this->changes);
    }
}

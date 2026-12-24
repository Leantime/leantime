<?php

namespace Unit\app\Domain\Plugins\Services;

use Codeception\Test\Feature\Stub;
use Illuminate\Support\Facades\Http;
use Leantime\Core\Configuration\AppSettings;
use Leantime\Core\Configuration\Environment;
use Leantime\Core\Plugins\PluginCompatibility;
use Leantime\Domain\Notifications\Services\Notifications;
use Leantime\Domain\Plugins\Models\InstalledPlugin;
use Leantime\Domain\Plugins\Repositories\Plugins as PluginRepository;
use Leantime\Domain\Plugins\Services\Plugins;
use Leantime\Domain\Setting\Services\Setting as SettingsService;
use Leantime\Domain\Users\Services\Users as UsersService;
use Symfony\Component\Process\Process;
use Unit\TestCase;

/**
 * When a plugin can't be turned on, the service knows why, and the administrators are told the same.
 */
final class EnableProblemTest extends TestCase
{
    use Stub;

    private string $pluginDir;

    private InstalledPlugin $plugin;

    /** @var array<int, string> */
    private array $notified = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->pluginDir = sys_get_temp_dir().'/leantime-enable-'.bin2hex(random_bytes(6)).'/';
        mkdir($this->pluginDir.'Notes', 0777, true);
        $this->notified = [];
    }

    protected function tearDown(): void
    {
        foreach (glob($this->pluginDir.'Notes/*') ?: [] as $file) {
            unlink($file);
        }
        @rmdir($this->pluginDir.'Notes');
        rmdir($this->pluginDir);
        parent::tearDown();
    }

    private function service(string $format, string $leantimeVersion = '3.18.0', bool $enabled = false): Plugins
    {
        $plugin = new InstalledPlugin;
        $plugin->id = 3;
        $plugin->name = 'acme/notes';
        $plugin->foldername = 'Notes';
        $plugin->format = $format;
        $plugin->version = '1.0.0';
        $plugin->license = 'key-123';
        $plugin->enabled = $enabled;
        $this->plugin = $plugin;

        $appSettings = new AppSettings;
        $appSettings->appVersion = $leantimeVersion;
        $users = $this->makeEmpty(UsersService::class, ['getNumberOfUsers' => 10, 'getAll' => [['id' => 1, 'role' => '50']]]);
        app()->instance(UsersService::class, $users);
        app()->instance(Notifications::class, $this->makeEmpty(Notifications::class, ['addNotifications' => function (array $notifications): void {
            $this->notified = [...$this->notified, ...array_column($notifications, 'message')];
        }]));

        return $this->make(Plugins::class, [
            'config' => $this->make(Environment::class, ['plugins' => '']),
            'marketplaceUrl' => 'https://marketplace.test',
            'pluginDirectory' => $this->pluginDir,
            'appSettings' => $appSettings,
            'compatibility' => new PluginCompatibility($appSettings),
            'pluginRepository' => $this->makeEmpty(PluginRepository::class, ['getPlugin' => fn (): InstalledPlugin => $plugin, 'enablePlugin' => true, 'disablePlugin' => true]),
            'settingsService' => $this->makeEmpty(SettingsService::class, ['getCompanyId' => 'instance-1', 'getSetting' => '[]']),
            'usersService' => $users,
            'clearCache' => null,
        ]);
    }

    private function composer(string $requires): void
    {
        file_put_contents($this->pluginDir.'Notes/composer.json', json_encode(['extra' => ['leantime' => ['requires' => $requires]]]));
    }

    public function test_a_plugin_that_needs_a_newer_leantime_says_which(): void
    {
        $this->composer('>=3.17 <4.0');
        $service = $this->service('folder', '3.16.2');

        $this->assertFalse($service->enablePlugin(3));

        $message = $service->lastEnableProblem(3)['message'];
        $this->assertStringContainsString('needs Leantime 3.17 or newer', $message);
        $this->assertStringContainsString('3.16.2', $message);
    }

    public function test_a_plugin_that_is_too_old_says_to_update_the_plugin(): void
    {
        $this->composer('>=2.0 <3.0');
        $service = $this->service('folder');

        $this->assertFalse($service->enablePlugin(3));
        $this->assertSame(sprintf(__('text.plugin_problem_needs_newer_plugin'), '3.18.0'), $service->lastEnableProblem(3)['message']);
    }

    public function test_missing_files_are_said_in_plain_words(): void
    {
        Http::fake();

        // The folder is there without the archive: found before the license check, which could create an empty one.
        $service = $this->service('phar');
        $this->assertFalse($service->enablePlugin(3));
        $this->assertSame(__('text.plugin_problem_files_missing'), $service->lastEnableProblem(3)['message']);

        rmdir($this->pluginDir.'Notes');
        foreach (['phar', 'folder'] as $format) {
            $service = $this->service($format);
            $this->assertFalse($service->enablePlugin(3));
            $this->assertSame(__('text.plugin_problem_files_missing'), $service->lastEnableProblem(3)['message'], $format);
        }

        Http::assertNothingSent();
    }

    private function refusedByMarketplace(): void
    {
        // phar.readonly forbids building an archive in this process.
        (new Process([PHP_BINARY, '-d', 'phar.readonly=0', '-r', '(new Phar($argv[1]))->addFromString("composer.json", "{}");', $this->pluginDir.'Notes/Notes.phar']))->mustRun();
        Http::fake(['*' => fn () => Http::response(['valid' => false, 'error' => 'invalid_user_count', 'user_limit' => 3])]);
    }

    public function test_the_marketplaces_reason_is_shown_to_whoever_turns_the_plugin_on(): void
    {
        $this->refusedByMarketplace();
        $service = $this->service('phar');

        $this->assertFalse($service->enablePlugin(3));

        $problem = $service->lastEnableProblem(3);
        $this->assertSame('Notes', $problem['plugin']);
        $this->assertSame(sprintf(__('text.plugin_problem_too_many_users_limit'), 3, 10), $problem['message']);
        $this->assertSame([], $this->notified, 'it was off already, and the reason is on the page');
    }

    public function test_the_administrators_get_the_same_reason_when_a_running_plugin_is_switched_off(): void
    {
        $this->refusedByMarketplace();
        $service = $this->service('phar', enabled: true);

        $this->assertFalse($service->validLicense($this->plugin));

        $this->assertSame([sprintf(__('notification.plugin_switched_off'), 'Notes', sprintf(__('text.plugin_problem_too_many_users_limit'), 3, 10))], $this->notified);
    }

    public function test_a_plugin_that_turns_on_has_no_problem(): void
    {
        $this->composer('>=3.0');
        $service = $this->service('folder');

        $this->assertTrue($service->enablePlugin(3));
        $this->assertNull($service->lastEnableProblem(3));
    }

    public function test_the_lowest_version_reads_as_people_write_it(): void
    {
        $compatibility = new PluginCompatibility(new AppSettings);

        $this->assertSame('3.17', $compatibility->newerLeantimeNeeded('>=3.17 <4.0', '3.16.9'));
        $this->assertSame('3.13.3', $compatibility->newerLeantimeNeeded('>=3.13.3 <4.0', '3.13.2'));
        $this->assertSame('4.0', $compatibility->newerLeantimeNeeded('^4.0', '3.18.0'));
        $this->assertNull($compatibility->newerLeantimeNeeded('>=2.0 <3.0', '3.18.0'));
        $this->assertNull($compatibility->newerLeantimeNeeded('not a range', '3.18.0'));
    }
}

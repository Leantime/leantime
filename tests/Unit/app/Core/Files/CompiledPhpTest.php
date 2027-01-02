<?php

namespace Unit\app\Core\Files;

use Illuminate\Filesystem\Filesystem;
use Leantime\Core\Files\CompiledPhp;
use Leantime\Core\UI\ViewsServiceProvider;
use Symfony\Component\Process\Process;
use Unit\TestCase;

/**
 * PHP keeps compiled files in memory and re-checks them only now and then (every 60 seconds in the
 * official Docker image). The path lists and compiled views Leantime writes, and the files of an
 * updated plugin, must be used at once all the same: a page of a plugin that was just installed
 * and turned on failed until the next check.
 *
 * The scripts run in a separate PHP with OPcache on, set up like the Docker image, because the
 * test process itself usually runs without it.
 */
final class CompiledPhpTest extends TestCase
{
    private string $folder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->folder = sys_get_temp_dir().'/lt-compiled-'.bin2hex(random_bytes(6));
        mkdir($this->folder.'/Plugin', 0777, true);
        $this->folder = (string) realpath($this->folder);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->folder);

        parent::tearDown();
    }

    /** Runs $code with OPcache checking files every 60 seconds; $folder is the test's folder. */
    private function runWithOpcache(string $code): string
    {
        $process = new Process([
            PHP_BINARY,
            '-d', 'opcache.enable=1',
            '-d', 'opcache.enable_cli=1',
            '-d', 'opcache.jit=disable',
            '-d', 'opcache.jit_buffer_size=0',
            '-d', 'display_startup_errors=0',
            '-d', 'display_errors=stderr',
            '-d', 'opcache.revalidate_freq=60',
            '-d', 'opcache.file_update_protection=0',
            '-d', 'opcache.file_cache=',
            '-r', 'if (! function_exists("opcache_get_status") || ! @opcache_get_status(false)) { echo "no opcache"; exit; }'
                .'require '.var_export(APP_ROOT.'/vendor/autoload.php', true).';'
                .'$folder = '.var_export($this->folder, true).';'.$code,
        ]);
        $process->mustRun();

        if ($process->getOutput() === 'no opcache') {
            $this->markTestSkipped('Needs PHP with OPcache.');
        }

        return $process->getOutput();
    }

    /** Starts a script with $lists, a PathManifestRepository for the test's folder. */
    private const LISTS = '
        $app = new Illuminate\Container\Container;
        $app->instance("config", new Illuminate\Config\Repository(["view" => ["compiled" => $folder."/views"]]));
        Illuminate\Container\Container::setInstance($app);
        defined("APP_ROOT") || define("APP_ROOT", $folder);
        $lists = (new ReflectionClass(Leantime\Core\Sessions\PathManifestRepository::class))->newInstanceWithoutConstructor();
        (function () use ($folder) {
            $this->files = new Leantime\Core\Files\CompiledPhp;
            $this->manifestPath = $folder;
            $this->appSettings = new Leantime\Core\Configuration\AppSettings;
        })->call($lists);
        $read = fn () => implode(",", array_filter($lists->loadManifest("viewPaths") ?? ["nothing"]));
    ';

    public function test_a_path_list_written_again_is_read_at_once(): void
    {
        $output = $this->runWithOpcache(self::LISTS.'
            $lists->writeManifest("viewPaths", ["tickets" => "/tickets"]);
            echo $read(), "|";

            // A plugin arrives: the list is deleted and the next request writes it again.
            unlink($folder."/viewPaths.php");
            $lists->writeManifest("viewPaths", ["tickets" => "/tickets", "notes" => "/notes"]);
            echo $read();
        ');

        $this->assertSame('/tickets|/tickets,/notes', $output);
    }

    /** The command line can't drop the web server's compiled copy, so the web server notices itself. */
    public function test_a_path_list_written_by_another_process_is_read_at_once(): void
    {
        $writeElsewhere = $this->folder.'/write.php';
        file_put_contents($writeElsewhere, '<?php require '.var_export(APP_ROOT.'/vendor/autoload.php', true).';'
            .'$folder = '.var_export($this->folder, true).';'.self::LISTS
            .'$lists->writeManifest("viewPaths", ["tickets" => "/tickets", "notes" => "/notes"]);');

        $output = $this->runWithOpcache(self::LISTS.'
            $lists->writeManifest("viewPaths", ["tickets" => "/tickets"]);
            echo $read(), "|";

            sleep(1);
            unlink($folder."/viewPaths.php");
            exec(escapeshellarg(PHP_BINARY)." ".escapeshellarg('.var_export($writeElsewhere, true).'));
            echo $read(), "|", opcache_is_script_cached($folder."/viewPaths.php") ? "compiled" : "not compiled";
        ');

        $this->assertSame('/tickets|/tickets,/notes|compiled', $output);
    }

    public function test_changed_files_are_compiled_again_and_unchanged_files_stay_compiled(): void
    {
        $output = $this->runWithOpcache('
            file_put_contents($folder."/Plugin/service.php", "<?php return 1;");
            file_put_contents($folder."/Plugin/unchanged.php", "<?php return 1;");
            touch($folder."/Plugin/service.php", time() - 100);
            touch($folder."/Plugin/unchanged.php", time() - 100);
            include $folder."/Plugin/unchanged.php";
            echo include $folder."/Plugin/service.php";

            file_put_contents($folder."/Plugin/service.php", "<?php return 2;");
            (new Leantime\Core\Files\CompiledPhp)->forgetChangedFilesIn($folder);

            echo include $folder."/Plugin/service.php";
            echo opcache_is_script_cached($folder."/Plugin/unchanged.php") ? " kept" : " dropped";
        ');

        $this->assertSame('12 kept', $output);
    }

    public function test_files_inside_phar_archives_below_the_folder_count_too(): void
    {
        $files = new class extends CompiledPhp
        {
            /** @var array<int, string> */
            public array $forgotten = [];

            protected function compiledFiles(): array
            {
                return [
                    '/srv/app/Plugins/Notes/register.php',
                    'phar:///srv/app/Plugins/Notes/Notes.phar/Services/Notes.php',
                    '/srv/app/PluginsBackup/Notes/register.php',
                    '/srv/app/Domain/Tickets/register.php',
                ];
            }

            public function forget(string $path, bool $onlyWhenChanged = false): void
            {
                $this->forgotten[] = $path.($onlyWhenChanged ? ' when changed' : '');
            }
        };

        $files->forgetChangedFilesIn('/srv/app/Plugins');

        $this->assertSame([
            '/srv/app/Plugins/Notes/register.php when changed',
            'phar:///srv/app/Plugins/Notes/Notes.phar/Services/Notes.php when changed',
        ], $files->forgotten);
    }

    public function test_blade_writes_compiled_views_through_it(): void
    {
        $provider = new ViewsServiceProvider($this->app);
        (fn (): array => $this->viewPaths = ['global' => APP_ROOT.'/app/Views/Templates'])->call($provider);
        $this->app->forgetInstance('blade.compiler');
        $provider->registerBladeCompiler();

        $files = (fn () => $this->files)->call($this->app->make('blade.compiler'));

        $this->assertInstanceOf(CompiledPhp::class, $files);
    }
}

<?php

namespace Unit\app\Core\Sessions;

use Leantime\Core\Sessions\SessionServiceProvider;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Unit\TestCase;

/**
 * PHP 8.6 warns when Laravel 12's session handlers load (they have no create_sid()). The error handler
 * makes an exception of a warning, so /install answered 500 and nobody could set up Leantime.
 */
final class SessionServiceProviderTest extends TestCase
{
    public function test_a_warning_about_a_session_handler_does_not_stop_the_request(): void
    {
        $handler = 'SessionHandlerWithWarning'.uniqid();
        // As PHP does it: the warning comes while the class loads.
        $load = static function (string $class) use ($handler): void {
            if ($class === $handler) {
                trigger_error('missing the create_sid() method which will be required in PHP 9.0', E_USER_WARNING);
                eval('class '.$class.' {}');
            }
        };
        $throw = static function (int $level, string $message): never {
            throw new \ErrorException($message, 0, $level);
        };

        spl_autoload_register($load, true, true);
        set_error_handler($throw);

        try {
            (fn () => self::loadSessionHandler($handler))->bindTo(null, SessionServiceProvider::class)();

            $this->assertTrue(class_exists($handler, false));
            // Only for that class: everything after it is reported as before.
            $this->assertSame($throw, set_error_handler(null));
            restore_error_handler();
        } finally {
            restore_error_handler();
            spl_autoload_unregister($load);
        }
    }

    /**
     * The API uses the array driver, also where sessions are in files or in Redis. Checked in a process
     * of its own, because here the handlers may be loaded already.
     *
     * @dataProvider sessionStores
     */
    public function test_every_handler_a_request_can_use_is_loaded_with_the_session_manager(bool $useRedis, string $expected): void
    {
        $code = 'require "vendor/autoload.php"; $app = require "bootstrap/app.php";'
            .'$app->instance("config", new Illuminate\Config\Repository(["useRedis" => (bool) $argv[1]]));'
            .'(new Leantime\Core\Sessions\SessionServiceProvider($app))->register(); $app->make("session");'
            .'foreach (["Array", "File", "CacheBased"] as $handler) {'
            .'    echo class_exists("Illuminate".chr(92)."Session".chr(92).$handler."SessionHandler", false) ? $handler." " : "";'
            .'}';

        $process = new Process([(new PhpExecutableFinder)->find(false), '-r', $code, $useRedis ? '1' : '0'], APP_ROOT);
        $process->mustRun();

        $this->assertSame($expected, trim($process->getOutput()));
    }

    /** @return array<string, array{bool, string}> */
    public static function sessionStores(): array
    {
        return ['files' => [false, 'Array File'], 'Redis' => [true, 'Array CacheBased']];
    }
}

<?php

namespace Unit\app\Core\Bootstrap;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Leantime\Core\Bootstrap\HideErrorOutput;
use Leantime\Core\Console\ConsoleKernel;
use Leantime\Core\Http\HttpKernel;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Unit\TestCase;

/**
 * Before Leantime's error handler is there, PHP itself would print notices about later PHP versions
 * above the page. Then no cookie can be set, and the setup and the sign-in don't work.
 */
final class StartupNoticesTest extends TestCase
{
    public function test_starting_leantime_prints_no_notices_about_later_php_versions(): void
    {
        $code = 'error_reporting(E_ALL); require "vendor/autoload.php"; require "bootstrap/app.php";'
            .'trigger_error("for a later PHP version", E_USER_DEPRECATED); trigger_error("a real problem", E_USER_WARNING);';

        $process = new Process([(new PhpExecutableFinder)->find(false), '-d', 'display_errors=1', '-r', $code], APP_ROOT);
        $process->run();

        $this->assertStringNotContainsString('for a later PHP version', $process->getOutput());
        $this->assertStringContainsString('a real problem', $process->getOutput());
    }

    /**
     * While the error handler starts, a notice would still be printed: the output has to be off by then.
     *
     * @dataProvider kernels
     */
    public function test_errors_are_not_printed_any_more_when_the_error_handler_starts(string $kernel): void
    {
        $steps = (new \ReflectionClass($kernel))->getDefaultProperties()['bootstrappers'];

        $this->assertSame(
            array_search(HandleExceptions::class, $steps, true) - 1,
            array_search(HideErrorOutput::class, $steps, true)
        );
    }

    /** @return array<string, array{class-string}> */
    public static function kernels(): array
    {
        return ['web' => [HttpKernel::class], 'console' => [ConsoleKernel::class]];
    }

    public function test_hiding_errors_turns_phps_own_output_off(): void
    {
        $before = ini_set('display_errors', '1');
        $app = $this->createMock(Application::class);
        $app->method('environment')->willReturn(false);

        try {
            (new HideErrorOutput)->bootstrap($app);

            $this->assertSame('Off', ini_get('display_errors'));
        } finally {
            ini_set('display_errors', (string) $before);
        }
    }
}

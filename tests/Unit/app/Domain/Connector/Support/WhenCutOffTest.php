<?php

declare(strict_types=1);

namespace Tests\Unit\app\Domain\Connector\Support;

use Unit\TestCase;

final class WhenCutOffTest extends TestCase
{
    /** @dataProvider endings */
    public function test_it_cleans_up_only_when_php_was_stopped(string $code, bool $cleaned): void
    {
        $script = 'require '.var_export(dirname(__DIR__, 6).'/vendor/autoload.php', true).'; $cutOff = new Leantime\Domain\Connector\Support\WhenCutOff(function (): void { str_repeat("a", 4000000); echo "cleaned"; }); echo "started ";'.$code;

        $output = (string) shell_exec(escapeshellarg(PHP_BINARY).' -d memory_limit=32M -d display_errors=0 -d log_errors=0 -r '.escapeshellarg($script));

        $this->assertSame($cleaned ? 'started cleaned' : 'started ', $output);
    }

    public function test_it_still_cleans_up_when_reporting_the_error_needs_memory_first(): void
    {
        $root = dirname(__DIR__, 6);
        $script = 'require '.var_export($root.'/vendor/autoload.php', true).';
            class Reports extends Illuminate\Foundation\Bootstrap\HandleExceptions { public function handleException(Throwable $e) { str_repeat("a", 4000000); echo "reported "; } }
            register_shutdown_function([new Reports, "handleShutdown"]);
            new Leantime\Domain\Connector\Support\WhenCutOff(function (): void { echo "cleaned"; });
            $all = []; while (true) { $all[] = [count($all)]; }';

        $this->assertSame('reported cleaned', (string) shell_exec(escapeshellarg(PHP_BINARY).' -d memory_limit=32M -d display_errors=0 -d log_errors=0 -r '.escapeshellarg($script)));
    }

    /** @return array<string, array{string, bool}> */
    public static function endings(): array
    {
        return [
            'out of memory' => ['$all = []; while (true) { $all[] = [count($all)]; }', true],
            'as usual' => ['$cutOff->done();', false],
        ];
    }
}

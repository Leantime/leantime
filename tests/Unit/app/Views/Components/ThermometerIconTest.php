<?php

namespace Unit\app\Views\Components;

use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;
use Illuminate\View\Engines\CompilerEngine;
use Illuminate\View\Engines\EngineResolver;
use Illuminate\View\Factory;
use Illuminate\View\FileViewFinder;
use Unit\TestCase;

/**
 * x-global::kanban.thermometer-icon (the swimlane header's priority icon) is painted with the same
 * label-palette tokens as the priority chips and card edges, so all three match in every theme.
 */
final class ThermometerIconTest extends TestCase
{
    /** Renders through an isolated Blade stack (see StatTileEscapingTest for why). */
    private function render(int $priority): string
    {
        $files = new Filesystem;
        $cache = sys_get_temp_dir().'/lt-thermometer-blade-'.getmypid();
        $files->ensureDirectoryExists($cache);

        $compiler = new BladeCompiler($files, $cache);
        $compiler->anonymousComponentNamespace('global::components', 'global');

        $resolver = new EngineResolver;
        $resolver->register('blade', fn (): CompilerEngine => new CompilerEngine($compiler, $files));

        $finder = new FileViewFinder($files, [APP_ROOT.'/app/Views/Templates']);
        $finder->addNamespace('global', APP_ROOT.'/app/Views/Templates');

        $factory = new Factory($resolver, $finder, new Dispatcher);

        app()->instance(\Illuminate\Contracts\View\Factory::class, $factory);
        app()->instance('view', $factory);

        $template = $cache.'/thermometer.blade.php';
        $files->put($template, '<x-global::kanban.thermometer-icon :priority="$priority" />');

        return (string) $factory->file($template, ['priority' => $priority])->render();
    }

    public static function priorities(): array
    {
        return [
            'critical' => [1, '--dark-red'],
            'high' => [2, '--red'],
            'medium' => [3, '--yellow'],
            'low' => [4, '--green'],
            'lowest' => [5, '--dark-grey'],
        ];
    }

    /** @dataProvider priorities */
    public function test_the_fill_uses_the_priority_chip_token(int $priority, string $token): void
    {
        $html = $this->render($priority);

        $this->assertSame(2, substr_count($html, 'style="fill: var('.$token.', #'), 'tube fill and bulb both use '.$token);
        $this->assertStringNotContainsString('fill="#C73E5C"', $html);
    }
}

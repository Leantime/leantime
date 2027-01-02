<?php

namespace Unit\app\Domain\Menu\Templates;

use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;
use Illuminate\View\Engines\CompilerEngine;
use Illuminate\View\Engines\EngineResolver;
use Illuminate\View\Factory;
use Illuminate\View\FileViewFinder;
use Unit\TestCase;

/**
 * The project switcher's flat lists (Recent, Favorites, no grouping) mark only the open
 * project as active, not every row.
 */
final class NoGroupActiveProjectTest extends TestCase
{
    private string $cache;

    /** Isolated Blade stack (see StatTileEscapingTest): the app's view factory needs a database. */
    private function render(array $projects): string
    {
        $files = new Filesystem;
        $this->cache = sys_get_temp_dir().'/lt-nogroup-blade-'.getmypid();
        $files->ensureDirectoryExists($this->cache.'/stubs/partials');

        // Each row's link is not under test; a stub keeps the render free of routes and dates.
        $files->put($this->cache.'/stubs/partials/projectLink.blade.php', '{{ $project["name"] }}');

        $compiler = new BladeCompiler($files, $this->cache);

        $resolver = new EngineResolver;
        $resolver->register('blade', fn (): CompilerEngine => new CompilerEngine($compiler, $files));

        $finder = new FileViewFinder($files, []);
        $finder->addNamespace('menu', $this->cache.'/stubs');

        $factory = new Factory($resolver, $finder, new Dispatcher);
        app()->instance(\Illuminate\Contracts\View\Factory::class, $factory);
        app()->instance('view', $factory);

        return (string) $factory->file(APP_ROOT.'/app/Domain/Menu/Templates/partials/noGroup.blade.php', ['projects' => $projects])->render();
    }

    private function projects(): array
    {
        return [
            ['id' => 3, 'name' => 'Alpha', 'clientId' => 1],
            ['id' => 5, 'name' => 'Bravo', 'clientId' => 1],
            ['id' => 7, 'name' => 'Charlie', 'clientId' => 2],
        ];
    }

    /** Project names of the rows that carry the active class. */
    private function activeRows(string $html): array
    {
        preg_match_all('/<li class="projectLineItem hasSubtitle active"\s*>\s*(\w+)/', $html, $matches);

        return $matches[1];
    }

    public function test_only_the_open_project_is_active(): void
    {
        session(['currentProject' => 5]);

        $html = $this->render($this->projects());

        $this->assertSame(['Bravo'], $this->activeRows($html));
        $this->assertSame(3, substr_count($html, 'projectLineItem'));
    }

    public function test_no_row_is_active_without_an_open_project(): void
    {
        session()->forget('currentProject');

        $this->assertSame([], $this->activeRows($this->render($this->projects())));
    }
}

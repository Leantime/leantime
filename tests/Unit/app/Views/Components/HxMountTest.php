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
 * <x-global::hx>: the element that fetches a part of the page. `near` is for rows and cards a page can
 * have many of; htmx.js finds them by data-lt-load-near.
 */
final class HxMountTest extends TestCase
{
    private Factory $factory;

    private string $cache;

    /** Isolated Blade stack (see MilestoneCardTest): the app's view factory needs a database. */
    protected function setUp(): void
    {
        parent::setUp();

        $files = new Filesystem;
        $this->cache = sys_get_temp_dir().'/lt-hx-mount-blade-'.getmypid();
        $files->ensureDirectoryExists($this->cache);

        $compiler = new BladeCompiler($files, $this->cache);
        $compiler->anonymousComponentNamespace('global::components', 'global');

        $resolver = new EngineResolver;
        $resolver->register('blade', fn (): CompilerEngine => new CompilerEngine($compiler, $files));

        $finder = new FileViewFinder($files, [APP_ROOT.'/app/Views/Templates']);
        $finder->addNamespace('global', APP_ROOT.'/app/Views/Templates');

        $this->factory = new Factory($resolver, $finder, new Dispatcher);
        app()->instance(\Illuminate\Contracts\View\Factory::class, $this->factory);
        app()->instance('view', $this->factory);
    }

    public function test_without_the_new_options_it_mounts_as_before(): void
    {
        $html = $this->render('<x-global::hx endpoint="users/background" wrapperId="box" />');

        $this->assertStringStartsWith('<div', $html);
        $this->assertStringContainsString('id="box"', $html);
        $this->assertStringContainsString('hx-trigger="revealed"', $html);
        $this->assertStringContainsString('hx-swap="innerHTML"', $html);
        $this->assertStringContainsString('hx-indicator=".htmx-indicator"', $html);
        $this->assertStringContainsString('loading-text', $html);
        $this->assertStringNotContainsString('data-lt-load-near', $html);
    }

    public function test_near_loads_once_and_is_marked_for_the_script(): void
    {
        $html = $this->render('<x-global::hx near endpoint="tickets/milestones/progress?milestoneId=7&view=Progress" />');

        $this->assertStringContainsString('hx-trigger="intersect once" data-lt-load-near', $html);
        $this->assertStringContainsString('/hx/tickets/milestones/progress?milestoneId=7&amp;view=Progress"', $html);
    }

    public function test_the_slot_is_shown_instead_of_the_loading_shape(): void
    {
        $html = $this->render('<x-global::hx near endpoint="a/b"><p>almost there</p></x-global::hx>');

        $this->assertStringContainsString('<p>almost there</p>', $html);
        $this->assertStringNotContainsString('loading-text', $html);
    }

    public function test_it_can_be_an_empty_span_inside_a_line(): void
    {
        $html = $this->render('<x-global::hx tag="span" near loader="none" :indicator="false" class="comment-reactions" endpoint="a/b" />');

        $this->assertStringStartsWith('<span', $html);
        $this->assertStringEndsWith('</span>', $html);
        $this->assertStringContainsString('class="comment-reactions"', $html);
        $this->assertStringNotContainsString('hx-indicator', $html);
        $this->assertSame('', trim(strip_tags($html)));
    }

    private function render(string $template): string
    {
        $file = $this->cache.'/snippet-'.md5($template).'.blade.php';
        file_put_contents($file, $template);

        return trim((string) $this->factory->file($file)->render());
    }
}

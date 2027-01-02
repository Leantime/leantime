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
 * The stat tile as a button (as="button"), with its name first (labelFirst) and as the open one in
 * a set (selected). A tile without them keeps the markup the reports have.
 */
final class StatTileVariantsTest extends TestCase
{
    /** Isolated Blade stack (see StatTileEscapingTest): the app's view factory needs a database. */
    private function render(string $attributes): string
    {
        $files = new Filesystem;
        $cache = sys_get_temp_dir().'/lt-stattile-variants-blade-'.getmypid();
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

        $template = '<x-global::statTile value="42" unit="h" label="Hours" sub="of 60" :delta="[\'value\' => 3, \'goodWhenUp\' => true]" '.$attributes.' />';
        $file = $cache.'/snippet-'.md5($template).'.blade.php';
        $files->put($file, $template);

        return trim((string) $factory->file($file)->render());
    }

    public function test_a_tile_is_a_plain_block_with_the_value_first(): void
    {
        $html = $this->render('');

        $this->assertStringStartsWith('<div class="lt-stat">', $html);
        $this->assertStringNotContainsString('<button', $html);
        $this->assertLessThan(strpos($html, 'lt-stat-label'), strpos($html, 'lt-stat-value'));
    }

    public function test_a_button_tile_is_one_real_button_with_only_inline_parts(): void
    {
        $html = $this->render('as="button" aria-expanded="false" aria-controls="hours"');

        $this->assertMatchesRegularExpression('/^<button (?=[^>]*type="button")(?=[^>]*class="lt-stat")(?=[^>]*aria-expanded="false")(?=[^>]*aria-controls="hours")[^>]*>/', $html);
        $this->assertStringEndsWith('</button>', $html);
        $this->assertStringNotContainsString('<div', $html, 'a button may not hold block elements');
        $this->assertStringContainsString('<span class="lt-stat-value">', $html);
    }

    public function test_label_first_puts_the_name_before_the_value_once(): void
    {
        $html = $this->render('labelFirst');

        $this->assertStringContainsString('label-first', $html);
        $this->assertSame(1, substr_count($html, 'class="lt-stat-label"'));
        $this->assertLessThan(strpos($html, 'lt-stat-value'), strpos($html, 'lt-stat-label'));
    }

    public function test_the_open_tile_is_marked_and_keeps_the_callers_class(): void
    {
        $html = $this->render('as="button" :selected="true" class="mine"');

        $this->assertMatchesRegularExpression('/^<button [^>]*class="lt-stat is-selected mine"/', $html);
        $this->assertStringNotContainsString('is-selected', $this->render('as="button" :selected="false"'));
    }
}

<?php

namespace Unit\app\Views\Components;

use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;
use Illuminate\View\Engines\CompilerEngine;
use Illuminate\View\Engines\EngineResolver;
use Illuminate\View\Factory;
use Illuminate\View\FileViewFinder;
use Leantime\Core\Language;
use Unit\TestCase;

/**
 * elements.sparkline turns a list of numbers into points. Pinned here: higher numbers are drawn
 * higher (a smaller y), a missing period breaks the line instead of being skipped over, and the
 * numbers that can't make a line draw nothing.
 */
final class SparklineTest extends TestCase
{
    /** Isolated Blade stack (see StatTileEscapingTest): the app's view factory needs a database. */
    private function render(string $attributes, array $values): string
    {
        $files = new Filesystem;
        $cache = sys_get_temp_dir().'/lt-sparkline-blade-'.getmypid();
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

        $template = '<x-global::elements.sparkline :values="$values" '.$attributes.' />';
        $file = $cache.'/snippet-'.md5($template).'.blade.php';
        $files->put($file, $template);

        return trim((string) $factory->file($file, ['values' => $values])->render());
    }

    /** @return array<int, string> The points of every line drawn. */
    private function lines(string $html): array
    {
        preg_match_all('/<polyline points="([^"]*)"/', $html, $matches);

        return $matches[1];
    }

    public function test_higher_numbers_are_drawn_higher_and_the_newest_has_a_dot(): void
    {
        $html = $this->render('label="Hours"', [0, 5, 10]);

        $this->assertSame(['2,18 40,10 78,2'], $this->lines($html));
        $this->assertStringContainsString('<circle cx="78" cy="2" r="2"', $html);
        $this->assertSame(1, substr_count($html, '<circle'));
    }

    public function test_invert_draws_lower_numbers_higher(): void
    {
        $this->assertSame(['2,18 78,2'], $this->lines($this->render('label="Rank" invert', [22, 6])));
    }

    public function test_a_null_is_left_out_unless_gaps_are_shown(): void
    {
        $values = [0, 10, null, 5, null, 10, 0];

        $this->assertCount(1, $this->lines($this->render('label="Hours"', $values)));

        $html = $this->render('label="Hours" gaps', $values);
        $this->assertCount(2, $this->lines($html), 'the line breaks at each gap');
        $this->assertStringContainsString('cx="40" cy="10" r="1.5"', $html, 'a number between two gaps is a dot in its own place');
    }

    public function test_a_gap_at_the_end_leaves_the_dot_on_the_newest_number(): void
    {
        $html = $this->render('label="Hours" gaps', [0, 10, null]);

        $this->assertSame(['2,18 40,2'], $this->lines($html));
        $this->assertStringContainsString('<circle cx="40" cy="2" r="2"', $html);
    }

    public function test_a_number_that_never_changes_is_a_line_through_the_middle(): void
    {
        $this->assertSame(['2,10 40,10 78,10'], $this->lines($this->render('label="Hours"', [7, 7, 7])));
    }

    public function test_fewer_than_two_numbers_draw_nothing(): void
    {
        foreach ([[], [4], [null, 4, null], ['n/a', '']] as $values) {
            $this->assertSame('', $this->render('label="Hours"', $values));
            $this->assertSame('', $this->render('label="Hours" gaps', $values));
        }
    }

    /** The translator is replaced, so the test reads the sentence and not its key. */
    public function test_screen_readers_get_one_picture_with_its_name_and_both_ends(): void
    {
        $language = $this->createMock(Language::class);
        $language->method('__')->willReturn('%1$s: from %2$s to %3$s');
        $language->method('get')->willReturn('%1$s: from %2$s to %3$s');
        app()->instance(Language::class, $language);

        $html = $this->render(':label="\'A <i>\'"', [0.02, 7, 0.04]);

        $this->assertStringContainsString('role="img" aria-label="A &lt;i&gt;: from 0.02 to 0.04"', $html);
        $this->assertStringNotContainsString('<i>', $html);
    }
}

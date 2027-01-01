<?php

namespace Unit\app\Views\Components;

use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;
use Illuminate\View\Engines\CompilerEngine;
use Illuminate\View\Engines\EngineResolver;
use Illuminate\View\Factory;
use Illuminate\View\FileViewFinder;
use Leantime\Domain\Reports\Models\ReportPeriod;
use Unit\TestCase;

/** Small components say what they show to screen readers, once. */
final class ScreenReaderNamesTest extends TestCase
{
    /** Isolated Blade stack (see StatTileEscapingTest): the app's view factory needs a database. */
    private function render(string $template, array $data = []): string
    {
        $files = new Filesystem;
        $cache = sys_get_temp_dir().'/lt-sr-names-blade-'.getmypid();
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

        $file = $cache.'/snippet-'.md5($template).'.blade.php';
        $files->put($file, $template);

        return (string) $factory->file($file, $data)->render();
    }

    public function test_an_avatar_is_one_picture_with_the_persons_name(): void
    {
        // The board's group label carries the photo's markup.
        $html = $this->render('<x-global::kanban.user-avatar :username="$name" />', ['name' => "<div class='profileImage'><img alt='' /></div> Ana Lee"]);

        $this->assertStringContainsString('role="img" aria-label="Ana Lee"', $html);
        $this->assertStringContainsString('>AL</span>', $html);
        $this->assertStringNotContainsString('profileImage', $html);

        // The label is escaped already: the name is read as typed, the HTML tooltip keeps the escaping.
        $html = $this->render('<x-global::kanban.user-avatar :username="$name" />', ['name' => 'Ana O&#039;Neil']);
        $this->assertStringContainsString('aria-label="Ana O&#039;Neil"', $html);
        $this->assertStringContainsString('data-tippy-content="Ana O&amp;#039;Neil"', $html);
    }

    public function test_an_empty_effort_does_not_say_effort_twice(): void
    {
        foreach ([0.0, 0, '0', ''] as $effort) {
            $html = $this->render('<x-global::kanban.tshirt-icon :effort="$effort" />', ['effort' => $effort]);

            // The text, or its key where the test app has no translations loaded.
            $this->assertMatchesRegularExpression('/data-tippy-content="(No Effort|label\.no_effort)"/', $html);
        }
    }

    public function test_an_icon_with_a_visible_label_is_read_once(): void
    {
        $html = $this->render('<x-global::kanban.thermometer-icon :priority="2" :showLabel="true" />');

        $this->assertSame(1, substr_count(strip_tags($html), 'High'));
    }

    public function test_a_change_says_in_words_what_its_colour_shows(): void
    {
        $tile = fn (int $value): string => (string) preg_replace('/\s+/', ' ', strip_tags($this->render(
            '<x-global::statTile :value="5" label="Overdue" :delta="$delta" />',
            ['delta' => ['value' => $value, 'goodWhenUp' => false, 'label' => 'vs last month']],
        )));

        $this->assertMatchesRegularExpression('/\+3 \((worse|label\.change_worse), vs last month\)/', $tile(3));
        $this->assertMatchesRegularExpression('/−3 \((better|label\.change_better), vs last month\)/u', $tile(-3));
        $this->assertStringContainsString('±0 (vs last month)', $tile(0));

        // The number is in the hint too, at either end depending on the language.
        foreach (['+3 vs prior period', 'vs prior period +3'] as $hint) {
            $html = $this->render('<x-global::statTile :value="5" label="Done" :delta="$delta" />', ['delta' => ['value' => 3, 'goodWhenUp' => true, 'label' => $hint]]);
            $this->assertMatchesRegularExpression('/\((better|label\.change_better), vs prior period\)/', $html, 'the number is not read twice');
        }
    }

    public function test_the_custom_range_fields_have_labels(): void
    {
        $period = ReportPeriod::thisQuarter();
        $html = $this->render('<x-global::periodpicker url="/reports/show" :period="$period" />', ['period' => $period]);

        foreach (['from', 'to'] as $name) {
            $this->assertSame(1, preg_match('/name="'.$name.'" id="([^"]+)"/', $html, $field));
            $this->assertStringContainsString('for="'.$field[1].'"', $html);
        }
        $this->assertSame(1, substr_count($html, 'aria-current="true"'));
    }
}

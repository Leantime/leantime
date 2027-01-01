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
 * layout.title-area, forms.title-field and actions.modal-header `band`: titles are user input, so they come out
 * escaped, and nothing that doesn't ask for the new look changes.
 */
final class TitleAreaTest extends TestCase
{
    /** Isolated Blade stack (see ModalHeaderTest): the app's view factory needs a database. */
    private function render(string $template, array $data = []): string
    {
        $files = new Filesystem;
        $cache = sys_get_temp_dir().'/lt-title-area-blade-'.getmypid();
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

    public function test_a_title_field_escapes_the_title_and_passes_its_attributes_on(): void
    {
        $title = 'Plan "Q1" </textarea><script>alert(1)</script>';

        foreach (['', ' multiline'] as $multiline) {
            $html = $this->render(
                '<x-global::forms.title-field :value="$title" name="headline" aria-label="Title" required'.$multiline.' />',
                ['title' => $title]
            );

            $this->assertStringNotContainsString('<script>', $html);
            $this->assertStringContainsString('Plan &quot;Q1&quot; &lt;/textarea&gt;', $html);
            $this->assertStringContainsString('name="headline"', $html);
            $this->assertStringContainsString('aria-label="Title"', $html);
            $this->assertStringContainsString('main-title-input', $html);
            $this->assertSame($multiline !== '', str_contains($html, '<textarea'));
            // The pencil is inside the field's label, so a click on it starts writing.
            $this->assertMatchesRegularExpression('#<label class="lt-title-field">.*fa-pencil.*</label>#s', $html);
        }
    }

    public function test_a_title_area_has_two_looks_and_leaves_out_empty_rows(): void
    {
        $quiet = $this->render('<x-global::layout.title-area id="top">Title</x-global::layout.title-area>');
        $this->assertStringContainsString('lt-title-area--quiet', $quiet);
        $this->assertStringContainsString('id="top"', $quiet);
        $this->assertStringNotContainsString('lt-title-area-eyebrow', $quiet);
        $this->assertStringNotContainsString('lt-title-area-below', $quiet);

        $gradient = $this->render(
            '<x-global::layout.title-area tone="gradient"><x-slot:eyebrow>{{ $client }}</x-slot:eyebrow> Title '
            .'<x-slot:below>Status</x-slot:below> </x-global::layout.title-area>',
            ['client' => 'A & <b>B</b>']
        );
        $this->assertStringContainsString('lt-title-area--gradient', $gradient);
        $this->assertStringContainsString('A &amp; &lt;b&gt;B&lt;/b&gt;', $gradient);
        $this->assertStringContainsString('lt-title-area-below', $gradient);
    }

    public function test_a_dialog_header_only_gets_the_band_when_it_asks(): void
    {
        $slots = '<x-slot:title>To-do</x-slot:title> <x-slot:below>Status</x-slot:below> </x-global::actions.modal-header>';

        $plain = $this->render('<x-global::actions.modal-header titleId="t">'.$slots);
        $this->assertStringContainsString('<div class="lt-modal-header">', $plain);
        $this->assertStringNotContainsString('lt-title-area', $plain);
        $this->assertStringNotContainsString('lt-modal-below', $plain);

        $band = $this->render('<x-global::actions.modal-header titleId="t" band>'.$slots);
        $this->assertStringContainsString('lt-modal-header--band lt-title-area lt-title-area--quiet', $band);
        $this->assertStringContainsString('<div class="lt-modal-below">Status</div>', $band);
        $this->assertStringContainsString('lt-modal-close', $band);

        $colored = $this->render('<x-global::actions.modal-header titleId="t" band tone="gradient">'.$slots);
        $this->assertStringContainsString('lt-modal-header--band lt-title-area lt-title-area--gradient', $colored);
    }

    public function test_every_rule_in_the_stylesheet_names_a_new_class(): void
    {
        $css = (string) file_get_contents(APP_ROOT.'/public/assets/css/components/detail-view.css');
        $css = (string) preg_replace('#/\*.*?\*/#s', '', $css);
        preg_match_all('/([^{};]+)\{/', $css, $matches);

        $checked = 0;
        foreach (array_map('trim', $matches[1]) as $selectorList) {
            if ($selectorList === '' || str_starts_with($selectorList, '@')) {
                continue;
            }
            // Top-level commas only, not the ones inside :is(…) or :not(…), however deep.
            foreach (preg_split('/(\((?:[^()]|(?1))*\))(*SKIP)(*FAIL)|,/', $selectorList) as $selector) {
                $this->assertMatchesRegularExpression(
                    '/lt-title-area|lt-title-field|lt-editor-box|lt-detail-(body|side|foot|form|window|plugins)|lt-modal-header--band|lt-modal-below/',
                    $selector,
                    'Selector "'.trim($selector).'" would change something that exists already.'
                );
                $checked++;
            }
        }
        $this->assertGreaterThan(40, $checked);
    }

    /**
     * The band's text is the color picked to be readable on the scheme's main color, so the band behind it has to be
     * that color too. The minimal theme's header is nearly white or nearly black instead.
     */
    public function test_the_band_and_its_text_come_from_the_same_color_scheme(): void
    {
        $css = (string) file_get_contents(APP_ROOT.'/public/assets/css/components/detail-view.css');
        $this->assertMatchesRegularExpression('/\.lt-title-area--gradient\s*\{[^}]*color:\s*var\(--main-action-label-color, var\(--accent1-color\)\)/', $css);

        foreach (['default/css/dark.css', 'minimal/css/light.css', 'minimal/css/dark.css'] as $theme) {
            $themeCss = (string) file_get_contents(APP_ROOT.'/public/theme/'.$theme);
            $this->assertMatchesRegularExpression('/--modal-band-background:\s*var\(--header-bg-color\)/', $themeCss, $theme);
        }

        // Where the second color is too light for the label, the band is one color (sections/header).
        $header = (string) file_get_contents(APP_ROOT.'/app/Views/Templates/sections/header.blade.php');
        $this->assertMatchesRegularExpression('/@if\(\$bandIsOneColor\)\s*:root \{ --modal-band-background: var\(--header-bg-color\); \}/', $header);
        $this->assertStringContainsString('--nav-scrim', $css);
    }

    /**
     * Windows set the toolbar's position in a stylesheet that loads later, so the rule here has to be the more
     * specific one. Hidden, the toolbar keeps its room, or the page would jump each time someone starts writing.
     */
    public function test_the_editor_toolbar_stays_in_view_and_does_not_move_the_page(): void
    {
        $css = (string) file_get_contents(APP_ROOT.'/public/assets/css/components/detail-view.css');

        $this->assertMatchesRegularExpression('/\.lt-editor-box \.tiptap-wrapper \.tiptap-toolbar\s*\{[^}]*position:\s*sticky/', $css);
        $this->assertDoesNotMatchRegularExpression('/\.tiptap-toolbar\s*\{[^}]*display:\s*none/', $css);
    }

    /**
     * The line around the title and the text box is what shows where to click, so it needs 3:1 against the box and
     * the gray around it. At 60% of the text color it has that in every theme; at 35% it was 2:1.
     */
    public function test_the_line_around_the_boxes_is_easy_to_see(): void
    {
        $css = (string) file_get_contents(APP_ROOT.'/public/assets/css/components/detail-view.css');

        preg_match_all('/border: 1px solid color-mix\(in srgb, var\(--primary-font-color\) (\d+)%, transparent\)/', $css, $lines);
        $this->assertCount(2, $lines[1]);
        $this->assertGreaterThanOrEqual(60, (int) min($lines[1]));
    }
}

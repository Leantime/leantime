<?php

namespace Unit\app\Views;

use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;
use Illuminate\View\Engines\CompilerEngine;
use Illuminate\View\Engines\EngineResolver;
use Illuminate\View\Factory;
use Illuminate\View\FileViewFinder;
use Unit\TestCase;

final class ThemeHeaderTest extends TestCase
{
    public function test_light_accents_keep_the_tour_gradient_and_use_dark_text(): void
    {
        $header = $this->renderHeader(['#e8e8e8', '#b0b0b0']);

        $this->assertStringContainsString('--main-action-label-color: #1a1a1a;', $header);
        $this->assertStringContainsString('--tour-header-color: #1a1a1a;', $header);
        $this->assertStringContainsString('--accent-gradient-label-color: #1a1a1a;', $header);
        $this->assertStringNotContainsString('--tour-header-bg:', $header);
    }

    public function test_dark_accents_keep_the_tour_gradient_and_inherit_the_theme_text_color(): void
    {
        $header = $this->renderHeader(['#000000', '#757575']);

        $this->assertStringNotContainsString('--main-action-label-color:', $header);
        $this->assertStringNotContainsString('--tour-header-color:', $header);
        $this->assertStringNotContainsString('--accent-gradient-label-color:', $header);
        $this->assertStringNotContainsString('--tour-header-bg:', $header);
    }

    public function test_mixed_accents_use_the_primary_action_colors_for_the_tour_header(): void
    {
        $header = $this->renderHeader(['#d1d1d1', '#000000']);

        $this->assertStringContainsString('--tour-header-bg: var(--main-action-bg);', $header);
        $this->assertStringContainsString('--tour-header-color: var(--main-action-label-color, var(--main-action-color));', $header);
        // Neither label reads on both stops of the nav gradient, so the nav keeps white.
        $this->assertStringNotContainsString('--accent-gradient-label-color:', $header);
    }

    public function test_gradient_label_checks_the_blend_between_the_stops(): void
    {
        // Both stops read with dark text, but the green-to-magenta blend passes through a dark purple.
        $header = $this->renderHeader(['#00cc00', '#ff00ff']);

        $this->assertStringNotContainsString('--accent-gradient-label-color:', $header);
    }

    /** The word list's address follows its content, not the Leantime version (see Api\Services\I18n). */
    public function test_the_word_list_is_asked_for_with_the_version_of_its_content(): void
    {
        $this->assertStringContainsString('/api/i18n?v=version-of-the-words"', $this->renderHeader(['#004666', '#006655']));
    }

    /** Render the header with an isolated Blade factory so the theme test needs no database. */
    public function test_the_fonts_are_asked_for_before_the_styles(): void
    {
        $header = $this->renderHeader(['#004666', '#006655']);

        $font = strpos($header, '<link rel="preload" as="font" crossorigin href="https://example.org/dist/fonts/text.woff2?a1"/>');
        $this->assertIsInt($font);
        $this->assertLessThan(strpos($header, 'rel="stylesheet"'), $font);
    }

    private function renderHeader(array $accents): string
    {
        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }

        $files = new Filesystem;
        $cache = sys_get_temp_dir().'/lt-theme-header-blade-'.getmypid();
        $files->ensureDirectoryExists($cache);

        $templates = APP_ROOT.'/app/Views/Templates';
        $compiler = new BladeCompiler($files, $cache);
        $resolver = new EngineResolver;
        $resolver->register('blade', fn (): CompilerEngine => new CompilerEngine($compiler, $files));
        $finder = new FileViewFinder($files, [$templates]);
        $finder->addNamespace('global', $templates);

        $factory = new Factory($resolver, $finder, new Dispatcher);

        return $factory->make('global::sections.header', [
            'sitename' => 'Leantime',
            'pageTitle' => 'My Work · Leantime',
            'primaryColor' => $accents[0],
            'themeColorMode' => 'dark',
            'theme' => 'minimal',
            'version' => 'test',
            'softReload' => false,
            'themeScripts' => [],
            'themeStyles' => [],
            'themeFont' => 'Roboto',
            'fontFiles' => ['https://example.org/dist/fonts/text.woff2?a1'],
            'i18nVersion' => 'version-of-the-words',
            'accents' => $accents,
            'tpl' => new class
            {
                public function needsComponent(string $component): bool
                {
                    return false;
                }

                public function dispatchTplFilter(string $hookName, mixed $payload, array $available_params = []): mixed
                {
                    return $payload;
                }
            },
        ])->render();
    }
}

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

class ThemeHeaderTest extends TestCase
{
    public function test_light_accents_keep_the_tour_gradient_and_use_dark_text(): void
    {
        $header = $this->renderHeader(['#e8e8e8', '#b0b0b0']);

        $this->assertStringContainsString('--main-action-label-color: #1a1a1a;', $header);
        $this->assertStringContainsString('--tour-header-color: #1a1a1a;', $header);
        $this->assertStringNotContainsString('--tour-header-bg:', $header);
    }

    public function test_dark_accents_keep_the_tour_gradient_and_inherit_the_theme_text_color(): void
    {
        $header = $this->renderHeader(['#000000', '#757575']);

        $this->assertStringNotContainsString('--main-action-label-color:', $header);
        $this->assertStringNotContainsString('--tour-header-color:', $header);
        $this->assertStringNotContainsString('--tour-header-bg:', $header);
    }

    public function test_mixed_accents_use_the_primary_action_colors_for_the_tour_header(): void
    {
        $header = $this->renderHeader(['#d1d1d1', '#000000']);

        $this->assertStringContainsString('--tour-header-bg: var(--main-action-bg);', $header);
        $this->assertStringContainsString('--tour-header-color: var(--main-action-label-color, var(--main-action-color));', $header);
    }

    public function test_light_mode_darkens_pale_accents_for_text(): void
    {
        $header = $this->renderHeader(['#F7D774', '#7fdbff'], 'light');

        // Same hue, darker, until it reads on the greyest light surface (4.5:1 on #e6e6e6).
        $this->assertStringContainsString(':root:not([data-theme="dark"]) { --accent1-text: #7e6107; }', $header);
        $this->assertStringContainsString(':root:not([data-theme="dark"]) { --accent2-text: #006e98; }', $header);
    }

    public function test_light_mode_keeps_readable_accents_as_text(): void
    {
        $header = $this->renderHeader(['#004666', '#d1d1d1'], 'light');

        $this->assertStringContainsString('--accent1-text: #004666;', $header);
        $this->assertStringContainsString('--accent2-text: #666666;', $header);
    }

    public function test_accent_text_colors_only_apply_in_light_mode(): void
    {
        // Dark pages carry data-theme="dark", so dark.css keeps its own lighter text versions, also
        // after a live preview switches the mode.
        $header = $this->renderHeader(['#f7d774', '#7fdbff']);

        $this->assertStringNotContainsString(':root { --accent1-text', $header);
        $this->assertStringContainsString(':root:not([data-theme="dark"]) { --accent1-text: #7e6107; }', $header);
    }

    /** Render the header with an isolated Blade factory so the theme test needs no database. */
    private function renderHeader(array $accents, string $colorMode = 'dark'): string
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
        $resolver->register('blade', fn () => new CompilerEngine($compiler, $files));
        $finder = new FileViewFinder($files, [$templates]);
        $finder->addNamespace('global', $templates);

        $factory = new Factory($resolver, $finder, new Dispatcher);

        return $factory->make('global::sections.header', [
            'sitename' => 'Leantime',
            'primaryColor' => $accents[0],
            'themeColorMode' => $colorMode,
            'theme' => 'minimal',
            'version' => 'test',
            'softReload' => false,
            'themeScripts' => [],
            'themeStyles' => [],
            'themeFont' => 'Roboto',
            'accents' => $accents,
            'tpl' => new class
            {
                public function needsComponent(string $component): bool
                {
                    return false;
                }
            },
        ])->render();
    }
}

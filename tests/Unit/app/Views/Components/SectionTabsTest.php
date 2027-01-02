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
 * navigation.section-tabs keeps the ul > li > a[href=#id] + div#id markup that plugins print into
 * (CustomFields → To-Do dialog, AdvancedAuth → Company settings, PgmPro/StrategyPro → project tabs).
 * core/sectionTabs.js reads exactly this shape, so the markup is the contract.
 */
final class SectionTabsTest extends TestCase
{
    /** Isolated Blade stack (see StatTileEscapingTest): the app's view factory needs a database. */
    private function render(string $template, array $data = []): string
    {
        $files = new Filesystem;
        $cache = sys_get_temp_dir().'/lt-section-tabs-blade-'.getmypid();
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

    public function test_tabs_link_to_their_panels_and_plugin_markup_sits_beside_them(): void
    {
        $html = $this->render(
            '<x-global::navigation.section-tabs class="ticketTabs" :label="$label" remember="query:tab">'
            .'<x-slot:tabs>'
            .'<x-global::navigation.section-tabs.tab for="files" icon="fa-file" id="filesTab">Files (2)</x-global::navigation.section-tabs.tab>'
            .'<li><a href="#custom-fields">Custom fields</a></li>'
            .'</x-slot:tabs>'
            .'<div id="files">files</div><div id="custom-fields">fields</div>'
            .'</x-global::navigation.section-tabs>',
            ['label' => 'To-Do <b>'],
        );

        $this->assertStringContainsString('class="tabbedwidget lt-section-tabs ticketTabs"', $html);
        $this->assertStringContainsString('data-lt-section-tabs', $html);
        $this->assertStringContainsString('data-tabs-remember="query:tab"', $html);
        $this->assertStringContainsString('<ul class="lt-section-tabs-nav" aria-label="To-Do &lt;b&gt;">', $html);
        $this->assertStringContainsString('<li><a href="#files" id="filesTab"><span class="fa fa-file" aria-hidden="true"></span> Files (2)</a></li>', $html);
        $this->assertStringContainsString('<li><a href="#custom-fields">Custom fields</a></li>', $html);
        $this->assertMatchesRegularExpression('/<\/ul>\s*<div id="files">files<\/div><div id="custom-fields">fields<\/div>\s*<script>/', $html);
    }

    public function test_the_box_sets_itself_up_right_after_its_panels(): void
    {
        $html = $this->render(
            '<x-global::navigation.section-tabs label="Profile" remember="hash">'
            .'<x-slot:tabs><x-global::navigation.section-tabs.tab for="security">Security</x-global::navigation.section-tabs.tab></x-slot:tabs>'
            .'<div id="security">panel</div>'
            .'</x-global::navigation.section-tabs>',
        );

        // Waiting for the page's ready event shows the wrong section first and moves the page.
        $this->assertMatchesRegularExpression('/panel<\/div>\s*<script>\s*window\.leantime\?\.sectionTabs\?\.init\(.*?\);\s*<\/script>\s*<\/div>\s*$/s', $html);
    }

    public function test_without_remember_or_icon_nothing_extra_renders(): void
    {
        $html = $this->render(
            '<x-global::navigation.section-tabs label="Projects">'
            .'<x-slot:tabs><x-global::navigation.section-tabs.tab for="myProjects">Mine</x-global::navigation.section-tabs.tab></x-slot:tabs>'
            .'<div id="myProjects"></div>'
            .'</x-global::navigation.section-tabs>',
        );

        $this->assertStringNotContainsString('data-tabs-remember', $html);
        $this->assertStringContainsString('<li><a href="#myProjects">Mine</a></li>', $html);
        $this->assertStringNotContainsString('lt-section-tabs-actions', $html);
    }

    public function test_actions_render_before_the_tab_list_so_panels_stay_after_it(): void
    {
        $html = $this->render(
            '<x-global::navigation.section-tabs label="Project">'
            .'<x-slot:actions><a href="/copy" class="btn">Copy</a></x-slot:actions>'
            .'<x-slot:tabs><x-global::navigation.section-tabs.tab for="details">Details</x-global::navigation.section-tabs.tab></x-slot:tabs>'
            .'<div id="details">details</div>'
            .'</x-global::navigation.section-tabs>',
        );

        $this->assertMatchesRegularExpression(
            '/<div class="lt-section-tabs-actions"><a href="\/copy" class="btn">Copy<\/a><\/div>\s*<ul class="lt-section-tabs-nav"/',
            $html,
        );
        $this->assertMatchesRegularExpression('/<\/ul>\s*<div id="details">details<\/div>/', $html);
    }
}

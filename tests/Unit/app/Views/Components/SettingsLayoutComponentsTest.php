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
 * The settings layout building blocks, each with its opt-in prop: section tabs layout="menu", ListItem
 * lead="tile" / current / edge="status", ButtonGroup with a name (radios), settings.section and settings.row.
 * SettingsLayoutInertTest covers the other side: without these props nothing changes.
 */
final class SettingsLayoutComponentsTest extends TestCase
{
    /** Isolated Blade stack (see SectionTabsTest): the app's view factory needs a database. */
    private function render(string $template, array $data = []): string
    {
        $files = new Filesystem;
        $cache = sys_get_temp_dir().'/lt-settings-components-blade-'.getmypid();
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

    public function test_section_tabs_menu_layout_keeps_the_list_and_panels_plugins_print_into(): void
    {
        $html = $this->render(
            '<x-global::navigation.section-tabs class="projectTabs" label="Project" remember="hash" layout="menu">'
            .'<x-slot:tabs>'
            .'<x-global::navigation.section-tabs.tab for="details" icon="fa-leaf">Details</x-global::navigation.section-tabs.tab>'
            ."<li><a href='#aisettings'><span class='fa fa-robot'></span> AI Settings</a></li>"
            .'</x-slot:tabs>'
            .'<div id="details">details</div><div id="aisettings">ai</div>'
            .'</x-global::navigation.section-tabs>',
        );

        $this->assertStringContainsString('class="tabbedwidget lt-section-tabs lt-section-tabs--menu lt-content lt-content--collapsible projectTabs"', $html);
        $this->assertStringContainsString('data-tabs-remember="hash"', $html);
        // The list and the panels stay direct children of the box: core/sectionTabs.js and plugins rely on it.
        $this->assertMatchesRegularExpression('/data-tabs-remember="hash" >\s*<ul class="lt-section-tabs-nav lt-content-side lt-content-side--left" id="[\w-]+" aria-label="Project">/', $html);
        $this->assertStringContainsString('<li><a href="#details"><span class="fa fa-leaf" aria-hidden="true"></span> Details</a></li>', $html);
        $this->assertStringContainsString("<li><a href='#aisettings'>", $html);
        $this->assertMatchesRegularExpression('/<div id="details">details<\/div><div id="aisettings">ai<\/div>\s*<script>/', $html);
    }

    public function test_the_menu_has_the_hide_button_of_the_content_box(): void
    {
        $html = $this->render(
            '<x-global::navigation.section-tabs label="Project" layout="menu">'
            .'<x-slot:tabs><x-global::navigation.section-tabs.tab for="team">Team</x-global::navigation.section-tabs.tab></x-slot:tabs>'
            .'<div id="team"></div>'
            .'</x-global::navigation.section-tabs>',
        );

        // core/contentBox.js finds the button and the side through these, and saves under data-lt-content.
        $this->assertStringContainsString('data-lt-content="settings-menu"', $html);
        $this->assertSame(1, preg_match('/<ul [^>]*id="([\w-]+)"/', $html, $list));
        $this->assertMatchesRegularExpression('/lt-content-edge--left">\s*<button type="button" class="lt-content-toggle" data-lt-side="left"\s+aria-controls="'.$list[1].'" aria-expanded="true"/', $html);
    }

    public function test_section_tabs_ignore_an_unknown_layout(): void
    {
        $html = $this->render(
            '<x-global::navigation.section-tabs label="Projects" layout="sidebar">'
            .'<x-slot:tabs><x-global::navigation.section-tabs.tab for="mine">Mine</x-global::navigation.section-tabs.tab></x-slot:tabs>'
            .'<div id="mine"></div>'
            .'</x-global::navigation.section-tabs>',
        );

        $this->assertStringContainsString('class="tabbedwidget lt-section-tabs"', $html);
        $this->assertStringNotContainsString('--menu', $html);
        $this->assertStringNotContainsString('layout=', $html);
    }

    public function test_list_item_tile_puts_the_icon_in_a_tile_and_keeps_rows_lined_up_without_one(): void
    {
        $html = $this->render(
            '<x-global::elements.list-item lead="tile" icon="fa fa-puzzle-piece" tone="accent" title="Modules" />'
            .'<x-global::elements.list-item lead="tile" title="No icon" />',
        );

        $this->assertStringContainsString('<li class="lt-list-item lt-list-item--tile">', $html);
        $this->assertStringContainsString('<div class="lt-list-item-lead lt-list-item-tile lt-list-item-icon--accent"><i class="fa fa-puzzle-piece" aria-hidden="true"></i></div>', $html);
        $this->assertStringContainsString('<div class="lt-list-item-lead lt-list-item-tile lt-list-item-icon--default" aria-hidden="true"></div>', $html);
    }

    public function test_list_item_current_marks_the_row_and_its_link(): void
    {
        $html = $this->render('<x-global::elements.list-item current title="Team" href="#team" linkClass="tabLink" />');

        $this->assertStringContainsString('class="lt-list-item lt-list-item--current"', $html);
        $this->assertMatchesRegularExpression('/<a href="#team"\s+class="tabLink"\s+aria-current="page">Team<\/a>/', $html);

        $this->assertSame(1, substr_count($html, 'aria-current'));

        $plain = $this->render('<x-global::elements.list-item current title="Team" />');
        $this->assertStringContainsString('<li aria-current="true" class="lt-list-item lt-list-item--current">', $plain);
    }

    public function test_list_item_status_edge_uses_the_board_column_colours(): void
    {
        $html = $this->render(
            '<x-global::elements.list-item edge="status" statusClass="label-info" title="In progress" />'
            .'<x-global::elements.list-item edge="status" title="No colour" />'
            .'<x-global::elements.list-item edge="status" statusClass="&quot;&gt;x" title="Escaped" />',
        );

        $this->assertStringContainsString('<li class="lt-list-item lt-list-item--edge"><span class="lt-list-item-edge title-border-label-info" aria-hidden="true"></span>', $html);
        $this->assertStringContainsString('<span class="lt-list-item-edge" aria-hidden="true"></span>', $html);
        $this->assertStringNotContainsString('title-border-">x', $html);
    }

    public function test_button_group_with_a_name_is_a_radio_group_that_posts(): void
    {
        $html = $this->render(
            "<x-global::forms.button-group name=\"labelType-3\" label=\"Counts as\">\n"
            ."<x-global::forms.button-group.option value=\"NEW\" id=\"countsNew\">New</x-global::forms.button-group.option>\n"
            ."<x-global::forms.button-group.option value=\"DONE\" checked id=\"countsDone\">Done</x-global::forms.button-group.option>\n"
            ."<x-global::forms.button-group.option value=\"NONE\" disabled>Don't report</x-global::forms.button-group.option>\n"
            .'</x-global::forms.button-group>',
        );

        $this->assertStringContainsString('role="radiogroup"', $html);
        $this->assertStringContainsString('aria-label="Counts as"', $html);
        $this->assertStringContainsString('class="lt-btn-group lt-btn-group--segmented lt-btn-group--radio"', $html);
        $this->assertMatchesRegularExpression('/<label for="countsNew" class="btn"><input type="radio" id="countsNew"\s+name="labelType-3"\s+value="NEW"\s+class="lt-btn-group-radio sr-only" \/>New<\/label>/', $html);
        $this->assertMatchesRegularExpression('/id="countsDone"\s+name="labelType-3"\s+value="DONE" checked/', $html);
        $this->assertMatchesRegularExpression('/value="NONE"\s+disabled/', $html);
        $this->assertSame(3, substr_count($html, 'name="labelType-3"'));
        $this->assertStringNotContainsString('aria-pressed', $html);
    }

    public function test_settings_section_is_a_card_with_a_section_header_rows_and_a_footer(): void
    {
        $html = $this->render(
            "<x-global::settings.section title=\"Board columns\" icon=\"fa fa-table-columns\" description=\"What each column means.\" :count=\"6\" id=\"columns\">\n"
            ."<x-global::settings.row title=\"Show on board\" for=\"showDone\" help=\"Hide it to keep the board short.\"><input type=\"checkbox\" id=\"showDone\" class=\"toggle\" aria-describedby=\"showDone-help\" /></x-global::settings.row>\n"
            ."<x-slot:footer><button type=\"submit\">Save</button></x-slot:footer>\n"
            .'</x-global::settings.section>',
        );

        $this->assertStringContainsString('<div class="lt-card lt-settings-section" id="columns">', $html);
        $this->assertMatchesRegularExpression('/<h3 class="lt-section-hd-title">\s*<i class="fa fa-table-columns" aria-hidden="true"><\/i>\s*Board columns\s*<\/h3>/', $html);
        $this->assertStringContainsString('<p class="lt-section-hd-desc">What each column means.</p>', $html);
        $this->assertMatchesRegularExpression('/<span\s+class="lt-badge lt-badge--default lt-badge--count">\s*6\s*<\/span>/', $html);
        $this->assertStringContainsString('<ul class="lt-list lt-settings-section-list">', $html);
        $this->assertStringContainsString('<div class="lt-card-ft"><button type="submit">Save</button></div>', $html);
    }

    public function test_settings_section_without_a_list_or_footer(): void
    {
        $html = $this->render('<x-global::settings.section title="About" :list="false"><p>Editor</p></x-global::settings.section>');

        $this->assertStringNotContainsString('lt-settings-section-list', $html);
        $this->assertStringNotContainsString('lt-card-ft', $html);
        $this->assertStringNotContainsString('lt-section-hd-actions', $html);
        $this->assertStringContainsString('<p>Editor</p>', $html);
    }

    public function test_settings_row_labels_its_control_and_links_the_help_line(): void
    {
        $html = $this->render(
            '<x-global::settings.row title="Slack &amp; more" for="slackUrl" help="Paste the webhook link." icon="fa-brands fa-slack" tone="info">'
            .'<input type="text" id="slackUrl" name="slackWebhookURL" aria-describedby="slackUrl-help" />'
            .'</x-global::settings.row>',
        );

        $this->assertStringContainsString('class="lt-list-item lt-list-item--tile lt-settings-row"', $html);
        $this->assertStringContainsString('<div class="lt-list-item-lead lt-list-item-tile lt-list-item-icon--info"><i class="fa-brands fa-slack" aria-hidden="true"></i></div>', $html);
        $this->assertStringContainsString('<label for="slackUrl">Slack &amp;amp; more</label>', $html);
        $this->assertMatchesRegularExpression('/<span\s+id="slackUrl-help"\s*>Paste the webhook link.<\/span>/', $html);
        $this->assertStringContainsString('<div class="lt-list-item-trail"><input type="text" id="slackUrl" name="slackWebhookURL" aria-describedby="slackUrl-help" /></div>', $html);
    }

    public function test_settings_row_status_edge_stack_and_no_control(): void
    {
        $html = $this->render(
            '<x-global::settings.row title="Done" statusClass="label-success" stack><textarea id="d"></textarea></x-global::settings.row>'
            .'<x-global::settings.row title="Read only" />',
        );

        $this->assertStringContainsString('class="lt-list-item lt-list-item--edge lt-settings-row lt-settings-row--stack"><span class="lt-list-item-edge title-border-label-success" aria-hidden="true"></span>', $html);
        $this->assertStringNotContainsString('<label', $html);
        $this->assertSame(1, substr_count($html, 'lt-list-item-trail'));
        $this->assertStringNotContainsString('lt-list-item-tile', $html);
    }

    public function test_review_fixture_renders_every_piece(): void
    {
        $html = $this->render((string) file_get_contents(__DIR__.'/fixtures/settings-layout-preview.blade.php'));

        foreach (['lt-section-tabs--menu', 'lt-list-item--tile', 'lt-list-item--current', 'lt-list-item--edge', 'lt-btn-group--radio', 'lt-settings-section', 'lt-settings-row--stack'] as $piece) {
            $this->assertStringContainsString($piece, $html, $piece);
        }
    }
}

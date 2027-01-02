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
 * elements.accordion replaced the hand-written accordionTitle / simpleAccordionContainer blocks;
 * the to-do group views wrap it in tickets::group-section. Pins the title colour (which lands in a
 * style attribute, so only plain colour values may pass), the subtitle, and the group rules: the
 * ungrouped "all" group has no section, others remember their state per group-by field.
 */
final class AccordionTest extends TestCase
{
    /** Isolated Blade stack (see StatTileEscapingTest): the app's view factory needs a database. */
    private function render(string $template, array $data = []): string
    {
        $files = new Filesystem;
        $cache = sys_get_temp_dir().'/lt-accordion-blade-'.getmypid();
        $files->ensureDirectoryExists($cache);

        $compiler = new BladeCompiler($files, $cache);
        $compiler->anonymousComponentNamespace('global::components', 'global');
        $compiler->anonymousComponentNamespace('tickets::components', 'tickets');

        $resolver = new EngineResolver;
        $resolver->register('blade', fn (): CompilerEngine => new CompilerEngine($compiler, $files));

        $finder = new FileViewFinder($files, [APP_ROOT.'/app/Views/Templates']);
        $finder->addNamespace('global', APP_ROOT.'/app/Views/Templates');
        $finder->addNamespace('tickets', APP_ROOT.'/app/Domain/Tickets/Templates');

        $factory = new Factory($resolver, $finder, new Dispatcher);
        app()->instance(\Illuminate\Contracts\View\Factory::class, $factory);
        app()->instance('view', $factory);

        $file = $cache.'/snippet-'.md5($template).'.blade.php';
        $files->put($file, $template);

        return (string) $factory->file($file, $data)->render();
    }

    public function test_a_hex_or_variable_colour_tints_the_title(): void
    {
        $html = $this->render('<x-global::elements.accordion title="Launch" color="#1b75bb">Body</x-global::elements.accordion>');
        $this->assertStringContainsString('style="--lt-accordion-title-color: #1b75bb"', $html);

        $html = $this->render('<x-global::elements.accordion title="Done" color="var(--green)">Body</x-global::elements.accordion>');
        $this->assertStringContainsString('--lt-accordion-title-color: var(--green)', $html);
    }

    public function test_a_colour_that_could_add_css_declarations_is_dropped(): void
    {
        $html = $this->render('<x-global::elements.accordion title="Launch" :color="$color">Body</x-global::elements.accordion>', [
            'color' => 'red; background: url(https://example.com/x)',
        ]);

        $this->assertStringNotContainsString('--lt-accordion-title-color', $html);
        $this->assertStringNotContainsString('example.com', $html);
    }

    public function test_the_small_size_adds_its_class_and_the_default_does_not(): void
    {
        $small = $this->render('<x-global::elements.accordion title="Quick wins" size="sm" :count="2">Rows</x-global::elements.accordion>');
        // Both classes on the wrapper, in any order, as whole class names.
        $this->assertTrue($this->wrapperHasClasses($small, ['lt-accordion', 'lt-accordion--sm']));
        $this->assertStringContainsString('Quick wins', $small);

        $default = $this->render('<x-global::elements.accordion title="Section">Body</x-global::elements.accordion>');
        $this->assertStringNotContainsString('lt-accordion--sm', $default);

        $unknown = $this->render('<x-global::elements.accordion title="Section" size="xl">Body</x-global::elements.accordion>');
        $this->assertStringNotContainsString('lt-accordion--sm', $unknown, 'an unknown size is the default');
        $this->assertTrue($this->wrapperHasClasses($unknown, ['lt-accordion']));
    }

    /**
     * Every look the component had before `row`, against the HTML the component rendered on master
     * then (fixtures/accordion/<name>.html). None of them may change, not even in whitespace.
     *
     * @return array<string, array{0: string}>
     */
    public static function variantsWithoutRow(): array
    {
        $tag = 'x-global::elements.accordion';
        $actions = '<x-slot:actions><button type="button" class="btn">Edit</button></x-slot:actions> ';

        return [
            'default' => ["<$tag title=\"Launch\">Body</$tag>"],
            'open' => ["<$tag title=\"Launch\" open>Body</$tag>"],
            'icon' => ["<$tag title=\"Launch\" icon=\"fa fa-flag\">Body</$tag>"],
            'subtitle' => ["<$tag title=\"Launch\" subtitle=\"Start: Oct 1\">Body</$tag>"],
            'color' => ["<$tag title=\"Launch\" color=\"#1b75bb\">Body</$tag>"],
            'count' => ["<$tag title=\"Launch\" :count=\"4\">Body</$tag>"],
            'id' => ["<$tag title=\"Launch\" id=\"hub-0.5\" open>Body</$tag>"],
            'card' => ["<$tag title=\"Launch\" card>Body</$tag>"],
            'on-page' => ["<$tag title=\"Launch\" onPage>Body</$tag>"],
            'small' => ["<$tag title=\"Launch\" size=\"sm\">Body</$tag>"],
            'actions' => ["<$tag title=\"Launch\">{$actions}Body</$tag>"],
            'title-slot' => ["<$tag><x-slot:title><b>Launch</b></x-slot:title> Body</$tag>"],
            'attributes' => ["<$tag title=\"Launch\" class=\"todo-group\" data-id=\"3\">Body</$tag>"],
            'everything' => ["<$tag title=\"Launch\" icon=\"fa fa-flag\" subtitle=\"Start: Oct 1\" color=\"var(--green)\" :count=\"0\" id=\"hub\" card onPage size=\"sm\" class=\"x\">{$actions}Body</$tag>"],
        ];
    }

    /** @dataProvider variantsWithoutRow */
    public function test_without_row_the_html_is_the_same_as_before(string $template): void
    {
        $html = $this->render($template);
        $file = __DIR__.'/fixtures/accordion/'.$this->dataName().'.html';

        $this->assertStringEqualsFile($file, $html);
        $this->assertSame($html, $this->render(preg_replace('/^<x-global::elements\.accordion/', '$0 :row="false"', $template)));
    }

    public function test_row_adds_only_its_class(): void
    {
        foreach (self::variantsWithoutRow() as $name => [$template]) {
            $row = $this->render(preg_replace('/^<x-global::elements\.accordion/', '$0 row', $template));

            $this->assertTrue($this->wrapperHasClasses($row, ['lt-accordion', 'lt-accordion--row']), $name);
            // The rest, including the <summary>, the hidden chevron and the actions outside it, is
            // what keyboards and screen readers get, so it stays the same markup.
            $this->assertSame($this->render($template), str_replace(' lt-accordion--row', '', $row), $name);
        }
    }

    public function test_the_icon_square_adds_only_its_class(): void
    {
        $row = '<x-global::elements.accordion row size="sm" title="Slack" icon="fa fa-hashtag">Body</x-global::elements.accordion>';
        $tile = $this->render(str_replace(' row ', ' row lead="tile" ', $row));

        $this->assertTrue($this->wrapperHasClasses($tile, ['lt-accordion--row', 'lt-accordion--tile']));
        $this->assertSame($this->render($row), str_replace(' lt-accordion--tile', '', $tile));
    }

    public function test_the_subtitle_renders_escaped_under_the_title(): void
    {
        $html = $this->render('<x-global::elements.accordion title="Launch" :subtitle="$subtitle">Body</x-global::elements.accordion>', [
            'subtitle' => 'Start: Oct 1 • <b>End</b>',
        ]);

        $this->assertStringContainsString('<span class="lt-accordion-heading">', $html);
        $this->assertStringContainsString('<span class="lt-accordion-subtitle">Start: Oct 1 • &lt;b&gt;End&lt;/b&gt;</span>', $html);
    }

    public function test_the_ungrouped_all_group_renders_its_content_without_a_section(): void
    {
        $html = $this->render('<x-tickets::group-section :group="$group" groupBy="">ROWS</x-tickets::group-section>', [
            'group' => ['label' => 'all', 'id' => 'all', 'class' => '', 'color' => '', 'items' => []],
        ]);

        $this->assertStringContainsString('ROWS', $html);
        $this->assertStringNotContainsString('lt-accordion', $html);
    }

    public function test_a_group_is_a_section_remembered_per_group_by_field(): void
    {
        $html = $this->render('<x-tickets::group-section :group="$group" groupBy="status">ROWS</x-tickets::group-section>', [
            'group' => ['label' => 'In <b>Progress</b>', 'id' => '3', 'class' => 'label-warning', 'color' => '', 'items' => [1, 2]],
        ]);

        $this->assertStringContainsString('data-lt-accordion="tickets-status-3"', $html);
        // The service escapes user text in labels; markup it builds (icons, avatars) stays.
        $this->assertStringContainsString('In <b>Progress</b>', $html);
        $this->assertStringContainsString('<span class="lt-badge lt-badge--count">2</span>', $html);
        // The title is a word on the page: the readable text version of the status colour.
        $this->assertStringContainsString('--lt-accordion-title-color: var(--color-text-yellow)', $html);
        $this->assertStringContainsString('ROWS', $html);
    }

    public function test_the_state_is_keyed_by_the_grouped_value_not_the_sort_id(): void
    {
        // Milestone groups get a sort id from the name ("a_release_a"); two similar names would
        // share it, so the saved state goes by the milestone's own id.
        $html = $this->render('<x-tickets::group-section :group="$group" groupBy="milestoneid">ROWS</x-tickets::group-section>', [
            'group' => ['label' => 'Release A', 'id' => 'a_release_a', 'value' => '42', 'class' => '', 'color' => '#1b75bb', 'items' => [1]],
        ]);

        $this->assertStringContainsString('data-lt-accordion="tickets-milestoneid-42"', $html);
        $this->assertStringNotContainsString('a_release_a', $html);
    }

    public function test_effort_groups_zero_and_a_half_keep_separate_state(): void
    {
        // "0.5" and "0" must stay different states (the id escapes the dot: "0~2e5").
        $db = new \Illuminate\Database\SQLiteConnection(new \PDO('sqlite::memory:'));
        $db->getSchemaBuilder()->create('zp_settings', function ($table): void {
            $table->string('key', 175)->primary();
            $table->text('value')->nullable();
        });
        session(['userdata.id' => 7]);
        $state = new \Leantime\Core\UI\UiState($db);
        $state->set('accordion_content-tickets-storypoints-0~2e5', 'closed');
        app()->instance(\Leantime\Core\UI\UiState::class, $state);

        $half = $this->render('<x-tickets::group-section :group="$group" groupBy="storypoints">ROWS</x-tickets::group-section>', [
            'group' => ['label' => '0.5', 'id' => '0.5', 'value' => '0.5', 'class' => '', 'color' => '', 'items' => [1]],
        ]);
        $zero = $this->render('<x-tickets::group-section :group="$group" groupBy="storypoints">ROWS</x-tickets::group-section>', [
            'group' => ['label' => '0', 'id' => '0', 'value' => '0', 'class' => '', 'color' => '', 'items' => [1]],
        ]);

        $this->assertStringContainsString('data-lt-accordion="tickets-storypoints-0~2e5" data-lt-open="closed"', $half);
        $this->assertStringContainsString('data-lt-accordion="tickets-storypoints-0" data-lt-open="open"', $zero);
    }

    public function test_an_id_without_special_characters_is_kept_as_is(): void
    {
        $html = $this->render('<x-global::elements.accordion id="myProjectsHub-favorites" title="Favorites">Body</x-global::elements.accordion>');

        $this->assertStringContainsString('data-lt-accordion="myProjectsHub-favorites"', $html);
    }

    public function test_a_priority_group_keeps_its_priority_colour(): void
    {
        $html = $this->render('<x-tickets::group-section :group="$group" groupBy="priority">ROWS</x-tickets::group-section>', [
            'group' => ['label' => 'Medium', 'id' => '3', 'class' => 'priority-text-3', 'color' => '', 'items' => [1]],
        ]);

        $this->assertStringContainsString('data-lt-accordion="tickets-priority-3"', $html);
        $this->assertStringContainsString('--lt-accordion-title-color: var(--color-text-yellow)', $html);
    }

    public function test_a_milestone_colour_wins_over_the_status_colour(): void
    {
        $html = $this->render('<x-tickets::group-section :group="$group" groupBy="milestoneid">ROWS</x-tickets::group-section>', [
            'group' => ['label' => 'Launch', 'id' => '12', 'class' => 'label-info', 'color' => '#ff8800', 'items' => [1]],
        ]);

        $this->assertStringContainsString('--lt-accordion-title-color: #ff8800', $html);
        $this->assertStringNotContainsString('var(--color-text-dark-blue)', $html);
    }

    /**
     * Whether the first element's class attribute holds every given class as a whole name.
     *
     * @param  list<string>  $classes
     */
    private function wrapperHasClasses(string $html, array $classes): bool
    {
        if (preg_match('/class="([^"]*)"/', $html, $m) !== 1) {
            return false;
        }
        $present = preg_split('/\s+/', trim($m[1])) ?: [];

        return array_diff($classes, $present) === [];
    }
}

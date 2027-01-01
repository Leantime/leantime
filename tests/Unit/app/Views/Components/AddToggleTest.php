<?php

namespace Unit\app\Views\Components;

use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;
use Illuminate\View\Engines\CompilerEngine;
use Illuminate\View\Engines\EngineResolver;
use Illuminate\View\Factory;
use Illuminate\View\FileViewFinder;
use Illuminate\View\ViewException;
use Unit\TestCase;

/**
 * actions.add-toggle + actions.add-panel: the "add one here" control of a list or board column
 * and the form it opens. core/addToggle.js reads the markup, so the contract is pinned here: the
 * toggle names its panel (aria-controls) and says whether it's open, and a closed panel is hidden.
 */
final class AddToggleTest extends TestCase
{
    /**
     * Renders a Blade snippet through an isolated Blade stack (see StatTileEscapingTest for why:
     * the app's view factory pulls in composers that resolve the database, which unit tests lack).
     */
    private function render(string $template, array $data = []): string
    {
        $files = new Filesystem;
        $cache = sys_get_temp_dir().'/lt-addtoggle-blade-'.getmypid();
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

    public function test_inline_toggle_names_its_panel_and_keeps_the_kanban_link_look(): void
    {
        $html = $this->render('<x-global::actions.add-toggle for="add-3" label="Add To-Do" />');

        $this->assertStringContainsString('data-lt-add-toggle', $html);
        $this->assertStringContainsString('aria-controls="add-3"', $html);
        $this->assertStringContainsString('aria-expanded="false"', $html);
        $this->assertStringContainsString('role="button"', $html);
        $this->assertStringContainsString('quickAddLink', $html);
        $this->assertStringContainsString('lt-add-toggle--inline', $html);
        $this->assertStringContainsString('<span>Add To-Do</span>', $html);
        $this->assertDoesNotMatchRegularExpression('/<a [^>]*\shidden[\s>]/', $html);
    }

    public function test_icon_toggle_is_a_named_plus_that_can_reveal_on_hover(): void
    {
        $html = $this->render('<x-global::actions.add-toggle for="add-3" variant="icon" reveal="hover" label="Add To-Do" />');

        $this->assertStringContainsString('fa fa-plus', $html);
        $this->assertStringContainsString('aria-label="Add To-Do"', $html);
        $this->assertStringContainsString('data-tippy-content="Add To-Do"', $html);
        $this->assertStringContainsString('lt-add-toggle--icon', $html);
        $this->assertStringContainsString('lt-add-toggle--reveal', $html);
        $this->assertStringContainsString('aria-controls="add-3"', $html);
    }

    public function test_open_on_load_marks_the_toggle_expanded_and_hides_an_inline_one(): void
    {
        $html = $this->render('<x-global::actions.add-toggle for="add-3" label="Add To-Do" :expanded="true" />');

        $this->assertStringContainsString('aria-expanded="true"', $html);
        $this->assertMatchesRegularExpression('/<a [^>]*\shidden[\s>]/', $html);
    }

    public function test_with_href_it_is_a_plain_link_to_a_dialog(): void
    {
        $html = $this->render('<x-global::actions.add-toggle href="#/ideas/ideaDialog" label="Add idea" />');

        $this->assertStringContainsString('href="#/ideas/ideaDialog"', $html);
        $this->assertStringNotContainsString('data-lt-add-toggle', $html);
        $this->assertStringNotContainsString('aria-controls', $html);
    }

    public function test_a_toggle_without_panel_or_href_fails(): void
    {
        $this->expectException(ViewException::class);
        $this->expectExceptionMessage('pass `for`');

        $this->render('<x-global::actions.add-toggle label="Add To-Do" />');
    }

    public function test_panel_is_hidden_until_opened(): void
    {
        $closed = $this->render('<x-global::actions.add-panel id="add-3" class="quickaddContainer"><form></form></x-global::actions.add-panel>');
        $open = $this->render('<x-global::actions.add-panel id="add-3" :open="true"><form></form></x-global::actions.add-panel>');

        $this->assertStringContainsString('id="add-3"', $closed);
        $this->assertStringContainsString('data-lt-add-panel', $closed);
        $this->assertStringContainsString('quickaddContainer', $closed);
        $this->assertMatchesRegularExpression('/<div [^>]*\shidden[\s>]/', $closed);
        $this->assertDoesNotMatchRegularExpression('/<div [^>]*\shidden[\s>]/', $open);
    }
}

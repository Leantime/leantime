<?php

namespace Unit\app\Domain\Tickets\Templates;

use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;
use Illuminate\View\Engines\CompilerEngine;
use Illuminate\View\Engines\EngineResolver;
use Illuminate\View\Factory;
use Illuminate\View\FileViewFinder;
use Unit\TestCase;

/**
 * The milestone card is a component so a milestone can be shown before it exists (the import
 * preview, no link) and the hx partial (with link, 'progress' fragment) renders the same card.
 * Also pins elements.status-dot's colorClass, which colours a dot like the project's status pills.
 */
final class MilestoneCardTest extends TestCase
{
    private Factory $factory;

    /** Isolated Blade stack (see StatTileEscapingTest): the app's view factory needs a database. */
    protected function setUp(): void
    {
        parent::setUp();

        $files = new Filesystem;
        $cache = sys_get_temp_dir().'/lt-milestone-card-blade-'.getmypid();
        $files->ensureDirectoryExists($cache);

        $compiler = new BladeCompiler($files, $cache);
        $compiler->anonymousComponentNamespace('global::components', 'global');
        $compiler->anonymousComponentNamespace('tickets::components', 'tickets');

        $resolver = new EngineResolver;
        $resolver->register('blade', fn (): CompilerEngine => new CompilerEngine($compiler, $files));

        $finder = new FileViewFinder($files, [APP_ROOT.'/app/Views/Templates']);
        $finder->addNamespace('global', APP_ROOT.'/app/Views/Templates');
        $finder->addNamespace('tickets', APP_ROOT.'/app/Domain/Tickets/Templates');

        $this->factory = new Factory($resolver, $finder, new Dispatcher);
        app()->instance(\Illuminate\Contracts\View\Factory::class, $this->factory);
        app()->instance('view', $this->factory);
    }

    private function render(string $template, array $data = []): string
    {
        $file = sys_get_temp_dir().'/lt-milestone-card-blade-'.getmypid().'/snippet-'.md5($template).'.blade.php';
        file_put_contents($file, $template);

        return (string) $this->factory->file($file, $data)->render();
    }

    public function test_a_card_without_href_shows_the_name_as_plain_text(): void
    {
        $html = $this->render('<x-tickets::milestone-card title="Checkout redesign" :percentDone="0"><p>its to-dos</p></x-tickets::milestone-card>');

        $this->assertStringContainsString('Checkout redesign', $html);
        $this->assertStringNotContainsString('<a ', $html);
        $this->assertStringContainsString('role="progressbar"', $html);
        $this->assertStringContainsString('<p>its to-dos</p>', $html);
    }

    public function test_the_percent_is_a_whole_number(): void
    {
        $none = $this->render('<x-tickets::milestone-progress :percentDone="0" />');
        $this->assertStringContainsString('0% Complete', $none);
        $this->assertStringNotContainsString('0.00%', $none);
        $this->assertStringContainsString('33% Complete', $this->render('<x-tickets::milestone-progress :percentDone="33.333" />'));
        $this->assertStringContainsString('67% Complete', $this->render('<x-tickets::milestone-progress :percentDone="66.7" />'));
    }

    public function test_a_card_with_href_links_the_name(): void
    {
        $html = $this->render('<x-tickets::milestone-card title="Launch" href="/tickets/showKanban?milestone=7" :percentDone="40" color="1b75bb" />');

        $this->assertStringContainsString('<a href="/tickets/showKanban?milestone=7">Launch</a>', $html);
        $this->assertStringContainsString('background: #1b75bb', $html);
    }

    public function test_a_colour_that_is_not_hex_is_ignored(): void
    {
        $html = $this->render('<x-tickets::milestone-progress :percentDone="10" color="red;}body{x:y" />');

        $this->assertStringNotContainsString('red;', $html);

        // Only real CSS hex lengths (3, 4, 6 or 8 digits).
        foreach (['12345', '1234567'] as $bad) {
            $this->assertStringNotContainsString('#'.$bad, $this->render('<x-tickets::milestone-progress :percentDone="10" :color="$c" />', ['c' => $bad]));
        }
        $this->assertStringContainsString('#1b75bbcc', $this->render('<x-tickets::milestone-progress :percentDone="10" color="#1b75bbcc" />'));
    }

    public function test_the_partial_still_renders_its_progress_fragment_on_its_own(): void
    {
        $milestone = (object) ['id' => 7, 'headline' => 'Launch', 'editTo' => null];
        $html = (string) $this->factory->make('tickets::partials.milestoneCard', [
            'milestone' => $milestone, 'percentDone' => 40, 'progressColor' => 'default', 'noText' => false,
        ])->fragment('progress');

        $this->assertStringContainsString('role="progressbar"', $html);
        $this->assertStringNotContainsString('Launch', $html);
        $this->assertStringNotContainsString('lt-card', $html);
    }

    public function test_status_dot_takes_a_status_colour_class_and_ignores_anything_else(): void
    {
        $html = $this->render('<x-global::elements.status-dot colorClass="label-purple" />');
        $this->assertStringContainsString('class="lt-status-dot label-purple"', $html);

        $html = $this->render('<x-global::elements.status-dot colorClass="evil class" />');
        $this->assertStringContainsString('class="lt-status-dot lt-badge--default"', $html);
    }

    public function test_a_card_with_a_name_shows_its_link_and_loads_only_the_progress(): void
    {
        $html = $this->render('<x-tickets::milestone-card-loader :milestone-id="7" title="Launch & party" />');

        $this->assertStringContainsString('/hx/tickets/milestones/progress?milestoneId=7"', $html);
        $this->assertStringContainsString('hx-trigger="intersect once" data-lt-load-near', $html);
        // Before the part that loads, so the link keeps its place in the tab order and the focus.
        $this->assertMatchesRegularExpression('#<a href="[^"]*/tickets/showKanban\?milestone=7">Launch &amp; party</a>.*data-lt-load-near#s', $html);
        $this->assertStringNotContainsString('showCard', $html);
    }

    public function test_a_card_without_a_name_loads_as_a_whole(): void
    {
        $html = $this->render('<x-tickets::milestone-card-loader :milestone-id="7" />');

        $this->assertStringContainsString('/hx/tickets/milestones/showCard?milestoneId=7"', $html);
        $this->assertSame(1, substr_count($html, 'data-lt-load-near'));
        $this->assertStringContainsString('tabindex="-1"', $html);
        $this->assertStringNotContainsString('<a ', $html);
    }
}

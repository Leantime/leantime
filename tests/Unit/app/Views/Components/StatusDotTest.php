<?php

namespace Unit\app\Views\Components;

use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;
use Illuminate\View\Engines\CompilerEngine;
use Illuminate\View\Engines\EngineResolver;
use Illuminate\View\Factory;
use Illuminate\View\FileViewFinder;
use Leantime\Domain\Tickets\Services\Tickets;
use Unit\TestCase;

/**
 * elements.status-dot's priority option: core's priority colour class and, without a label,
 * the priority's name as accessible name. Values outside 1-5 keep the tone.
 */
final class StatusDotTest extends TestCase
{
    /** Isolated Blade stack (see StatTileEscapingTest): the app's view factory needs a database. */
    private function render(string $template, array $data = []): string
    {
        $files = new Filesystem;
        $cache = sys_get_temp_dir().'/lt-status-dot-blade-'.getmypid();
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

    protected function setUp(): void
    {
        parent::setUp();

        // The priority names come from the to-do service; no database needed for them.
        $tickets = $this->createMock(Tickets::class);
        $tickets->method('getPriorityLabels')->willReturn(['1' => 'Critical', '2' => 'High', '3' => 'Medium', '4' => 'Low', '5' => 'Lowest']);
        app()->instance(Tickets::class, $tickets);
    }

    public function test_priorities_one_to_five_get_their_colour_class_and_name(): void
    {
        foreach (['1' => 'Critical', '2' => 'High', '3' => 'Medium', '4' => 'Low', '5' => 'Lowest'] as $priority => $name) {
            $html = $this->render('<x-global::elements.status-dot :priority="$p" />', ['p' => $priority]);

            $this->assertStringContainsString('class="lt-status-dot priority-bg-'.$priority.'"', $html);
            $this->assertStringContainsString('role="img"', $html);
            $this->assertStringContainsString($name, $html);
        }
    }

    public function test_an_integer_priority_works_too(): void
    {
        $html = $this->render('<x-global::elements.status-dot :priority="2" />');

        $this->assertStringContainsString('priority-bg-2', $html);
    }

    public function test_priority_wins_over_colour_class_and_tone(): void
    {
        $html = $this->render('<x-global::elements.status-dot :priority="1" colorClass="label-info" tone="success" />');

        $this->assertStringContainsString('class="lt-status-dot priority-bg-1"', $html);
    }

    public function test_a_value_outside_one_to_five_keeps_the_tone(): void
    {
        foreach (['0', '6', 'high', '2; x'] as $priority) {
            $html = $this->render('<x-global::elements.status-dot :priority="$p" tone="warning" />', ['p' => $priority]);

            $this->assertStringContainsString('class="lt-status-dot lt-badge--warning"', $html);
            $this->assertStringContainsString('aria-hidden="true"', $html);
        }
    }

    public function test_an_explicit_label_overrides_the_priority_name(): void
    {
        $html = $this->render('<x-global::elements.status-dot :priority="2" label="Urgent" />');

        $this->assertStringContainsString('aria-label="Urgent"', $html);
        $this->assertStringNotContainsString('High', $html);
    }
}

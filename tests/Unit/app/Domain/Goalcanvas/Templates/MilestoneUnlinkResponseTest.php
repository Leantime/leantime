<?php

namespace Unit\app\Domain\Goalcanvas\Templates;

use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;
use Illuminate\View\Engines\CompilerEngine;
use Illuminate\View\Engines\EngineResolver;
use Illuminate\View\Factory;
use Illuminate\View\FileViewFinder;
use Unit\TestCase;

class MilestoneUnlinkResponseTest extends TestCase
{
    private Factory $factory;

    /** Isolated Blade stack: the application's view factory needs a database. */
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        ]);

        $files = new Filesystem;
        $cache = sys_get_temp_dir().'/lt-goal-milestones-blade-'.getmypid();
        $files->ensureDirectoryExists($cache);

        $compiler = new BladeCompiler($files, $cache);
        $compiler->anonymousComponentNamespace('global::components', 'global');

        $resolver = new EngineResolver;
        $resolver->register('blade', fn () => new CompilerEngine($compiler, $files));

        $finder = new FileViewFinder($files, [APP_ROOT.'/app/Views/Templates']);
        $finder->addNamespace('global', APP_ROOT.'/app/Views/Templates');
        $finder->addNamespace('goalcanvas', APP_ROOT.'/app/Domain/Goalcanvas/Templates');

        $this->factory = new Factory($resolver, $finder, new Dispatcher);
        app()->instance(\Illuminate\Contracts\View\Factory::class, $this->factory);
        app()->instance('view', $this->factory);

        $translator = $this->createMock(Translator::class);
        $translator->method('get')->willReturnArgument(0);
        app()->instance('translator', $translator);
    }

    public function test_unlink_response_refreshes_the_readout_out_of_band_and_restores_manual_editing(): void
    {
        $html = $this->renderSection(['refreshGoalReadout' => true]);

        $this->assertStringContainsString('hx-swap-oob="outerHTML"', $html);
        $this->assertMatchesRegularExpression(
            '/<input[^>]*type="number"[^>]*name="currentValue"/',
            $html,
            'the last unlink should leave the now-manual value editable, not read-only'
        );
    }

    public function test_normal_milestone_section_render_does_not_emit_a_readout(): void
    {
        $html = $this->renderSection();

        $this->assertStringNotContainsString('hx-swap-oob="outerHTML"', $html);
    }

    private function renderSection(array $data = []): string
    {
        // This test grants edit/create permission; service-level authorization coverage
        // lives in the controller and service tests.
        $gate = new \Illuminate\Auth\Access\Gate(app(), fn () => null);
        $gate->before(fn ($user = null) => true);
        app()->instance(GateContract::class, $gate);

        return $this->factory->make('goalcanvas::partials.milestonesSection', array_merge([
            'id' => 5,
            'goalMilestones' => [],
            'milestoneSummary' => ['total' => 0, 'done' => 0, 'active' => 0, 'open' => 0],
            'milestones' => [],
            'canvasItem' => [
                'id' => 5,
                'projectId' => 9,
                'description' => '',
                'metricType' => 'percent',
                'startValue' => 0,
                'currentValue' => 0,
                'endValue' => 100,
                'setting' => 'linkonly',
            ],
        ], $data))->render();
    }
}

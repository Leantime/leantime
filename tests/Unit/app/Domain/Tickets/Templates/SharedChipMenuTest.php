<?php

declare(strict_types=1);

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
 * The to-do table gives every row's chip a `shared-menu` name, so the choices are printed once
 * per page (in the 'chip-menus' stack) and core/chips.js fills a menu when it opens. Chips
 * without a name (board cards, lists, the to-do window) keep their choices inside.
 */
class SharedChipMenuTest extends TestCase
{
    private const LABELS = [
        3 => ['name' => 'New', 'class' => 'label-info'],
        0 => ['name' => 'Done', 'class' => 'label-success'],
    ];

    /** Renders through an isolated Blade stack, as in ComponentVariantsTest. */
    private function render(string $template, array $data = []): string
    {
        $files = new Filesystem;
        $cache = sys_get_temp_dir().'/lt-chip-menu-blade-'.getmypid();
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

    public function test_rows_with_a_shared_menu_print_its_choices_once(): void
    {
        $html = $this->render(
            '@foreach ([1, 2, 3] as $id)<x-tickets::chip-status shared-menu="status-all" :ticket-id="$id" :status="3" :labels="$labels" />@endforeach|MENUS|@stack(\'chip-menus\')',
            ['labels' => self::LABELS]
        );
        [$rows, $menus] = explode('|MENUS|', $html);

        $this->assertSame(3, substr_count($rows, 'data-lt-chip-menu="status-all"'));
        $this->assertStringNotContainsString('data-value=', $rows, 'No choices in the rows');
        $this->assertSame(1, substr_count($menus, '<template data-lt-chip-choices="status-all">'));
        $this->assertSame(1, substr_count($menus, 'data-value="0"'));
        $this->assertStringContainsString('data-class="label-success"', $menus);
        $this->assertStringContainsString('nav-header', $menus, 'The menu heading comes with the choices');
        $this->assertStringNotContainsString('id="ticketStatusChange', $menus, 'Shared choices belong to no single to-do');
    }

    public function test_each_name_gets_its_own_menu(): void
    {
        $html = $this->render(
            '@foreach ([7, 8] as $project)<x-tickets::chip-status :shared-menu="\'status-\'.$project" :ticket-id="$project" :status="3" :labels="[3 => [\'name\' => \'New in \'.$project]]" />@endforeach @stack(\'chip-menus\')'
        );

        $this->assertStringContainsString('data-lt-chip-choices="status-7"', $html);
        $this->assertStringContainsString('data-label="New in 7"', $html);
        $this->assertStringContainsString('data-lt-chip-choices="status-8"', $html);
        $this->assertStringContainsString('data-label="New in 8"', $html);
    }

    public function test_a_chip_without_a_shared_menu_keeps_its_choices(): void
    {
        $html = $this->render('<x-tickets::chip-status :ticket-id="5" :status="3" :labels="$labels" />', ['labels' => self::LABELS]);

        $this->assertStringContainsString('id="ticketStatusChange50"', $html);
        $this->assertStringContainsString('data-value="0"', $html);
        $this->assertStringNotContainsString('data-lt-chip-menu', $html);
        $this->assertStringNotContainsString('<template', $html);
    }
}

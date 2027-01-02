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
 * kanban.swimlane-row-header: the card with a group's full name and details is shown by
 * ".kanban-swimlane-sidebar:hover .kanban-sidebar-tooltip" (kanban.css), so it has to sit inside
 * the header.
 */
final class SwimlaneRowHeaderTest extends TestCase
{
    /** Isolated Blade stack (see StatTileEscapingTest): the app's view factory needs a database. */
    private function render(string $template, array $data = []): string
    {
        $files = new Filesystem;
        $cache = sys_get_temp_dir().'/lt-swimlane-header-blade-'.getmypid();
        $files->ensureDirectoryExists($cache);

        $compiler = new BladeCompiler($files, $cache);
        $compiler->anonymousComponentNamespace('global::components', 'global');
        $compiler->component('dynamic-component', \Illuminate\View\DynamicComponent::class);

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

    private function header(string $label, ?string $moreInfo = null): \DOMXPath
    {
        $html = $this->render(
            '<x-global::kanban.swimlane-row-header groupBy="status" groupId="7" :label="$label" :totalCount="2" :moreInfo="$moreInfo" />',
            ['label' => $label, 'moreInfo' => $moreInfo],
        );
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html);

        return new \DOMXPath($dom);
    }

    public function test_a_long_name_gets_a_card_inside_the_header_instead_of_a_tooltip(): void
    {
        $header = $this->header('Suppliers and pricing', 'status: New');

        $card = $header->query('//div[contains(@class, "kanban-swimlane-sidebar")]//div[@class="kanban-sidebar-tooltip"]');
        $this->assertSame(1, $card->length);
        $this->assertStringContainsString('Suppliers and pricing', $card->item(0)->textContent);
        $this->assertStringContainsString('status: New', $card->item(0)->textContent);
        $details = $header->query('//div[@class="tooltip-info"]')->item(0);
        $this->assertSame($details->getAttribute('id'), $header->query('//div[@aria-expanded]/@aria-describedby')->item(0)->nodeValue, 'screen readers get the details too');
        // One hover text, not two.
        $this->assertSame(0, $header->query('//span[@class="swimlane-header-label"]/@data-tippy-content')->length);
    }

    public function test_a_short_name_without_details_keeps_its_tooltip(): void
    {
        $header = $this->header('High');

        $this->assertSame(0, $header->query('//div[@class="kanban-sidebar-tooltip"]')->length);
        $this->assertSame('High', $header->query('//span[@class="swimlane-header-label"]/@data-tippy-content')->item(0)->nodeValue);
    }
}

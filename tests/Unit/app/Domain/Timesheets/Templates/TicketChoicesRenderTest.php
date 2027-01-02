<?php

namespace Unit\app\Domain\Timesheets\Templates;

use Leantime\Core\Events\EventDispatcher;
use Leantime\Core\Plugins\Plugins;
use Leantime\Core\UI\Template;
use Unit\TestCase;

/** The options of My Timesheet's to-do list run through the page's filters, on the page and in a search. */
final class TicketChoicesRenderTest extends TestCase
{
    private const PAGE = 'leantime.domain.timesheets.templates.showMy.';

    protected function setUp(): void
    {
        parent::setUp();

        $plugins = $this->createStub(Plugins::class);
        $plugins->method('getEnabledPluginPaths')->willReturn([]);
        app()->instance(Plugins::class, $plugins);
    }

    private function renderOptions(): string
    {
        return view('timesheets::partials.ticketChoices', [
            'tpl' => (new \ReflectionClass(Template::class))->newInstanceWithoutConstructor(),
            'withId' => true,
            'more' => false,
            'choices' => [(object) ['id' => 3, 'projectId' => 2, 'headline' => 'Notes <b>']],
        ])->render();
    }

    public function test_a_listener_for_the_page_changes_the_options(): void
    {
        $this->assertStringContainsString('<option value="3" data-value="2" class="project_2">3 / Notes &lt;b&gt;</option>', $this->renderOptions());

        EventDispatcher::add_filter_listener(self::PAGE.'todo_format', fn (string $format): string => str_replace('%1$s / ', '#%1$s ', $format));
        $this->assertStringContainsString('>#3 Notes &lt;b&gt;</option>', $this->renderOptions());

        EventDispatcher::add_filter_listener(self::PAGE.'todo_values', fn (): array => throw new \RuntimeException('A plugin has a bug'));
        $this->assertStringContainsString('>#3 Notes &lt;b&gt;</option>', $this->renderOptions(), 'a listener that throws leaves the list as it was');
    }
}

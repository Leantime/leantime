<?php

namespace Unit\app\Domain\Widgets\Templates;

use Leantime\Domain\Widgets\Models\Widget;
use Unit\TestCase;

/**
 * The calendar on My Work loads again when a to-do on the page changes. The mount listens, because it
 * stays on the page: a second change during a refresh waits there and isn't lost.
 */
final class CalendarWidgetRefreshTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $this->app['view']->addNamespace('widgets', APP_ROOT.'/app/Domain/Widgets/Templates');
    }

    private function triggerOf(string $widgetId): string
    {
        $html = view('widgets::partials.widgetShell', [
            'widget' => new Widget(id: $widgetId, name: 'Widget', widgetUrl: 'https://leantime.test/widgets/'.$widgetId.'/get'),
        ])->render();
        $this->assertSame(1, preg_match('~hx-get="[^"]*/widgets/'.$widgetId.'/get"\s+hx-trigger="([^"]*)"~', $html, $match), $html);

        return $match[1];
    }

    public function test_the_calendar_loads_again_when_a_todo_changes(): void
    {
        $this->assertSame(
            'revealed, lt:tickets:ticket.created from:body, lt:tickets:ticket.updated from:body, lt:tickets:ticket.deleted from:body',
            $this->triggerOf('calendar')
        );
    }

    public function test_other_widgets_load_once(): void
    {
        $this->assertSame('revealed', $this->triggerOf('todos'));
    }
}

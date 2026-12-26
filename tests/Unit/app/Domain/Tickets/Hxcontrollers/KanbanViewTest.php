<?php

namespace Unit\app\Domain\Tickets\Hxcontrollers;

use Leantime\Core\Events\Htmx\HtmxUiEvents;
use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\UI\Template;
use Leantime\Domain\Tickets\Hxcontrollers\KanbanView;
use Leantime\Domain\Tickets\Services\KanbanViewSettings;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * Saving the board settings (which fields the cards show, how they are sorted).
 */
final class KanbanViewTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    public function test_a_saved_setting_refreshes_the_board_in_place(): void
    {
        $emitted = [];
        $controller = (new \ReflectionClass(KanbanView::class))->newInstanceWithoutConstructor();
        $properties = [
            'incomingRequest' => IncomingRequest::create('/hx/tickets/kanbanView/save', 'POST', ['projectId' => '7', 'fields' => ['tags'], 'sort' => 'title']),
            'tpl' => $this->make(Template::class, [
                'emit' => function (mixed ...$events) use (&$emitted): void {
                    $emitted = $events;
                },
                'emptyResponse' => fn (): Response => new Response,
            ]),
        ];
        foreach ($properties as $property => $value) {
            (new \ReflectionProperty(KanbanView::class, $property))->setValue($controller, $value);
        }
        $controller->init($this->make(KanbanViewSettings::class, ['saveForCurrentUser' => true]));

        $response = $controller->save();

        $this->assertSame([HtmxUiEvents::UrlRefresh], $emitted);
        $this->assertFalse($response->headers->has('HX-Refresh'), 'no full page reload');
    }
}

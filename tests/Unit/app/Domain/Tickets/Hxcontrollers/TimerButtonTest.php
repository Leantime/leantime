<?php

namespace Unit\app\Domain\Tickets\Hxcontrollers;

use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\UI\Template;
use Leantime\Domain\Tickets\Hxcontrollers\TimerButton;
use Leantime\Domain\Timesheets\Services\Timesheets;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * After the timer starts or stops, the to-do window gets its own button back. An action that returns nothing is
 * answered with $view, the small button of the lists.
 */
final class TimerButtonTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    public function test_the_todo_window_gets_its_own_button_back(): void
    {
        $controller = (new \ReflectionClass(TimerButton::class))->newInstanceWithoutConstructor();
        $properties = [
            'incomingRequest' => IncomingRequest::create('/tickets/timerButton/get-status-window/14', 'GET', ['request_parts' => '14']),
            'tpl' => $this->make(Template::class, [
                'assign' => function (): void {},
                'getHeaders' => [],
                'displayPartial' => fn (string $template): Response => new Response($template),
            ]),
        ];
        foreach ($properties as $property => $value) {
            (new \ReflectionProperty(TimerButton::class, $property))->setValue($controller, $value);
        }
        $controller->init($this->make(Timesheets::class, ['isClocked' => false]));

        $response = $controller->callAction('getStatusWindow', []);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame('tickets::partials.todoWindowTimer', $response->getContent());
    }
}

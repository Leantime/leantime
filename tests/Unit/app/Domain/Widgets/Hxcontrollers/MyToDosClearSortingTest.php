<?php

namespace Unit\app\Domain\Widgets\Hxcontrollers;

use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\UI\Template;
use Leantime\Domain\Tickets\Services\Tickets as TicketService;
use Leantime\Domain\Widgets\Hxcontrollers\MyToDos;
use Leantime\Domain\Widgets\Services\Dashboard as DashboardService;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * "Sort by due date" in My To-Dos clears the person's own order and shows the same list again: same
 * project filter, same grouping and as many to-dos as were already loaded.
 */
final class MyToDosClearSortingTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /** @return array{0: list<mixed>, 1: Response|null} What the service was asked for, in order, and the response. */
    private function send(string $method): array
    {
        $calls = new \ArrayObject;
        $properties = [
            'incomingRequest' => IncomingRequest::create('/widgets/myToDos/clearSorting', $method, ['projectFilter' => '4', 'groupBy' => 'priority', 'limit' => '150']),
            'tpl' => $this->make(Template::class, [
                'assign' => fn (): null => null,
                'emptyResponse' => fn (int $status = 200): Response => new Response('', $status),
            ]),
        ];

        $controller = (new \ReflectionClass(MyToDos::class))->newInstanceWithoutConstructor();
        foreach ($properties as $property => $value) {
            (new \ReflectionProperty($controller, $property))->setValue($controller, $value);
        }
        $controller->init(
            $this->make(TicketService::class),
            $this->make(DashboardService::class, [
                'clearTodoSorting' => function () use ($calls): void {
                    $calls->append('cleared');
                },
                'getToDoWidgetData' => function (int $userId, array $params) use ($calls): array {
                    $calls->append(array_intersect_key($params, ['projectFilter' => 1, 'groupBy' => 1, 'limit' => 1]));

                    return [];
                },
            ]),
            $this->make(PermissionService::class),
        );
        $response = $controller->clearSorting();

        return [$calls->getArrayCopy(), $response];
    }

    public function test_it_clears_the_order_first_and_keeps_filter_grouping_and_loaded_to_dos(): void
    {
        [$calls, $response] = $this->send('POST');

        $this->assertSame(['cleared', ['projectFilter' => '4', 'groupBy' => 'priority', 'limit' => 150]], $calls);
        $this->assertNull($response, 'null draws the widget');
    }

    public function test_opening_the_address_clears_nothing(): void
    {
        [$calls, $response] = $this->send('GET');

        $this->assertSame([], $calls);
        $this->assertSame(405, $response->getStatusCode());
    }
}

<?php

namespace Unit\app\Domain\Widgets\Hxcontrollers;

use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\Language;
use Leantime\Core\UI\Template;
use Leantime\Domain\Tickets\Services\Tickets as TicketService;
use Leantime\Domain\Widgets\Hxcontrollers\MyToDos;
use Leantime\Domain\Widgets\Services\Dashboard as DashboardService;
use Unit\TestCase;

/**
 * The My To-Dos reset button posts an empty date, which reaches the controller as null (empty
 * strings are converted to null). That has to clear the due date: the button now sends only
 * this one request.
 */
class MyToDosClearDueDateTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /**
     * @param  array<string, mixed>  $post
     * @return array<int, array{0: int, 1: array<string, mixed>}>
     */
    private function postDueDate(array $post): array
    {
        $patches = new \ArrayObject;
        $request = IncomingRequest::create('/widgets/myToDos/updateDueDate', 'POST', $post);
        $tpl = $this->make(Template::class, ['setNotification' => fn () => null]);
        $tickets = $this->make(TicketService::class, [
            'patchTicket' => function (int $id, array $values) use ($patches): bool {
                $patches->append([$id, $values]);

                return true;
            },
        ]);

        $controller = (new \ReflectionClass(MyToDos::class))->newInstanceWithoutConstructor();
        $properties = ['incomingRequest' => $request, 'tpl' => $tpl, 'language' => $this->make(Language::class, ['__' => fn (string $key) => $key])];
        foreach ($properties as $property => $value) {
            $reflection = new \ReflectionProperty($controller, $property);
            $reflection->setAccessible(true);
            $reflection->setValue($controller, $value);
        }
        $controller->init($tickets, $this->make(DashboardService::class), $this->make(PermissionService::class));
        $controller->updateDueDate();

        return $patches->getArrayCopy();
    }

    public function test_an_empty_date_clears_the_due_date(): void
    {
        $this->assertSame([[125, ['dateToFinish' => null]]], $this->postDueDate(['id' => '125', 'date' => null]));
    }

    public function test_a_new_date_is_saved(): void
    {
        $this->assertSame([[125, ['dateToFinish' => '12/28/2026']]], $this->postDueDate(['id' => '125', 'date' => '12/28/2026']));
    }

    public function test_nothing_is_saved_without_a_date_field(): void
    {
        $this->assertSame([], $this->postDueDate(['id' => '125']));
    }
}

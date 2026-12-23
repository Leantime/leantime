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
 * Adding a to-do in My To-Dos without the permission says so. It used to redraw the list as if
 * nothing had happened.
 */
final class MyToDosAddTodoTest extends TestCase
{
    private mixed $rowsAskedFor = null;

    use \Codeception\Test\Feature\Stub;

    /** @return array{0: list<string>, 1: int} The messages shown and the number of to-dos saved. */
    private function add(bool $allowed): array
    {
        $messages = new \ArrayObject;
        $saved = new \ArrayObject;
        $properties = [
            'incomingRequest' => IncomingRequest::create('/widgets/myToDos/addTodo', 'POST', ['headline' => 'Call the printer', 'projectId' => '4', 'quickadd' => 'true', 'rows[later]' => '71', 'rows[12]' => '3']),
            'tpl' => $this->make(Template::class, [
                'setNotification' => fn (string $message, string $type) => $messages->append($type.': '.$message),
                'setHTMXEvent' => fn (): null => null,
                'assign' => fn (): null => null,
            ]),
            'language' => $this->make(Language::class, ['__' => fn (string $key): string => $key]),
        ];

        $controller = (new \ReflectionClass(MyToDos::class))->newInstanceWithoutConstructor();
        foreach ($properties as $property => $value) {
            (new \ReflectionProperty($controller, $property))->setValue($controller, $value);
        }
        $controller->init(
            $this->make(TicketService::class),
            $this->make(DashboardService::class, [
                'addTodo' => function () use ($saved): int {
                    $saved->append(1);

                    return 12;
                },
                'getToDoWidgetData' => function (int $userId, array $params): array {
                    $this->rowsAskedFor = $params['rows'] ?? null;

                    return [];
                },
            ]),
            $this->make(PermissionService::class, ['currentUserCan' => fn (string $key, ?int $projectId): bool => $allowed && $projectId === 4]),
        );
        $controller->addTodo();

        return [$messages->getArrayCopy(), count($saved)];
    }

    public function test_someone_who_may_not_add_to_dos_gets_a_message(): void
    {
        $this->assertSame([['error: notification.no_permission'], 0], $this->add(false));
    }

    public function test_someone_who_may_gets_the_to_do(): void
    {
        $this->assertSame([['success: notifications.ticket_saved'], 1], $this->add(true));
        $this->assertSame(['later' => '71', 12 => '3'], $this->rowsAskedFor, 'the to-dos already loaded stay on the page');
    }
}

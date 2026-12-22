<?php

namespace Unit\app\Domain\Widgets\Hxcontrollers;

use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\Language;
use Leantime\Core\UI\Template;
use Leantime\Domain\Tickets\Services\Tickets as TicketService;
use Leantime\Domain\Widgets\Hxcontrollers\MyToDos;
use Leantime\Domain\Widgets\Services\Dashboard as DashboardService;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * The My To-Dos due-date field and its reset button post to updateDueDate. Its answer is
 * swapped into the element that sent it, so it has to be empty: rendering the whole widget
 * there put a second copy of the widget inside the reset button.
 */
class MyToDosUpdateDueDateTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /**
     * @param  array<string, string>  $post
     * @param  \ArrayObject  $patches  Records [id, values] pairs sent to the service
     * @param  \ArrayObject  $notes  Records [message, type] notifications
     */
    private function controllerFor(array $post, \ArrayObject $patches, \ArrayObject $notes, bool $saves = true): MyToDos
    {
        $request = IncomingRequest::create('/widgets/myToDos/updateDueDate', 'POST', $post);

        $tpl = $this->make(Template::class, [
            'emptyResponse' => fn ($code = 200) => new Response('', $code),
            'setNotification' => function ($message, $type) use ($notes): void {
                $notes->append([$message, $type]);
            },
        ]);

        $tickets = $this->make(TicketService::class, [
            'patchTicket' => function (int $id, array $values) use ($patches, $saves): bool {
                $patches->append([$id, $values]);

                return $saves;
            },
        ]);

        $language = $this->make(Language::class, ['__' => fn (string $key) => $key]);

        $controller = (new \ReflectionClass(MyToDos::class))->newInstanceWithoutConstructor();
        foreach (['incomingRequest' => $request, 'tpl' => $tpl, 'language' => $language] as $property => $value) {
            $reflection = new \ReflectionProperty($controller, $property);
            $reflection->setAccessible(true);
            $reflection->setValue($controller, $value);
        }
        $controller->init($tickets, $this->make(DashboardService::class), $this->make(PermissionService::class));

        return $controller;
    }

    public function test_clearing_a_date_saves_it_and_answers_with_an_empty_body(): void
    {
        $patches = new \ArrayObject;
        $notes = new \ArrayObject;

        $response = $this->controllerFor(['id' => '125', 'date' => ''], $patches, $notes)->updateDueDate();

        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('', $response->getContent());
        $this->assertSame([[125, ['dateToFinish' => '']]], $patches->getArrayCopy());
        $this->assertSame([['short_notifications.date_updated', 'success']], $notes->getArrayCopy());
    }

    public function test_a_new_date_answers_with_an_empty_body(): void
    {
        $patches = new \ArrayObject;
        $notes = new \ArrayObject;

        $response = $this->controllerFor(['id' => '125', 'date' => '12/28/2026'], $patches, $notes)->updateDueDate();

        $this->assertSame('', $response->getContent());
        $this->assertSame([[125, ['dateToFinish' => '12/28/2026']]], $patches->getArrayCopy());
    }

    public function test_a_failed_save_still_answers_with_an_empty_body_and_the_error(): void
    {
        $patches = new \ArrayObject;
        $notes = new \ArrayObject;

        $response = $this->controllerFor(['id' => '125', 'date' => ''], $patches, $notes, false)->updateDueDate();

        $this->assertSame('', $response->getContent());
        $this->assertSame([['short_notifications.date_update_error', 'error']], $notes->getArrayCopy());
    }
}

<?php

namespace Unit\app\Domain\Tickets\Controllers;

use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\Language;
use Leantime\Core\UI\Template;
use Leantime\Domain\Comments\Services\Comments as CommentService;
use Leantime\Domain\Files\Services\Files as FileService;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Sprints\Services\Sprints as SprintService;
use Leantime\Domain\Tickets\Controllers\ShowTicket;
use Leantime\Domain\Tickets\Models\Tickets as TicketModel;
use Leantime\Domain\Tickets\Services\Tickets as TicketService;
use Leantime\Domain\Timesheets\Services\Timesheets as TimesheetService;
use Leantime\Domain\Users\Services\Users as UserService;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * The time form on a to-do: a decimal comma is read as one, and hours that can't be read are
 * refused instead of being cut off.
 */
final class LogTimeOnTicketTest extends TestCase
{
    private const TYPED = ['saveTimes' => '1', 'kind' => 'TESTING', 'date' => '12/22/2026', 'description' => 'Typed text'];

    /** @var array<string, mixed> What the window was given. */
    private array $assigned = [];

    /** @var array<int, array{0: string, 1: string}> Notifications as message and type. */
    private array $notifications = [];

    /** @var array<int, array<string, mixed>> Entries handed to logTime(). */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }
        session(['currentProject' => 4, 'userdata.id' => 2]);
        $_GET['id'] = '137';
    }

    protected function tearDown(): void
    {
        unset($_GET['id']);

        parent::tearDown();
    }

    private function controller(): ShowTicket
    {
        $request = IncomingRequest::create('/tickets/showTicket/137');
        $request->headers->set('X-Requested-With', 'XMLHttpRequest');
        app()->instance('request', $request);

        $tpl = $this->createMock(Template::class);
        $tpl->method('assign')->willReturnCallback(function (string $name, mixed $value): void {
            $this->assigned[$name] = $value;
        });
        $tpl->method('setNotification')->willReturnCallback(function (string $message, string $type): void {
            $this->notifications[] = [$message, $type];
        });
        $tpl->method('displayPartial')->willReturn(new Response('window'));
        $language = $this->createMock(Language::class);
        $language->method('__')->willReturnArgument(0);

        $ticket = new TicketModel(['id' => 137, 'projectId' => 4, 'type' => 'task']);
        $tickets = $this->createMock(TicketService::class);
        $tickets->method('getTicket')->willReturn($ticket);
        $tickets->method('getParentChoices')->willReturn(['choices' => [], 'more' => false]);
        $comments = $this->createMock(CommentService::class);
        $comments->method('getComments')->willReturn([]);
        $files = $this->createMock(FileService::class);
        $files->method('getFilesByModule')->willReturn([]);
        $timesheets = $this->createMock(TimesheetService::class);
        $timesheets->method('logTime')->willReturnCallback(function (int $ticketId, array $params): bool {
            $this->logged[] = $params;

            return true;
        });

        $controller = (new \ReflectionClass(ShowTicket::class))->newInstanceWithoutConstructor();
        foreach (['incomingRequest' => $request, 'tpl' => $tpl, 'language' => $language] as $name => $value) {
            (new \ReflectionProperty($controller, $name))->setValue($controller, $value);
        }
        $controller->init(
            $this->createMock(ProjectService::class), $tickets, $this->createMock(SprintService::class),
            $files, $comments, $timesheets, $this->createMock(UserService::class),
        );

        return $controller;
    }

    public function test_hours_that_cannot_be_read_are_refused_and_filled_in_again_once(): void
    {
        foreach (['1:30', '2h', 'abc', '1,234.5', ''] as $hours) {
            $this->notifications = [];
            $response = $this->controller()->post(['hours' => $hours] + self::TYPED);

            $this->assertInstanceOf(RedirectResponse::class, $response);
            $this->assertStringEndsWith('/tickets/showTicket/137#timesheet', $response->getTargetUrl());
            $this->assertSame([['notifications.time_logged_error_no_hours', 'error']], $this->notifications, $hours);

            $this->controller()->get(['id' => 137]);
            $this->assertEquals(
                ['kind' => 'TESTING', 'date' => '12/22/2026', 'hours' => $hours, 'description' => 'Typed text'],
                $this->assigned['timesheetValues'],
            );
        }
        $this->assertSame([], $this->logged, 'nothing is saved');

        $this->controller()->get(['id' => 137]);
        $this->assertSame(['', ''], [$this->assigned['timesheetValues']['hours'], $this->assigned['timesheetValues']['description']]);
    }

    public function test_a_decimal_comma_is_saved_as_one(): void
    {
        foreach (['1,5', '1.5', '2', '-1'] as $hours) {
            $this->controller()->post(['hours' => $hours] + self::TYPED);
        }

        $this->assertSame([1.5, 1.5, 2.0, -1.0], array_column($this->logged, 'hours'));
        $this->assertSame('Typed text', $this->logged[0]['description']);
        $this->assertSame([['notifications.time_logged_success', 'success']], array_values(array_unique($this->notifications, SORT_REGULAR)));

        $this->controller()->get(['id' => 137]);
        $this->assertSame('', $this->assigned['timesheetValues']['hours'], 'a saved entry is not filled in again');
    }
}

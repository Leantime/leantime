<?php

namespace Unit\app\Domain\Tickets\Tools;

use Laravel\Mcp\Request;
use Leantime\Domain\Tickets\Services\Tickets;
use Leantime\Domain\Tickets\Tools\BulkAddTasksTool;
use Unit\TestCase;

/**
 * quickAddTicket() reports validation failures as an array; the bulk tool must count those as
 * failures instead of "success" with an array id.
 */
class BulkAddTasksToolTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    public function test_array_results_are_reported_as_failures(): void
    {
        $tickets = $this->make(Tickets::class, [
            'quickAddTicket' => fn ($params) => $params['headline'] === ''
                ? ['status' => 'error', 'message' => 'Headline Missing']
                : 42,
        ]);

        $text = (string) (new BulkAddTasksTool($tickets))->handle(new Request(['tasks' => [
            ['headline' => 'Valid', 'projectId' => 9],
            ['headline' => '', 'projectId' => 9],
        ]]))->content();

        $this->assertStringContainsString('Success: 1, Failed: 1', $text);
        $this->assertStringContainsString('Headline Missing', $text);
    }

    public function test_the_batch_is_held_so_the_team_gets_one_summary(): void
    {
        $held = [];
        $tickets = $this->make(\Leantime\Domain\Tickets\Services\Tickets::class, [
            'quickAddTicket' => function ($params) use (&$held) {
                $held[] = \Leantime\Domain\Notifications\Services\BulkNotifications::isHolding();

                return 7;
            },
        ]);

        (new BulkAddTasksTool($tickets))->handle(new Request(['tasks' => [
            ['headline' => 'One', 'projectId' => 9],
            ['headline' => 'Two', 'projectId' => 9],
        ]]));

        $this->assertSame([true, true], $held, 'each to-do is saved while notifications are held');
        $this->assertFalse(\Leantime\Domain\Notifications\Services\BulkNotifications::isHolding(), 'and only during this call');
    }

    public function test_an_assignee_not_on_the_team_tells_the_ai_how_to_recover(): void
    {
        $tickets = $this->make(Tickets::class, [
            'quickAddTicket' => fn ($params) => $params['headline'] === 'Blocked'
                ? throw new \Leantime\Domain\Tickets\Exceptions\AssigneeCannotSeeProjectException(
                    field: 'editorId', userId: 64, userName: 'Marcel H', projectId: 124, projectName: 'Customer Service',
                    message: "Marcel H can't see the Customer Service project.",
                )
                : 42,
        ]);

        $text = (string) (new BulkAddTasksTool($tickets))->handle(new Request(['tasks' => [
            ['headline' => 'Fine', 'projectId' => 124],
            ['headline' => 'Blocked', 'projectId' => 124, 'editorId' => 64],
        ]]))->content();

        $this->assertStringContainsString('Success: 1, Failed: 1', $text);
        $this->assertStringContainsString('Marcel H (user 64)', $text, 'the AI is told who to add to which team');
        $this->assertStringContainsString('Customer Service (project 124)', $text);
    }

    public function test_an_unexpected_error_is_not_shown_to_the_ai(): void
    {
        $tickets = $this->make(Tickets::class, [
            'quickAddTicket' => fn () => throw new \RuntimeException('SQLSTATE[42S22]: Column not found: secret_column'),
        ]);

        $text = (string) (new BulkAddTasksTool($tickets))->handle(new Request(['tasks' => [
            ['headline' => 'One', 'projectId' => 9],
        ]]))->content();

        $this->assertStringContainsString('Success: 0, Failed: 1', $text);
        $this->assertStringContainsString('Failed to create task', $text);
        $this->assertStringNotContainsString('secret_column', $text, 'internal detail stays out of the answer');
    }
}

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
}

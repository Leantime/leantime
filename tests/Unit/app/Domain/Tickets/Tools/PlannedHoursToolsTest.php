<?php

namespace Unit\app\Domain\Tickets\Tools;

use Laravel\Mcp\Request;
use Leantime\Domain\Tickets\Services\Tickets;
use Leantime\Domain\Tickets\Tools\AddSubtaskTool;
use Leantime\Domain\Tickets\Tools\AddTaskTool;
use Leantime\Domain\Tickets\Tools\BulkAddTasksTool;
use Unit\TestCase;

/**
 * Planned hours reach the service from addTask and bulkAddTasks, and every add tool takes them as
 * a number, so half an hour stays 0.5.
 */
final class PlannedHoursToolsTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    public function test_add_task_and_bulk_add_pass_planned_hours(): void
    {
        $asked = [];
        $tickets = $this->make(Tickets::class, ['quickAddTicket' => function ($params) use (&$asked) {
            $asked[] = $params['planHours'] ?? 'missing';

            return 40 + count($asked);
        }]);

        (new AddTaskTool($tickets))->handle(new Request(['headline' => 'Call the venue', 'projectId' => 3, 'planHours' => 0.5]));
        (new BulkAddTasksTool($tickets))->handle(new Request(['tasks' => [
            ['headline' => 'Draft the agenda', 'projectId' => 3, 'planHours' => 1.25],
            ['headline' => 'Book the room', 'projectId' => 3],
        ]]));

        $this->assertSame([0.5, 1.25, 'missing'], $asked, 'left out, it stays unset');
    }

    public function test_planned_hours_are_a_number_in_every_add_tool(): void
    {
        $tickets = $this->make(Tickets::class);

        foreach ([new AddTaskTool($tickets), new AddSubtaskTool($tickets)] as $tool) {
            $this->assertSame('number', $tool->toArray()['inputSchema']['properties']['planHours']['type'] ?? null, $tool->name());
        }
        $this->assertStringContainsString('planHours', (new BulkAddTasksTool($tickets))->description());
    }
}

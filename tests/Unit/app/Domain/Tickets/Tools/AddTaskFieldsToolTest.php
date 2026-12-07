<?php

namespace Unit\app\Domain\Tickets\Tools;

use Laravel\Mcp\Request;
use Leantime\Domain\Tickets\Services\Tickets;
use Leantime\Domain\Tickets\Tools\AddTaskTool;
use Leantime\Domain\Tickets\Tools\BulkAddTasksTool;
use Unit\TestCase;

/**
 * addTask and bulkAddTasks pass priority and tags on to the service, so a new to-do
 * doesn't need a second editTask call to set them.
 */
class AddTaskFieldsToolTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /** @var list<array<string, mixed>> What the tools asked the service to create. */
    private array $created = [];

    public function test_add_task_passes_priority_and_tags(): void
    {
        (new AddTaskTool($this->tickets()))->handle(new Request([
            'headline' => 'Book the venue', 'projectId' => 9, 'priority' => 2, 'tags' => 'party,venue',
        ]));

        $this->assertSame(2, $this->created[0]['priority']);
        $this->assertSame('party,venue', $this->created[0]['tags']);
    }

    public function test_bulk_add_tasks_passes_priority_and_tags_for_each_task(): void
    {
        (new BulkAddTasksTool($this->tickets()))->handle(new Request(['tasks' => [
            ['headline' => 'Pay rent', 'projectId' => 9, 'priority' => 1, 'tags' => 'bills'],
            ['headline' => 'Water plants', 'projectId' => 9],
        ]]));

        $this->assertSame([1, null], array_column($this->created, 'priority'));
        $this->assertSame(['bills', null], array_column($this->created, 'tags'));
    }

    private function tickets(): Tickets
    {
        return $this->make(Tickets::class, [
            'quickAddTicket' => function ($params) {
                $this->created[] = $params;

                return 42;
            },
        ]);
    }
}

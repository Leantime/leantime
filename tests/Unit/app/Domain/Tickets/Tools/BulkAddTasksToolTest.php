<?php

namespace Unit\app\Domain\Tickets\Tools;

use Laravel\Mcp\Request;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Domain\Tickets\Services\Tickets;
use Leantime\Domain\Tickets\Tools\AddTaskTool;
use Leantime\Domain\Tickets\Tools\BulkAddTasksTool;
use Leantime\Domain\Tickets\Tools\FindTasksTool;
use Unit\TestCase;

/**
 * quickAddTicket() reports validation failures as an array; the bulk tool must count those as
 * failures instead of "success" with an array id.
 */
final class BulkAddTasksToolTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    public function test_array_results_are_reported_as_failures(): void
    {
        $tickets = $this->make(Tickets::class, [
            'quickAddTicket' => fn ($params): array|int => $params['headline'] === ''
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

    public function test_a_project_next_to_the_tasks_is_not_enough(): void
    {
        session(['currentProject' => 3]);
        $tickets = $this->make(Tickets::class, ['quickAddTicket' => \Codeception\Stub\Expected::never()]);

        $text = (string) (new BulkAddTasksTool($tickets))->handle(new Request([
            'projectId' => 15,
            'tasks' => [['headline' => 'One'], ['headline' => 'Two']],
        ]))->content();

        $this->assertStringContainsString('Success: 0, Failed: 2', $text);
        $this->assertStringContainsString('projectId', $text, 'the assistant learns what is missing');
    }

    public function test_a_single_task_without_a_project_is_refused(): void
    {
        session(['currentProject' => 3]);
        $tickets = $this->make(Tickets::class, ['quickAddTicket' => \Codeception\Stub\Expected::never()]);

        foreach ([[], ['projectId' => null], ['projectId' => 0], ['projectId' => 'Website'], ['projectId' => true]] as $project) {
            $response = (new AddTaskTool($tickets))->handle(new Request(['headline' => 'One'] + $project));

            $this->assertTrue($response->isError());
            $this->assertStringContainsString('projectId', (string) $response->content());
        }
    }

    public function test_the_batch_is_held_so_the_team_gets_one_summary(): void
    {
        $held = [];
        $tickets = $this->make(\Leantime\Domain\Tickets\Services\Tickets::class, [
            'quickAddTicket' => function ($params) use (&$held): int {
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

    public function test_a_task_whose_description_is_not_text_fails_alone(): void
    {
        $created = [];
        $tickets = $this->make(Tickets::class, [
            'quickAddTicket' => function ($params) use (&$created) {
                $created[] = $params['headline'];

                return is_string($params['description']) ? 42 : throw new \TypeError('description must be text');
            },
        ]);

        $text = (string) (new BulkAddTasksTool($tickets))->handle(new Request(['tasks' => [
            ['headline' => 'Odd', 'projectId' => 9, 'description' => []],
            ['headline' => 'Fine', 'projectId' => 9, 'description' => 'Notes'],
        ]]))->content();

        $this->assertStringContainsString('Success: 1, Failed: 1', $text, 'the batch goes on');
        $this->assertSame(['Odd', 'Fine'], $created);
    }

    public function test_an_unexpected_error_is_not_shown_to_the_ai(): void
    {
        $tickets = $this->make(Tickets::class, [
            'quickAddTicket' => fn (): never => throw new \RuntimeException('SQLSTATE[42S22]: Column not found: secret_column'),
        ]);

        $text = (string) (new BulkAddTasksTool($tickets))->handle(new Request(['tasks' => [
            ['headline' => 'One', 'projectId' => 9],
        ]]))->content();

        $this->assertStringContainsString('Success: 0, Failed: 1', $text);
        $this->assertStringContainsString('Failed to create task', $text);
        $this->assertStringNotContainsString('secret_column', $text, 'internal detail stays out of the answer');
    }

    public function test_a_refused_task_is_reported_and_the_batch_goes_on(): void
    {
        $created = [];
        $tickets = $this->make(Tickets::class, [
            'quickAddTicket' => function ($params) use (&$created): int {
                if (! is_string($params['tags']) && ! is_array($params['tags'])) {
                    throw new ValidationException(['tags' => ['bad tags']], 'tags must be a comma-separated string or a list of strings.');
                }

                $created[] = $params['headline'];

                return 42;
            },
        ]);

        $text = (string) (new BulkAddTasksTool($tickets))->handle(new Request(['tasks' => [
            ['headline' => 'Bad tags', 'projectId' => 9, 'tags' => 42],
            ['headline' => 'List tags', 'projectId' => 9, 'tags' => ['agent']],
        ]]))->content();

        $this->assertStringContainsString('Success: 1, Failed: 1', $text);
        $this->assertSame(['List tags'], $created);
    }

    public function test_single_and_bulk_creation_forward_tags_priority_and_effort(): void
    {
        $created = [];
        $tickets = $this->make(Tickets::class, [
            'quickAddTicket' => function ($params) use (&$created): int {
                $created[] = $params;

                return 42;
            },
        ]);
        $task = ['headline' => 'Agent task', 'projectId' => 9, 'tags' => 'agent,review', 'priority' => 2, 'storypoints' => 0.5];

        (new AddTaskTool($tickets))->handle(new Request($task));
        (new BulkAddTasksTool($tickets))->handle(new Request(['tasks' => [$task]]));

        foreach ($created as $params) {
            $this->assertSame('agent,review', $params['tags']);
            $this->assertSame(2, $params['priority']);
            $this->assertSame(0.5, $params['storypoints']);
        }
        $this->assertCount(2, $created);
    }

    public function test_creation_forwards_collaborators_and_the_description_as_given(): void
    {
        $created = [];
        $tickets = $this->make(Tickets::class, [
            'quickAddTicket' => function ($params) use (&$created): int {
                $created[] = $params;

                return 42;
            },
        ]);
        $task = ['headline' => 'From the meeting', 'projectId' => 9, 'collaborators' => [5, 6], 'description' => "Agenda:\n- budget\n- hiring"];

        (new AddTaskTool($tickets))->handle(new Request($task));
        (new BulkAddTasksTool($tickets))->handle(new Request(['tasks' => [$task]]));

        $this->assertCount(2, $created);
        foreach ($created as $params) {
            $this->assertSame([5, 6], $params['collaborators']);
            // Line breaks are kept by quickAddTicket() itself, for JSON-RPC callers too.
            $this->assertSame("Agenda:\n- budget\n- hiring", $params['description']);
        }
    }

    public function test_bulk_creation_passes_each_milestone_field_name_on(): void
    {
        $created = [];
        $tickets = $this->make(Tickets::class, [
            'quickAddTicket' => function ($params) use (&$created): int {
                $created[] = $params;

                return 42;
            },
        ]);

        (new BulkAddTasksTool($tickets))->handle(new Request(['tasks' => [
            ['headline' => 'A', 'projectId' => 9, 'milestone' => 786],
            ['headline' => 'B', 'projectId' => 9, 'milestoneId' => 12],
            ['headline' => 'C', 'projectId' => 9, 'milestoneid' => 5],
        ]]));

        $this->assertSame(786, $created[0]['milestone']);
        $this->assertSame(12, $created[1]['milestoneId']);
        $this->assertSame(5, $created[2]['milestoneid']);
    }

    public function test_find_tasks_passes_tags_and_open_status_to_service(): void
    {
        $criteria = null;
        $tickets = $this->make(Tickets::class, [
            'getAll' => function ($filters, $limit) use (&$criteria): array {
                $criteria = $filters;

                return [];
            },
        ]);

        (new FindTasksTool($tickets))->handle(new Request(['tags' => 'Agent', 'status' => 'open']));

        $this->assertSame('Agent', $criteria['tags']);
        $this->assertSame('NOT_DONE', $criteria['statusType']);
    }
}

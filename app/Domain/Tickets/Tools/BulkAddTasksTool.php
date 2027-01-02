<?php

namespace Leantime\Domain\Tickets\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Domain\Tickets\Services\Tickets;

/**
 * Create multiple tasks in a single operation.
 */
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsOpenWorld(true)]
class BulkAddTasksTool extends Tool
{
    public function __construct(
        private readonly Tickets $ticketsService,
    ) {}

    /**
     * Get the tool name.
     */
    public function name(): string
    {
        return 'bulkAddTasks';
    }

    /**
     * Get the tool's display title.
     */
    public function title(): string
    {
        return 'Bulk Add Tasks';
    }

    /**
     * Get the tool description.
     */
    public function description(): string
    {
        return 'Adds several tasks in one operation. Use this whenever you add more than one task, and put all of them in one call: the project team then gets one summary ("Ada added 20 open to-dos to Website Redesign") instead of a notification per task. '.
            'Required fields for each task: headline, projectId (in the task itself, not next to tasks; a task without it is not added). Optional fields: description (HTML, or plain text: line breaks and "- " bullet lines are kept), tags (comma-separated, or a list of strings), priority, storypoints (effort), planHours (planned hours, for example 0.5), editorId, collaborators (array of user IDs), userId, dateToFinish (YYYY-MM-DD is that day in the user\'s timezone), status, sprint, editFrom, editTo, milestone (milestoneId and milestoneid work too).'.
            ' The assignee (editorId) and collaborators must be on the project team: pick them with getUsersAssignedToProject.';
    }

    /**
     * Define the tool input schema.
     *
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'tasks' => $schema->array()->items($schema->object())
                ->description('Array of task objects. Each must contain headline and projectId.')
                ->required(),
        ];
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $tickets = [];
        foreach ((array) ($request->all()['tasks'] ?? []) as $taskData) {
            $taskData = is_array($taskData) ? $taskData : [];
            $tickets[] = [
                'headline' => $taskData['headline'] ?? '',
                // As given: a value that isn't text is refused for this task alone (see bulkAddTickets()).
                'description' => $taskData['description'] ?? '',
                'tags' => $taskData['tags'] ?? '',
                'collaborators' => $taskData['collaborators'] ?? [],
                'priority' => $taskData['priority'] ?? null,
                'storypoints' => $taskData['storypoints'] ?? null,
                'planHours' => $taskData['planHours'] ?? null,
                'projectId' => $taskData['projectId'] ?? null,
                'editorId' => $taskData['editorId'] ?? null,
                'userId' => $taskData['userId'] ?? null,
                'dateToFinish' => $taskData['dateToFinish'] ?? null,
                'status' => $taskData['status'] ?? null,
                'sprint' => $taskData['sprint'] ?? null,
                'editFrom' => $taskData['editFrom'] ?? null,
                'editTo' => $taskData['editTo'] ?? null,
                'milestone' => $taskData['milestone'] ?? null,
                'milestoneId' => $taskData['milestoneId'] ?? null,
                'milestoneid' => $taskData['milestoneid'] ?? null,
                'type' => 'task',
                'origin' => 'mcp',
            ];
        }

        // One summary per project for the batch, not a notification per to-do (see bulkAddTickets()).
        $results = $this->ticketsService->bulkAddTickets($tickets);

        $successCount = count(array_filter($results, fn (array $result): bool => $result['status'] === 'success'));
        $results = array_map(fn (array $result): array => $result['status'] === 'success' ? $result : [
            'headline' => $result['headline'] !== '' ? $result['headline'] : 'Unknown',
            'status' => 'error',
            'message' => ToolErrorMessage::text($result['message'] !== '' ? $result['message'] : 'Failed to create task', $result['notOnTeam'] ?? null),
        ], $results);
        $failureCount = count($results) - $successCount;

        return Response::text(
            "Bulk task creation completed. Success: {$successCount}, Failed: {$failureCount}\n\n".
            Str::toMarkdown($results)
        );
    }
}

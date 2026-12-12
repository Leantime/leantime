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
use Leantime\Core\Exceptions\Contracts\LeantimeExceptionInterface;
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
        private Tickets $ticketsService,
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
        return 'Adds multiple tasks in a single operation. Required fields for each task: headline, projectId. Optional fields: description (HTML, or plain text: line breaks and "- " bullet lines are kept), tags (comma-separated, or a list of strings), priority, storypoints (effort), editorId, collaborators (array of user IDs), userId, dateToFinish, status, sprint, editFrom, editTo, milestone.'.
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
        $arguments = $request->all();

        $tasks = ($arguments['tasks'] ?? []);
        $results = [];
        $successCount = 0;
        $failureCount = 0;

        foreach ($tasks as $taskData) {
            try {
                $params = [
                    'headline' => $taskData['headline'] ?? '',
                    'description' => (string) ($taskData['description'] ?? ''),
                    'tags' => $taskData['tags'] ?? '',
                    'collaborators' => $taskData['collaborators'] ?? [],
                    'priority' => $taskData['priority'] ?? null,
                    'storypoints' => $taskData['storypoints'] ?? null,
                    'projectId' => $taskData['projectId'] ?? null,
                    'editorId' => $taskData['editorId'] ?? null,
                    'userId' => $taskData['userId'] ?? null,
                    'dateToFinish' => $taskData['dateToFinish'] ?? null,
                    'status' => $taskData['status'] ?? null,
                    'sprint' => $taskData['sprint'] ?? null,
                    'editFrom' => $taskData['editFrom'] ?? null,
                    'editTo' => $taskData['editTo'] ?? null,
                    'milestone' => $taskData['milestone'] ?? null,
                    'type' => 'task',
                ];

                $params['origin'] = 'mcp';
                $result = $this->ticketsService->quickAddTicket($params);

                // quickAddTicket() reports a validation failure (e.g. missing headline) as an array.
                if (is_array($result)) {
                    $failureCount++;
                    $results[] = ['headline' => $taskData['headline'] ?? 'Unknown', 'status' => 'error', 'message' => (string) ($result['message'] ?? $result['msg'] ?? 'Failed to create task')];
                } elseif ($result) {
                    $successCount++;
                    $results[] = ['headline' => $taskData['headline'], 'status' => 'success', 'id' => $result];
                } else {
                    $failureCount++;
                    $results[] = ['headline' => $taskData['headline'], 'status' => 'error', 'message' => 'Failed to create task'];
                }
            } catch (LeantimeExceptionInterface $e) {
                $failureCount++;
                $results[] = ['headline' => $taskData['headline'] ?? 'Unknown', 'status' => 'error', 'message' => ToolErrorMessage::for($e)];
            } catch (\Exception $e) {
                $failureCount++;
                $results[] = ['headline' => $taskData['headline'] ?? 'Unknown', 'status' => 'error', 'message' => $e->getMessage()];
            }
        }

        return Response::text(
            "Bulk task creation completed. Success: {$successCount}, Failed: {$failureCount}\n\n".
            Str::toMarkdown($results)
        );
    }
}

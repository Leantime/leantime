<?php

namespace Leantime\Domain\Tickets\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Leantime\Core\Exceptions\Contracts\LeantimeExceptionInterface;
use Leantime\Domain\Notifications\Services\BulkNotifications;
use Leantime\Domain\Tickets\Services\Tickets;

/**
 * Create multiple tasks in a single operation.
 */
#[IsDestructive(false)]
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
        return 'Adds several tasks in one operation. Use this whenever you add more than one task, and put all of them in one call: the project team then gets one summary ("Ada added 20 open to-dos to Website Redesign") instead of a notification per task. '.
            'Expects an array of task data where each element contains the same fields as addTicket. Required fields for each ticket: headline, projectId. Optional fields: description, editorId, userId, dateToFinish, status, sprint, editFrom, editTo, milestone.'.
            ' The assignee (editorId) must be on the project team: pick one with getUsersAssignedToProject.';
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
        // One summary per project for the batch ("Ada added 20 open to-dos to …"), not a
        // notification per to-do. Only this call is held; nothing else changes.
        return (new BulkNotifications)->hold(fn () => $this->addTasks($request), BulkNotifications::ADDED);
    }

    /**
     * Adds the tasks of the request and says how it went.
     */
    private function addTasks(Request $request): Response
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
                    'description' => $taskData['description'] ?? '',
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

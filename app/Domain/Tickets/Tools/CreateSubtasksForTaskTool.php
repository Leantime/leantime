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
 * Create multiple subtasks for a parent task.
 */
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsOpenWorld(true)]
class CreateSubtasksForTaskTool extends Tool
{
    public function __construct(
        private readonly Tickets $ticketsService,
    ) {}

    /**
     * Get the tool name.
     */
    public function name(): string
    {
        return 'createSubtasksForTask';
    }

    /**
     * Get the tool's display title.
     */
    public function title(): string
    {
        return 'Create Subtasks For Task';
    }

    /**
     * Get the tool description.
     */
    public function description(): string
    {
        return 'Creates multiple subtasks for a parent task in a single operation. This is useful for breaking down a large task into smaller components. Optionally schedules these subtasks with editFrom/editTo dates. Expects a parent task ID and an array of subtask definitions.';
    }

    /**
     * Define the tool input schema.
     *
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'parentTaskId' => $schema->integer()
                ->description('ID of the parent task. The subtasks go in its project, sprint and milestone.')
                ->required(),
            'subtasks' => $schema->array()->items($schema->object())
                ->description('Array of subtask objects. Each needs headline. Optional: description, status (id, name or type: new/inprogress/done; defaults to the project NEW status), editorId (assignee on the project team; defaults to you), editFrom, editTo, dateToFinish (all ISO8601), priority (1=Critical to 5=Lowest), planHours, effort (1=XS to 13=XXL).')
                ->required(),
        ];
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $arguments = $request->all();

        $parentTaskId = (int) ($arguments['parentTaskId'] ?? 0);
        $subtasks = ($arguments['subtasks'] ?? []);

        $results = [];
        $successCount = 0;
        $failureCount = 0;

        foreach ($subtasks as $subtaskData) {
            $headline = (string) ($subtaskData['headline'] ?? 'Unknown');

            try {
                $result = $this->ticketsService->addSubtask($parentTaskId, SubtaskValues::from((array) $subtaskData));
            } catch (LeantimeExceptionInterface $e) {
                $failureCount++;
                $results[] = ['headline' => $headline, 'status' => 'error', 'message' => ToolErrorMessage::for($e)];

                continue;
            }

            if ($result === false) {
                $failureCount++;
                $results[] = ['headline' => $headline, 'status' => 'error', 'message' => 'The parent task could not be found, or the subtask could not be saved.'];
            } else {
                $successCount++;
                $results[] = ['headline' => $headline, 'status' => 'success', 'id' => $result];
            }
        }

        return Response::text(
            "Subtask creation completed. Success: {$successCount}, Failed: {$failureCount}\n\n".
            Str::toMarkdown($results)
        );
    }
}

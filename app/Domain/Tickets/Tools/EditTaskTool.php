<?php

namespace Leantime\Domain\Tickets\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Core\Exceptions\Contracts\LeantimeExceptionInterface;
use Leantime\Domain\Tickets\Services\Tickets;

/**
 * Update an existing task.
 */
#[IsReadOnly(false)]
#[IsDestructive(true)]
#[IsIdempotent]
#[IsOpenWorld(true)]
class EditTaskTool extends Tool
{
    public function __construct(
        private readonly Tickets $ticketsService,
    ) {}

    /**
     * Get the tool name.
     */
    public function name(): string
    {
        return 'editTask';
    }

    /**
     * Get the tool's display title.
     */
    public function title(): string
    {
        return 'Edit Task';
    }

    /**
     * Get the tool description.
     */
    public function description(): string
    {
        return 'Updates an existing task as defined by the `id` parameter and using an array `params` where the key is the column name and the value is the value that it should be updated to. The description takes HTML, or plain text whose line breaks and "- " bullet lines are kept. Dates need to be provided as iso8601 strings (example: 2024-04-30T15:00:00-04:00). Commonly updated fields are: headline, type, description, projectId, status (a status id from the getStatusLabels tool, a status name, or a status type: new, inprogress, done), dependingTicketId (parent task; omitted fields are never changed), storypoints (often called effort), dateToFinish (due date), planHours, sprint (sprint ID), milestoneid (milestone ID from findMilestones; milestoneId and milestone work too, 0 for none). Due dates should not be used as a form of timeboxing since they may represent client due dates. Instead use editFrom and editTo dates to schedule a task for a specific user. editorId (assignee) and collaborators (user ids) must be on the project team: pick them with getUsersAssignedToProject. Send editorId 0 to unassign. To add or remove tags, use changeTaskTags: a tags value here replaces the whole list.';
    }

    /**
     * Define the tool input schema.
     *
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()
                ->description('ID of the task to update.')
                ->required(),
            'params' => $schema->object()
                ->description('Key-value pairs of fields to update. Example: {"headline": "New title", "status": 3}')
                ->required(),
        ];
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $arguments = $request->all();

        $id = (int) ($arguments['id'] ?? 0);
        $params = ($arguments['params'] ?? null);

        if (is_array($params) && $params !== [] && isset($params[0]) && is_array($params[0])) {
            $params = $params[0];
        }

        if (! is_array($params)) {
            return Response::error('The params parameter is not a valid object. Provide key-value pairs.');
        }

        // patchTicket() reports a missing/inaccessible task, a denied edit, an invalid status or
        // a patch with no known field as an error instead of a bare false (#3704).
        try {
            $ignoredFields = $this->ticketsService->getIgnoredPatchFields($params);
            $updated = $this->ticketsService->patchTicket($id, $params);
        } catch (LeantimeExceptionInterface $e) {
            return Response::error(ToolErrorMessage::for($e));
        }

        if (! $updated) {
            return Response::error('Failed to update task.');
        }

        if ($ignoredFields !== []) {
            return Response::text('Task updated. Ignored unknown fields: '.implode(', ', $ignoredFields).'.');
        }

        return Response::text('Task updated successfully.');
    }
}

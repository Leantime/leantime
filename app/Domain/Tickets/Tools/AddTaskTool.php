<?php

namespace Leantime\Domain\Tickets\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Core\Exceptions\Contracts\LeantimeExceptionInterface;
use Leantime\Domain\Tickets\Services\Tickets;

/**
 * Create a new task.
 */
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsOpenWorld(true)]
class AddTaskTool extends Tool
{
    public function __construct(
        private readonly Tickets $ticketsService,
    ) {}

    /**
     * Get the tool name.
     */
    public function name(): string
    {
        return 'addTask';
    }

    /**
     * Get the tool's display title.
     */
    public function title(): string
    {
        return 'Add Task';
    }

    /**
     * Get the tool description.
     */
    public function description(): string
    {
        return 'Adds one new task quickly based on the provided parameters. To add more than one task, use bulkAddTasks with all of them in one call instead: the project team gets one summary rather than a notification per task.'.
            ' The assignee (editorId) must be on the project team: pick one with getUsersAssignedToProject. Leave editorId out to assign the task to yourself.';
    }

    /**
     * Define the tool input schema.
     *
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'headline' => $schema->string()
                ->description('Title of the task.')
                ->required(),
            'description' => $schema->string()
                ->description('Task description: HTML, or plain text (line breaks and "- " bullet lines are kept).'),
            'tags' => $schema->string()
                ->description('Comma-separated tags, like "agent,urgent".'),
            'collaborators' => $schema->array()->items($schema->integer())
                ->description('User IDs of collaborators. Like the assignee, they must be on the project team (see getUsersAssignedToProject).'),
            'priority' => $schema->integer()
                ->description('Priority (1 is highest, 5 is lowest).'),
            'storypoints' => $schema->number()
                ->description('Effort in story points.'),
            'planHours' => $schema->number()
                ->description('Planned hours, for example 0.5 for 30 minutes.'),
            'projectId' => $schema->integer()
                ->description('ID of the project to add the task to.')
                ->required(),
            'editorId' => $schema->integer()
                ->description('Assigned user ID. Must be on the project team (see getUsersAssignedToProject).'),
            'userId' => $schema->integer()
                ->description('Creator user ID.'),
            'dateToFinish' => $schema->string()
                ->description('Due date: YYYY-MM-DD (that day in the user\'s timezone) or an ISO8601 date and time.'),
            'status' => $schema->union(['integer', 'string'])
                ->description('Status id (see getStatusLabels), status name ("New") or status type (new, inprogress, done). Defaults to the project\'s NEW status.'),
            'sprint' => $schema->integer()
                ->description('Sprint ID.'),
            'editFrom' => $schema->string()
                ->description('Scheduled start date in ISO8601 format.'),
            'editTo' => $schema->string()
                ->description('Scheduled end date in ISO8601 format.'),
            'milestone' => $schema->integer()
                ->description('Milestone ID.'),
        ];
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $arguments = $request->all();

        // quickAddTicket() falls back on the project the person has open, which the assistant can't see.
        if (filter_var($arguments['projectId'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            return Response::error('projectId must be the ID of the project to add the task to.');
        }

        $params = [
            'headline' => $arguments['headline'],
            'description' => (string) ($arguments['description'] ?? ''),
            'tags' => ($arguments['tags'] ?? ''),
            'collaborators' => ($arguments['collaborators'] ?? []),
            'priority' => ($arguments['priority'] ?? null),
            'storypoints' => ($arguments['storypoints'] ?? null),
            'planHours' => ($arguments['planHours'] ?? null),
            'projectId' => $arguments['projectId'],
            'editorId' => ($arguments['editorId'] ?? null),
            'userId' => ($arguments['userId'] ?? null),
            'dateToFinish' => ($arguments['dateToFinish'] ?? null),
            'status' => ($arguments['status'] ?? null),
            'sprint' => ($arguments['sprint'] ?? null),
            'editFrom' => ($arguments['editFrom'] ?? null),
            'editTo' => ($arguments['editTo'] ?? null),
            'milestone' => ($arguments['milestone'] ?? null),
            'type' => 'task',
        ];

        try {
            $params['origin'] = 'mcp';
            $result = $this->ticketsService->quickAddTicket($params);
        } catch (LeantimeExceptionInterface $e) {
            return Response::error(ToolErrorMessage::for($e));
        }

        if (is_array($result)) {
            return Response::error((string) ($result['message'] ?? $result['msg'] ?? 'Failed to create the task.'));
        }

        if ($result) {
            return Response::text("Task created successfully. ID: {$result}");
        }

        return Response::error('Failed to create task.');
    }
}

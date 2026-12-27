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
 * Create a subtask for an existing task.
 */
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsOpenWorld(true)]
class AddSubtaskTool extends Tool
{
    public function __construct(
        private readonly Tickets $ticketsService,
    ) {}

    /**
     * Get the tool name.
     */
    public function name(): string
    {
        return 'addSubtask';
    }

    /**
     * Get the tool's display title.
     */
    public function title(): string
    {
        return 'Add Subtask';
    }

    /**
     * Get the tool description.
     */
    public function description(): string
    {
        return 'Creates a new subtask of another existing task. Tool to break down large tasks into smaller elements.';
    }

    /**
     * Define the tool input schema.
     *
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'parentTicket' => $schema->integer()
                ->description('ID of the parent ticket. The subtask goes in its project, sprint and milestone.')
                ->required(),
            'headline' => $schema->string()
                ->description('Title of the subtask.')
                ->required(),
            'description' => $schema->string()
                ->description('Subtask description: HTML, or plain text (line breaks and "- " bullet lines are kept).'),
            'editorId' => $schema->integer()
                ->description('Assigned user ID. Must be on the project team (see getUsersAssignedToProject). Leave it out to assign the subtask to yourself.'),
            'dateToFinish' => $schema->string()
                ->description('Due date in ISO8601 format.'),
            'status' => $schema->union(['integer', 'string'])
                ->description('Status id (see getStatusLabels), status name ("New") or status type (new, inprogress, done). Defaults to the project\'s NEW status.'),
            'editFrom' => $schema->string()
                ->description('Scheduled start date in ISO8601 format.'),
            'editTo' => $schema->string()
                ->description('Scheduled end date in ISO8601 format.'),
            'effort' => $schema->integer()
                ->description('Effort T-shirt size: 1=XS, 2=S, 3=M, 5=L, 8=XL, 13=XXL.'),
            'planHours' => $schema->number()
                ->description('Planned hours for this subtask, for example 0.5 for 30 minutes.'),
            'priority' => $schema->integer()
                ->description('Priority: 1=Critical, 2=High, 3=Medium, 4=Low, 5=Lowest.'),
        ];
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $arguments = $request->all();

        try {
            $result = $this->ticketsService->addSubtask((int) ($arguments['parentTicket'] ?? 0), SubtaskValues::from($arguments));
        } catch (LeantimeExceptionInterface $e) {
            return Response::error(ToolErrorMessage::for($e));
        }

        if ($result === false) {
            return Response::error('The parent task could not be found, or the subtask could not be saved.');
        }

        return Response::text("Subtask created successfully. ID: {$result}");
    }
}

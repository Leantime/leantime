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
 * When an assistant is asked to delete a to-do, the to-do is archived instead, and the reply says
 * so: it can be restored, and deleting for good is done by a person in Leantime itself (Gloria,
 * 2026-12-15). Wraps Tickets::archiveTicket().
 */
#[IsReadOnly(false)]
#[IsDestructive(true)]
#[IsIdempotent]
#[IsOpenWorld(true)]
class DeleteTaskTool extends Tool
{
    public function __construct(
        private readonly Tickets $ticketsService,
    ) {}

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()
                ->description('ID of the to-do.')
                ->required(),
        ];
    }

    public function name(): string
    {
        return 'deleteTask';
    }

    public function title(): string
    {
        return 'Delete Task';
    }

    public function description(): string
    {
        return 'Archives the to-do instead of deleting it: assistants can\'t delete to-dos for good. '
            .'The to-do gets the Archived status, which takes it off boards and to-do lists, keeps its time entries and comments, and can be restored. '
            .'Deleting a to-do for good is done by a person in Leantime itself.';
    }

    /**
     * Handle the tool request: archives the to-do, and says so.
     */
    public function handle(Request $request): Response
    {
        $id = filter_var($request->get('id'), FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);
        if (is_bool($request->get('id')) || $id === null || $id <= 0) {
            return Response::error('Give id: the to-do\'s ID.');
        }

        try {
            $headline = $this->ticketsService->archiveTicket($id);
        } catch (LeantimeExceptionInterface $e) {
            return Response::error(ToolErrorMessage::for($e));
        }

        return $headline === false
            ? Response::error('The to-do could not be archived.')
            : Response::text(TaskArchiveText::archived($id, $headline));
    }
}

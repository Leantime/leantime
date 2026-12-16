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
 * Archives a to-do: it leaves the boards and lists but is kept, with its time and comments.
 * Wraps Tickets::archiveTicket().
 */
#[IsReadOnly(false)]
#[IsDestructive(true)]
#[IsIdempotent]
#[IsOpenWorld(true)]
class ArchiveTaskTool extends Tool
{
    public function __construct(
        private Tickets $ticketsService,
    ) {}

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()
                ->description('ID of the to-do to archive.')
                ->required(),
        ];
    }

    public function name(): string
    {
        return 'archiveTask';
    }

    public function title(): string
    {
        return 'Archive Task';
    }

    public function description(): string
    {
        return 'Archives a to-do: it gets the Archived status, which takes it off boards and to-do lists, and keeps its time entries and comments. '
            .'An archived to-do can be restored with the status it had before.';
    }

    /**
     * Handle the tool request.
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

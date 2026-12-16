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
#[IsOpenWorld(false)]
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
        return 'Archives a to-do: it is hidden from boards and lists and keeps its time entries and comments. '
            .'An archived to-do can be restored with the status it had before.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $id = (int) $request->get('id');

        try {
            $headline = $this->ticketsService->archiveTicket($id);
        } catch (LeantimeExceptionInterface $e) {
            return Response::error(ToolErrorMessage::for($e));
        }

        return Response::text(TaskArchiveText::archived($id, $headline));
    }
}

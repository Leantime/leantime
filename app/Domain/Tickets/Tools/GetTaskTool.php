<?php

namespace Leantime\Domain\Tickets\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Domain\Tickets\Services\Tickets;
use Leantime\Domain\Tickets\Support\TicketFormatter;

/**
 * Get a single task by ID.
 */
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class GetTaskTool extends Tool
{
    public function __construct(
        private Tickets $ticketsService,
    ) {}

    /**
     * Get the tool name.
     */
    public function name(): string
    {
        return 'getTicket';
    }

    /**
     * Get the tool's display title.
     */
    public function title(): string
    {
        return 'Get Task';
    }

    /**
     * Get the tool description.
     */
    public function description(): string
    {
        return 'Gets one individual task by task id. If the user is not allowed to see the task, false is returned. Dates are returned as ISO 8601 with an offset, in the person\'s timezone (example: 2026-11-30T09:00:00-05:00). A due date set as a plain calendar day has no time or offset (example: 2026-11-30): it is due that day wherever the person is, so don\'t convert it.';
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
                ->description('ID of the task to retrieve.')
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
        $ticket = $this->ticketsService->getTicket($id);

        if ($ticket) {
            $formatter = new TicketFormatter($ticket, statusLabels: $this->ticketsService->getStatusLabels((int) $ticket->projectId));

            return Response::text($formatter->format());
        }

        return Response::error("Could not find task with id {$id}");
    }
}

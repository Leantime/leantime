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
 * Wraps Tickets::patchTicket() with the Archived status.
 */
#[IsReadOnly(false)]
#[IsDestructive(true)]
#[IsIdempotent]
#[IsOpenWorld(false)]
class ArchiveTaskTool extends Tool
{
    /** The Archived status every project has (it can't be removed). */
    private const ARCHIVED = -1;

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
        return 'Archives a to-do: it disappears from boards and lists but is kept, with its time entries and comments. '
            .'Prefer this to deleteTask for a to-do that is no longer needed. To bring it back, set another status with editTask.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        try {
            $archived = $this->ticketsService->patchTicket((int) $request->get('id'), ['status' => self::ARCHIVED]);
        } catch (LeantimeExceptionInterface $e) {
            return Response::error(ToolErrorMessage::for($e));
        }

        return $archived
            ? Response::text('To-do archived.')
            : Response::error('The to-do could not be archived.');
    }
}

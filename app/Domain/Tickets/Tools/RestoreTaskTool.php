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
 * Brings an archived to-do back with the status it had before. Wraps Tickets::restoreTicket().
 */
#[IsReadOnly(false)]
#[IsDestructive(true)]
#[IsOpenWorld(true)]
class RestoreTaskTool extends Tool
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
                ->description('ID of the archived to-do.')
                ->required(),
        ];
    }

    public function name(): string
    {
        return 'restoreTask';
    }

    public function title(): string
    {
        return 'Restore Task';
    }

    public function description(): string
    {
        return 'Brings back an archived to-do with the newest status Leantime recorded for it before it was archived, '
            .'or the project\'s New status when there is none or it no longer exists.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $id = filter_var($request->get('id'), FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);
        if (is_bool($request->get('id')) || $id === null || $id <= 0) {
            return Response::error('Give id: the archived to-do\'s ID.');
        }

        try {
            $restored = $this->ticketsService->restoreTicket($id);
        } catch (LeantimeExceptionInterface $e) {
            return Response::error(ToolErrorMessage::for($e));
        }

        return $restored === false
            ? Response::error('The to-do could not be restored.')
            : Response::text(TaskArchiveText::restored($id, $restored['headline'], $restored['statusName']));
    }
}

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
use Leantime\Core\Language;
use Leantime\Domain\Tickets\Services\Tickets;

/**
 * Deletes a to-do for good. Wraps Tickets::delete(), which refuses a to-do with logged time.
 */
#[IsReadOnly(false)]
#[IsDestructive(true)]
#[IsOpenWorld(false)]
class DeleteTaskTool extends Tool
{
    public function __construct(
        private Tickets $ticketsService,
        private Language $language,
    ) {}

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()
                ->description('ID of the to-do to delete.')
                ->required(),
            // Optional in the schema, so a call without it reaches handle() and gets the "ask first" answer.
            'confirm' => $schema->boolean()
                ->description('Must be true to delete. Set it only after the person has confirmed they want this to-do deleted.'),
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
        return 'Deletes a to-do for good; it can\'t be undone. Use it for a to-do created by mistake. '
            .'Before calling, show the person which to-do it is and ask them to confirm, then pass confirm: true. '
            .'For a to-do that is just no longer needed, use archiveTask instead. A to-do with logged time can\'t be deleted, only archived.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        if ($request->get('confirm') !== true) {
            return Response::error('Nothing was deleted. Ask the person to confirm, then call deleteTask again with confirm: true.');
        }

        try {
            $result = $this->ticketsService->delete((int) $request->get('id'));
        } catch (LeantimeExceptionInterface $e) {
            return Response::error(ToolErrorMessage::for($e));
        }

        if ($result === true) {
            return Response::text('To-do deleted.');
        }

        return Response::error(is_array($result) && isset($result['msg'])
            ? (string) $this->language->__($result['msg'])
            : 'The to-do could not be deleted.');
    }
}

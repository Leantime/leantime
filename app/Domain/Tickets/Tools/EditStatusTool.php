<?php

namespace Leantime\Domain\Tickets\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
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
 * Shows, hides or moves one of a project's to-do statuses on the board. Wraps
 * Tickets::editStatusLabel().
 */
#[IsReadOnly(false)]
#[IsDestructive(true)]
#[IsIdempotent(true)]
#[IsOpenWorld(false)]
class EditStatusTool extends Tool
{
    public function __construct(
        private readonly Tickets $ticketsService,
    ) {}

    /**
     * Get the tool name.
     */
    public function name(): string
    {
        return 'editStatus';
    }

    /**
     * Get the tool's display title.
     */
    public function title(): string
    {
        return 'Edit Status';
    }

    /**
     * Get the tool description.
     */
    public function description(): string
    {
        return 'Shows or hides one of a project\'s to-do statuses on the kanban board, or moves it: after another status, or first. Nothing is deleted. To-dos in a hidden status keep it but don\'t show on the board. The board keeps at least one status, and Archived stays last and can\'t be changed. Find status IDs with getStatusLabels; renameStatus changes a name. Needs the right to edit projects. Returns the project\'s statuses in board order.';
    }

    /**
     * Define the tool input schema.
     *
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'projectId' => $schema->integer()
                ->description('The project the status belongs to.')
                ->required(),
            'statusId' => $schema->integer()
                ->description('The status to change, from getStatusLabels.')
                ->required(),
            'showOnBoard' => $schema->boolean()
                ->description('Whether it is a column on the kanban board. Leave out to keep it as it is.'),
            'afterStatusId' => $schema->integer()
                ->description('Move it to just after this status. Leave out to keep its place.'),
            'first' => $schema->boolean()
                ->description('Move it before all other statuses. Not together with afterStatusId.'),
        ];
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        // A project id that isn't a whole number is 0, which the service refuses.
        $projectId = filter_var($request->get('projectId'), FILTER_VALIDATE_INT) ?: 0;
        // Ids are passed as given (as text), so the service refuses "not-a-status" or 2.5 instead
        // of changing status 0 (Done) or 2.
        $statusId = self::asGiven($request->get('statusId'));
        $after = $request->get('afterStatusId');
        $afterStatusId = $after === null ? null : self::asGiven($after);
        $showOnBoard = $request->get('showOnBoard');

        try {
            $statuses = $this->ticketsService->editStatusLabel(
                $projectId,
                $statusId,
                // "false" or 0 means false; a value that isn't a yes or no leaves it as it is.
                $showOnBoard === null ? null : filter_var($showOnBoard, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE),
                $afterStatusId,
                filter_var($request->get('first', false), FILTER_VALIDATE_BOOLEAN),
            );
        } catch (LeantimeExceptionInterface $e) {
            return Response::error($e->getClientMessage());
        }

        $lines = array_map(
            fn (array $status): string => '- '.Str::sanitizeForLLM($status['name'], true)." (ID {$status['id']}, ".Str::sanitizeForLLM($status['statusType'], true).')'.($status['showOnBoard'] ? '' : ', not on the board'),
            $statuses,
        );

        return Response::text("Updated status {$statusId} in project #{$projectId}. Its statuses in board order:\n".implode("\n", $lines));
    }

    /**
     * A scalar id as text, for the service to read as a whole number; anything else as empty text.
     */
    private static function asGiven(mixed $value): string
    {
        return is_scalar($value) && ! is_bool($value) ? trim((string) $value) : '';
    }
}

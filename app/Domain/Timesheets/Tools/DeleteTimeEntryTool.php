<?php

namespace Leantime\Domain\Timesheets\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Core\Exceptions\Contracts\LeantimeExceptionInterface;
use Leantime\Domain\Timesheets\Services\Timesheets;

/**
 * Deletes a time entry that isn't invoiced or paid. Wraps Timesheets::deleteTime().
 */
#[IsReadOnly(false)]
#[IsDestructive(true)]
#[IsOpenWorld(false)]
class DeleteTimeEntryTool extends Tool
{
    public function __construct(
        private readonly Timesheets $timesheetsService,
    ) {}

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()
                ->description('ID of the time entry to delete.')
                ->required(),
            'confirm' => $schema->boolean()
                ->description('Whether the person has confirmed deleting this time entry. Without true, nothing is deleted.'),
        ];
    }

    public function name(): string
    {
        return 'deleteTimeEntry';
    }

    public function title(): string
    {
        return 'Delete Time Entry';
    }

    public function description(): string
    {
        return 'Deletes a time entry for good; it can\'t be undone. Nothing is deleted without confirm: true. Invoiced or paid entries aren\'t deleted. Your own entries can be deleted, and anyone\'s with the right to manage timesheets.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $id = filter_var($request->get('id'), FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);
        if ($id === null || $id <= 0) {
            return Response::error('Give id: the time entry to delete. getTimeEntries lists them.');
        }

        if ($request->get('confirm') !== true) {
            return Response::error('Nothing was deleted. Ask the person to confirm, then call deleteTimeEntry again with confirm: true.');
        }

        try {
            $deleted = $this->timesheetsService->deleteTime($id, keepInvoiced: true);
        } catch (LeantimeExceptionInterface $e) {
            return Response::error($e->getClientMessage());
        }

        return $deleted
            ? Response::text("Deleted time entry #{$id}.")
            : Response::error('There is no time entry with that ID, or you can\'t delete it.');
    }
}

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
 * Changes some of a time entry. Wraps Timesheets::patchTime().
 */
#[IsReadOnly(false)]
#[IsDestructive(true)]
#[IsOpenWorld(false)]
class EditTimeEntryTool extends Tool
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
                ->description('ID of the time entry.')
                ->required(),
            'hours' => $schema->number()
                ->description('The hours, replacing the old number (more than 0, at most 24).'),
            'date' => $schema->string()
                ->description('The day the time was worked, YYYY-MM-DD.'),
            'kind' => $schema->string()
                ->enum(array_keys($this->timesheetsService->getLoggableHourTypes()))
                ->description('Type of work.'),
            'description' => $schema->string()
                ->description('What was done. Replaces the old description.'),
        ];
    }

    public function name(): string
    {
        return 'editTimeEntry';
    }

    public function title(): string
    {
        return 'Edit Time Entry';
    }

    public function description(): string
    {
        return 'Changes a time entry: its hours, day, type of work or description. Fields left out stay as they are. Your own entries can be changed, and anyone\'s with the right to manage timesheets. Invoiced or paid entries stay as they are.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $id = filter_var($request->get('id'), FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);
        if ($id === null || $id <= 0) {
            return Response::error('Give id: the time entry. getTimeEntries lists them.');
        }

        $params = array_filter(
            array_intersect_key($request->all(), array_flip(Timesheets::PATCHABLE_TIME_FIELDS)),
            fn ($value): bool => $value !== null,
        );
        if ($params === []) {
            return Response::error('Give at least one of hours, date, kind or description.');
        }

        try {
            $saved = $this->timesheetsService->patchTime($id, $params);
        } catch (LeantimeExceptionInterface $e) {
            return Response::error($e->getClientMessage());
        }

        return $saved
            ? Response::text("Saved time entry #{$id}.")
            : Response::error('There is no time entry with that ID, or you can\'t change it.');
    }
}

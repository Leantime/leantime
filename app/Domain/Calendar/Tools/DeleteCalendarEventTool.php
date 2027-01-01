<?php

namespace Leantime\Domain\Calendar\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Domain\Calendar\Services\Calendar;

/**
 * Delete a calendar event.
 */
#[IsReadOnly(false)]
#[IsDestructive(true)]
#[IsOpenWorld(false)]
class DeleteCalendarEventTool extends Tool
{
    public function __construct(
        private readonly Calendar $calendarService,
    ) {}

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()
                ->description('Event ID to delete.')
                ->required(),
            // Optional in the schema, so a call without it reaches handle() and gets the "ask first" answer.
            'confirm' => $schema->boolean()
                ->description('Whether the person has confirmed deleting this event. Without true, nothing is deleted.'),
        ];
    }

    public function name(): string
    {
        return 'deleteEvent';
    }

    public function title(): string
    {
        return 'Delete Event';
    }

    public function description(): string
    {
        return 'Deletes a calendar event for good; it can\'t be undone. Nothing is deleted without confirm: true.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        if ($request->get('confirm') !== true) {
            return Response::error('Nothing was deleted. Ask the person to confirm, then call deleteEvent again with confirm: true.');
        }

        $id = (int) ($request->get('id') ?? 0);
        $result = $this->calendarService->delEvent($id);

        if ($result) {
            return Response::text('Event deleted successfully.');
        }

        return Response::error('Failed to delete event.');
    }
}

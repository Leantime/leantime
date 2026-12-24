<?php

namespace Leantime\Domain\Tickets\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Core\Support\PeopleText;
use Leantime\Domain\Tickets\Models\Tickets as TicketModel;
use Leantime\Domain\Tickets\Services\Tickets;
use Leantime\Domain\Tickets\Support\DueDate;
use Leantime\Domain\Tickets\Support\TicketFormatter;

/**
 * Get a single milestone by ID.
 */
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class GetMilestoneTool extends Tool
{
    public function __construct(
        private Tickets $ticketsService,
    ) {}

    /**
     * Get the tool name.
     */
    public function name(): string
    {
        return 'getMilestone';
    }

    /**
     * Get the tool's display title.
     */
    public function title(): string
    {
        return 'Get Milestone';
    }

    /**
     * Get the tool description.
     */
    public function description(): string
    {
        return 'Gets one milestone by its ID: name, status, start and end, progress, owner and description. Start, end and due are calendar days (YYYY-MM-DD) in the person\'s timezone, or "no date".';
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
                ->description('ID of the milestone to retrieve.')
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

        if (! $ticket) {
            return Response::error("Milestone with ID {$id} not found.");
        }

        $ticket = $ticket instanceof TicketModel ? $ticket : new TicketModel((array) $ticket);

        // Start, end and due are days on the person's calendar: the stored UTC times become the
        // person's day, like to-do dates, so an end of "Jan 29" doesn't read as Jan 30.
        $timezone = dtHelper()->userNow()->getTimezone();
        $day = fn (mixed $stored): string => DueDate::day(is_string($stored) ? $stored : null, $timezone)?->toDateString() ?? 'no date';
        $owner = trim(($ticket->editorFirstname ?? '').' '.($ticket->editorLastname ?? ''));
        $status = (new TicketFormatter($ticket, statusLabels: $this->ticketsService->getStatusLabels((int) $ticket->projectId)))->statusText();

        return Response::text(Str::toMarkdown(array_filter([
            'id' => (int) ($ticket->id ?? 0),
            'name' => Str::sanitizeForLLM((string) ($ticket->headline ?? ''), true),
            'type' => (string) ($ticket->type ?? ''),
            'status' => $status,
            'start' => $day($ticket->editFrom),
            'end' => $day($ticket->editTo),
            'due' => $day($ticket->dateToFinish),
            'progress' => (int) round($this->ticketsService->getMilestoneProgress((int) $ticket->id)).'%',
            'owner' => $owner === '' ? 'nobody' : Str::sanitizeForLLM($owner, true).' (ID: '.$ticket->editorId.')',
            'description' => PeopleText::wrap(strip_tags((string) ($ticket->description ?? ''))),
            'projectId' => (int) ($ticket->projectId ?? 0),
        ], fn ($value) => $value !== '' && $value !== 0))."\n");
    }
}

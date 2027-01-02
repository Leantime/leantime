<?php

namespace Leantime\Domain\Timesheets\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Domain\Timesheets\Services\Timesheets;

/**
 * Stop a running timer.
 */
#[IsReadOnly(false)]
#[IsDestructive(true)]
#[IsOpenWorld(false)]
class StopTimerTool extends Tool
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
            'ticketId' => $schema->integer()
                ->description('ID of the to-do to stop the timer on. Leave out to stop the timer that is running.'),
        ];
    }

    public function name(): string
    {
        return 'stopTimer';
    }

    public function title(): string
    {
        return 'Stop Timer';
    }

    public function description(): string
    {
        return 'Stops a running timer and logs its time on the to-do. Returns the hours logged. Less than a minute isn\'t logged.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        // Only a missing ID (or 0) means the running timer. Anything unreadable must not stop that one.
        $given = $request->all()['ticketId'] ?? null;
        $ticketId = filter_var($given ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($ticketId === false || is_bool($given)) {
            return Response::error('ticketId must be the ID of a to-do, a whole number.');
        }

        $running = $this->timesheetsService->isClocked((int) session('userdata.id'));

        if ($ticketId === 0) {
            if ($running === false) {
                return Response::text('No timer is running.');
            }
            $ticketId = (int) $running['id'];
        }

        $todo = "to-do #{$ticketId}";
        $runsHere = $running !== false && (int) $running['id'] === $ticketId;
        if ($runsHere && (string) $running['headline'] !== '') {
            $todo .= ' ('.Str::sanitizeForLLM($running['headline'], true).')';
        }

        $hours = $this->timesheetsService->punchOut($ticketId);

        if ($hours === false) {
            return Response::error($runsHere
                ? "The timer on to-do #{$ticketId} is stopped, but its time was not logged: you can't log time there any more."
                : "No time was logged: you have no timer running on {$todo}.");
        }

        if ((float) $hours <= 0.0) {
            return Response::text("The timer on {$todo} is stopped. It ran for less than a minute, so no time was logged.");
        }

        return Response::text("The timer on {$todo} is stopped. Hours logged: {$hours}.");
    }
}

<?php

namespace Leantime\Domain\Timesheets\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Domain\Timesheets\Services\Timesheets;

/**
 * Start a timer on a to-do, a countdown for a set time, or both.
 */
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class StartTimerTool extends Tool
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
            'duration' => $schema->string()
                ->description('For a countdown: how long, like "25m" or "1h30m". Leave out to keep the timer on a to-do running until it is stopped.'),
            'taskId' => $schema->integer()
                ->description('ID of the to-do to track time on.'),
            'type' => $schema->string()
                ->description('Timer type (work/break).'),
        ];
    }

    public function name(): string
    {
        return 'startTimer';
    }

    public function title(): string
    {
        return 'Start Timer';
    }

    public function description(): string
    {
        return 'Starts a timer on a to-do. It runs until stopTimer, which logs the time. With a duration it also returns a countdown; the to-do\'s timer keeps running after the countdown ends. A duration without a to-do is only a countdown, and no time is logged.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $arguments = $request->all();

        $duration = trim((string) ($arguments['duration'] ?? ''));
        $taskId = filter_var($arguments['taskId'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $type = ($arguments['type'] ?? 'work');

        if ($taskId === false || is_bool($arguments['taskId'] ?? null)) {
            return Response::error('taskId must be the ID of a to-do, a whole number.');
        }

        if ($duration === '' && $taskId === 0) {
            return Response::error('Give the to-do to track time on (taskId), a duration for a countdown, or both.');
        }

        preg_match('/^(?:(\d+)h)?(?:(\d+)m)?$/', $duration, $matches);
        $minutes = 0;
        if (! empty($matches[1])) {
            $minutes += intval($matches[1]) * 60;
        }
        if (! empty($matches[2])) {
            $minutes += intval($matches[2]);
        }

        if ($duration !== '' && $minutes <= 0) {
            return Response::error('Invalid duration format. Use format like "25m" or "1h30m".');
        }

        if ($taskId > 0 && ! $this->timesheetsService->punchIn($taskId)) {
            // Their own timer already runs there: nothing to start, and a new countdown can go with it.
            $running = $this->timesheetsService->isClocked((int) session('userdata.id'));
            if ($running === false || (int) $running['id'] !== $taskId) {
                return Response::error("The timer on to-do #{$taskId} didn't start. One may already be running on it, yours or someone else's.");
            }
        }

        if ($duration === '') {
            return Response::text("The timer on to-do #{$taskId} is running.");
        }

        // The Copilot chat draws this as a countdown.
        return Response::text("[timer startTime='".(time() + 10)."' duration='".($minutes * 60)."' type='".$type."']");
    }
}

<?php

namespace Leantime\Domain\Calendar\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Core\Exceptions\Contracts\LeantimeExceptionInterface;
use Leantime\Domain\Calendar\Services\Calendar;
use Leantime\Domain\Tickets\Services\Tickets;

/**
 * Break down a task into multiple subtasks and schedule them.
 */
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsOpenWorld(true)]
class BreakdownTaskTool extends Tool
{
    public function __construct(
        private Calendar $calendarService,
        private readonly Tickets $ticketService,
    ) {}

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'taskId' => $schema->integer()
                ->description('ID of the task to break down.')
                ->required(),
            'subtasks' => $schema->array()->items($schema->object())
                ->description('Array of subtask definitions, in the order they should be done. Each should have title, description, and duration (in minutes).')
                ->required(),
            'startDate' => $schema->string()
                ->description('When to start scheduling, in user timezone format ISO8601 (example: 2024-04-30T15:00:00-04:00). The time counts: nothing is scheduled before it.')
                ->required(),
            'endDate' => $schema->string()
                ->description('Last day to schedule on, in user timezone format ISO8601 (example: 2024-04-30T15:00:00-04:00). Defaults to 7 days after startDate; at most 60 days after it (a later date is moved back).'),
        ];
    }

    public function name(): string
    {
        return 'breakdownTask';
    }

    public function title(): string
    {
        return 'Breakdown Task';
    }

    public function description(): string
    {
        return 'Breaks a task down into subtasks and schedules them in the order given, each step after the one before, from startDate, in free time during the person\'s work hours from their profile (09:00 to 18:00 when they have none or when their hours run past midnight). Steps that do not fit in a day move to the next day.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $arguments = $request->all();

        $taskId = (int) ($arguments['taskId'] ?? 0);
        $subtasks = array_values($arguments['subtasks'] ?? []);
        $startDate = $arguments['startDate'] ?? '';
        $endDate = ($arguments['endDate'] ?? null);

        $task = $this->ticketService->getTicket($taskId);

        if (! $task) {
            return Response::error("Task with ID {$taskId} not found.");
        }

        // Plan first: it reads the person's calendar, so someone who may not see it is refused
        // here, before any subtask exists (a retry would otherwise create them twice). The steps
        // are a sequence: they're scheduled in the order given, each after the last.
        $plan = ['scheduled' => [], 'unscheduled' => []];
        $steps = [];
        if (! empty($startDate) && $subtasks !== []) {
            // Durations as given: planInFreeTime() refuses a malformed one before anything is created.
            $steps = array_map(fn (array $subtask, int $step): array => ['step' => $step, 'duration' => $subtask['duration'] ?? 30], $subtasks, array_keys($subtasks));
            $plan = $this->calendarService->planInFreeTime($steps, $startDate, $endDate, keepOrder: true);
        }

        $subtaskResults = [];
        $subtaskIds = [];

        foreach ($subtasks as $step => $subtaskDef) {
            // addSubtask() puts it in the parent's project, assigns it to the caller and starts it
            // in the project's NEW status. A refused or invalid step is reported, and the rest go on.
            try {
                $result = $this->ticketService->addSubtask($taskId, [
                    'headline' => (string) ($subtaskDef['title'] ?? ''),
                    'description' => $subtaskDef['description'] ?? '',
                    'origin' => 'mcp',
                ]);
                $error = $result === false ? 'Failed to create subtask' : null;
            } catch (LeantimeExceptionInterface $e) {
                $result = false;
                $error = $e->getClientMessage();
            }

            if ($error === null) {
                $subtaskResults[] = ['headline' => $subtaskDef['title'], 'status' => 'success', 'id' => $result];
                $subtaskIds[$step] = $result;
            } else {
                $subtaskResults[] = ['headline' => $subtaskDef['title'] ?? '', 'status' => 'error', 'message' => $error];
            }
        }

        $createResult = Str::toMarkdown($subtaskResults);

        if ($subtaskIds === [] || empty($startDate)) {
            return Response::text("Task breakdown initiated.\n\n{$createResult}");
        }

        // A step that couldn't be created mustn't keep its time: plan the created ones again.
        if (count($subtaskIds) < count($subtasks)) {
            $created = array_values(array_filter($steps, fn (array $step): bool => isset($subtaskIds[$step['step']])));
            $plan = $this->calendarService->planInFreeTime($created, $startDate, $endDate, keepOrder: true);
        }

        $scheduledResults = [];
        foreach ($plan['scheduled'] as $planned) {
            $id = $subtaskIds[$planned['step']] ?? null;
            if ($id === null) {
                continue;
            }

            $this->ticketService->patch($id, ['editFrom' => $planned['dateFrom'], 'editTo' => $planned['dateTo']]);
            $scheduledResults[] = "Subtask {$id}: {$planned['dateFrom']} to {$planned['dateTo']}";
        }

        $notScheduled = array_values(array_filter(array_map(fn (array $planned): false|int|null => $subtaskIds[$planned['step']] ?? null, $plan['unscheduled'])));
        if ($notScheduled !== []) {
            $scheduledResults[] = 'Not scheduled (no free time left in working hours before the end date): subtask(s) '
                .implode(', ', $notScheduled)
                .'. They were created; schedule them with bulkScheduleTasks or a later end date.';
        }

        $schedulingSummary = implode("\n", $scheduledResults);

        return Response::text("Task breakdown and scheduling completed.\n\nSubtask Creation:\n{$createResult}\n\nScheduling (in the order given):\n{$plan['workday']['note']}\n{$schedulingSummary}");
    }
}

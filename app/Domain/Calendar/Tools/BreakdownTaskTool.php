<?php

namespace Leantime\Domain\Calendar\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Leantime\Domain\Calendar\Services\Calendar;
use Leantime\Domain\Tickets\Services\Tickets;

/**
 * Break down a task into multiple subtasks and schedule them.
 */
#[IsDestructive(false)]
class BreakdownTaskTool extends Tool
{
    public function __construct(
        private Calendar $calendarService,
        private Tickets $ticketService,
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
                ->description('Last day to schedule on, in user timezone format ISO8601 (example: 2024-04-30T15:00:00-04:00). Defaults to 7 days after startDate.'),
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
        return 'Breaks a task down into subtasks and schedules them in the order given, each step after the one before, in free time during working hours (09:00 to 18:00) from startDate. Steps that do not fit in a day move to the next day.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $arguments = $request->all();

        $taskId = (int) ($arguments['taskId'] ?? 0);
        $subtasks = ($arguments['subtasks'] ?? []);
        $startDate = $arguments['startDate'];
        $endDate = ($arguments['endDate'] ?? null);

        $task = $this->ticketService->getTicket($taskId);

        if (! $task) {
            return Response::error("Task with ID {$taskId} not found.");
        }

        // Create subtasks
        $subtaskResults = [];
        $subtaskIds = [];
        $subtaskDurations = [];

        foreach ($subtasks as $subtaskDef) {
            $params = [
                'headline' => $subtaskDef['title'],
                'description' => $subtaskDef['description'] ?? '',
                'projectId' => $task->projectId,
                'editorId' => session('userdata.id'),
                'userId' => session('userdata.id'),
                'type' => 'subtask',
                'dependingTicketId' => $taskId,
                'status' => 3,
            ];

            $params['origin'] = 'mcp';
            $result = $this->ticketService->quickAddTicket($params);

            // quickAddTicket() reports a refused or invalid subtask as an array.
            if (is_int($result) && $result > 0) {
                $subtaskResults[] = [
                    'headline' => $subtaskDef['title'],
                    'status' => 'success',
                    'id' => $result,
                ];
                $subtaskIds[] = $result;
                $subtaskDurations[$result] = $subtaskDef['duration'] ?? 30;
            } else {
                $subtaskResults[] = [
                    'headline' => $subtaskDef['title'],
                    'status' => 'error',
                    'message' => is_array($result) ? (string) ($result['message'] ?? 'Failed to create subtask') : 'Failed to create subtask',
                ];
            }
        }

        $createResult = Str::toMarkdown($subtaskResults);

        if ($subtaskIds === [] || empty($startDate)) {
            return Response::text("Task breakdown initiated.\n\n{$createResult}");
        }

        // The steps are a sequence: they're scheduled in the order given, each after the last.
        $steps = array_map(fn (int $id) => ['id' => $id, 'duration' => $subtaskDurations[$id] ?? 30], $subtaskIds);
        $plan = $this->calendarService->planInFreeTime($steps, $startDate, $endDate, keepOrder: true);

        $scheduledResults = [];
        foreach ($plan['scheduled'] as $step) {
            $this->ticketService->patch($step['id'], ['editFrom' => $step['dateFrom'], 'editTo' => $step['dateTo']]);
            $scheduledResults[] = "Subtask {$step['id']}: {$step['dateFrom']} to {$step['dateTo']}";
        }

        if ($plan['unscheduled'] !== []) {
            $scheduledResults[] = 'Not scheduled (no free time left in working hours before the end date): subtask(s) '
                .implode(', ', array_column($plan['unscheduled'], 'id'))
                .'. They were created; schedule them with bulkScheduleTasks or a later end date.';
        }

        $schedulingSummary = implode("\n", $scheduledResults);

        return Response::text("Task breakdown and scheduling completed.\n\nSubtask Creation:\n{$createResult}\n\nScheduling (in the order given):\n{$schedulingSummary}");
    }
}

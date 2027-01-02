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
use Leantime\Domain\Tickets\Services\Tickets;

/**
 * Create a structured day plan with appropriate events and breaks.
 */
#[IsReadOnly(false)]
#[IsDestructive(true)]
#[IsOpenWorld(false)]
class ScheduleDayTool extends Tool
{
    public function __construct(
        private readonly Calendar $calendarService,
        private readonly Tickets $ticketService,
    ) {}

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'date' => $schema->string()
                ->description('Date to schedule in user timezone in ISO8601 format (example: 2024-04-30T15:00:00-04:00).')
                ->required(),
            'events' => $schema->array()->items($schema->object())
                ->description('Array of events to schedule. Each should have title, duration (in minutes), and optional priority (1-20).')
                ->required(),
            'workingHoursStart' => $schema->string()
                ->description('Start of working hours in 24-hour format (HH:MM). Left out: the start of the person\'s work hours in their profile, or 09:00 when they have none.'),
            'workingHoursEnd' => $schema->string()
                ->description('End of working hours in 24-hour format (HH:MM). Left out: the end of the person\'s work hours in their profile, or 18:00 when they have none.'),
            'taskIds' => $schema->array()->items($schema->integer())
                ->description('Array of task IDs to schedule instead of creating events. If provided, these tasks will be scheduled rather than creating new events.'),
        ];
    }

    public function name(): string
    {
        return 'scheduleDay';
    }

    public function title(): string
    {
        return 'Schedule Day';
    }

    public function description(): string
    {
        return 'Creates a structured day plan with events and breaks.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $arguments = $request->all();

        $date = $arguments['date'];
        $events = ($arguments['events'] ?? []);
        // Left out: planInFreeTime() uses the person's profile hours.
        $workingHoursStart = ($arguments['workingHoursStart'] ?? '') ?: null;
        $workingHoursEnd = ($arguments['workingHoursEnd'] ?? '') ?: null;
        $taskIds = ($arguments['taskIds'] ?? []);

        // The whole working day counts, whatever time the date carries.
        $day = dtHelper()->parseUserDateTime($date)->startOfDay();

        if (! empty($taskIds)) {
            $tasksToSchedule = [];

            foreach ($taskIds as $taskId) {
                $task = $this->ticketService->getTicket($taskId);
                if ($task) {
                    $tasksToSchedule[] = [
                        'id' => $taskId,
                        'title' => $task->headline ?? 'Untitled Task',
                        'duration' => $events[array_search($taskId, array_column($events, 'taskId'))]['duration'] ?? 30,
                        'priority' => $events[array_search($taskId, array_column($events, 'taskId'))]['priority'] ?? 3,
                    ];
                }
            }

            $plan = $this->calendarService->planInFreeTime($tasksToSchedule, $day, $day->endOfDay(), false, $workingHoursStart, $workingHoursEnd);

            $successCount = 0;
            $failureCount = 0;

            foreach ($plan['scheduled'] as $task) {
                if ($this->ticketService->patch($task['id'], ['editFrom' => $task['dateFrom'], 'editTo' => $task['dateTo']])) {
                    $successCount++;
                } else {
                    $failureCount++;
                }
            }

            return Response::text("Day scheduling completed for {$date}.\n{$plan['workday']['note']}\n\nTask scheduling: Success: {$successCount}, Failed: {$failureCount}".$this->notFitted($plan['unscheduled']));
        }

        $plan = $this->calendarService->planInFreeTime($events, $day, $day->endOfDay(), false, $workingHoursStart, $workingHoursEnd);

        $successCount = 0;
        $failureCount = 0;

        foreach ($plan['scheduled'] as $eventData) {
            $result = $this->calendarService->addEvent([
                'description' => $eventData['title'] ?? $eventData['eventTitle'] ?? 'Untitled',
                'dateFrom' => $eventData['dateFrom'],
                'dateTo' => $eventData['dateTo'],
                'allDay' => false,
                'userId' => session('userdata.id'),
            ]);

            if ($result) {
                $successCount++;
            } else {
                $failureCount++;
            }
        }

        return Response::text("Day scheduling completed for {$date}.\n{$plan['workday']['note']}\n\nEvent creation: Success: {$successCount}, Failed: {$failureCount}".$this->notFitted($plan['unscheduled']));
    }

    /**
     * Names what didn't fit in the day's free time, so the assistant can tell the person.
     *
     * @param  array<int, array<string, mixed>>  $unscheduled
     */
    private function notFitted(array $unscheduled): string
    {
        if ($unscheduled === []) {
            return '';
        }

        $names = array_map(fn (array $item): string => (string) ($item['title'] ?? $item['eventTitle'] ?? $item['id'] ?? 'Untitled'), $unscheduled);

        return "\nNo free time left for: ".implode(', ', $names).'.';
    }
}

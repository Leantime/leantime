<?php

namespace Leantime\Domain\Calendar\Tools;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Leantime\Core\Auth\Permissions\EnforcesServicePermissions;
use Leantime\Domain\Calendar\Services\Calendar;

/**
 * Add multiple calendar events in a single operation.
 */
#[IsDestructive(false)]
class BulkAddCalendarEventsTool extends Tool
{
    use EnforcesServicePermissions;

    public function __construct(
        private Calendar $calendarService,
    ) {}

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'events' => $schema->array()->items($schema->object())
                ->description('Array of event data. Each element should contain eventTitle, dateFrom, dateTo, and optional allDay.')
                ->required(),
        ];
    }

    public function name(): string
    {
        return 'bulkAddEvents';
    }

    public function title(): string
    {
        return 'Bulk Add Events';
    }

    public function description(): string
    {
        return 'Adds multiple calendar events in a single operation.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $arguments = $request->all();

        $events = ($arguments['events'] ?? []);
        $results = [];
        $successCount = 0;
        $failureCount = 0;

        $validationErrors = [];

        foreach ($events as $index => $eventData) {
            if (! isset($eventData['eventTitle']) || ! isset($eventData['dateFrom']) || ! isset($eventData['dateTo'])) {
                $validationErrors[] = "Event #{$index} is missing required fields (eventTitle, dateFrom, dateTo)";
                Log::error("Event #{$index} is missing required fields (eventTitle, dateFrom, dateTo)");

                continue;
            }

            try {
                $dateFrom = ($eventData['dateFrom'] instanceof CarbonImmutable) ? $eventData['dateFrom'] : dtHelper()->parseUserDateTime($eventData['dateFrom']);
                $dateTo = ($eventData['dateTo'] instanceof CarbonImmutable) ? $eventData['dateTo'] : dtHelper()->parseUserDateTime($eventData['dateTo']);

                $durationSeconds = $dateTo->getTimestamp() - $dateFrom->getTimestamp();
                if ($durationSeconds < 900) {
                    $validationErrors[] = "Event #{$index} is shorter than the minimum 15 minute duration";
                }
            } catch (\Exception $e) {
                $validationErrors[] = "Event #{$index} has invalid date format";
            }
        }

        if (! empty($validationErrors)) {
            return Response::error("Validation failed:\n- ".implode("\n- ", $validationErrors));
        }

        if ($denied = $this->permissionDenied($this->calendarService, 'addEvent')) {
            return $denied;
        }

        foreach ($events as $eventData) {
            try {
                $result = $this->calendarService->addEvent([
                    'description' => $eventData['eventTitle'],
                    'dateFrom' => $eventData['dateFrom'],
                    'dateTo' => $eventData['dateTo'],
                    'allDay' => $eventData['allDay'] ?? false,
                    'userId' => session('userdata.id'),
                ]);

                if ($result) {
                    $successCount++;
                    $results[] = [
                        'title' => $eventData['eventTitle'],
                        'status' => 'success',
                        'id' => $result,
                    ];
                } else {
                    $failureCount++;
                    $results[] = [
                        'title' => $eventData['eventTitle'],
                        'status' => 'error',
                        'message' => 'Failed to create event',
                    ];
                }
            } catch (\Exception $e) {
                $failureCount++;
                $results[] = [
                    'title' => $eventData['eventTitle'] ?? 'Unknown',
                    'status' => 'error',
                    'message' => 'Failed to create event',
                ];
                Log::error($e);
            }
        }

        return Response::text(
            "Bulk event creation completed. Success: {$successCount}, Failed: {$failureCount}\n\n".
            Str::toMarkdown($results)
        );
    }
}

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
use Leantime\Domain\Calendar\Support\CalendarEventFormatter;

/**
 * Get all calendar events for the current user.
 */
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsOpenWorld(true)]
class GetCalendarTool extends Tool
{
    /** The most events an answer lists. */
    public const MAX_EVENTS = 100;

    public function __construct(
        private readonly Calendar $calendarService,
    ) {}

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'from' => $schema->string()
                ->description('Starting date of the date range to look for. In user timezone format ISO8601 (example: 2024-04-30T15:00:00-04:00).')
                ->required(),
            'until' => $schema->string()
                ->description('End date of the date range to look for. In user timezone format ISO8601 (example: 2024-04-30T15:00:00-04:00).')
                ->required(),
        ];
    }

    public function name(): string
    {
        return 'getCalendar';
    }

    public function title(): string
    {
        return 'Get Calendar';
    }

    public function description(): string
    {
        return 'Gets all calendar events for the current user including tasks with due dates and scheduled work times.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $arguments = $request->all();

        $from = $arguments['from'];
        $until = $arguments['until'];

        $events = $this->calendarService->getCalendar(session('userdata.id'), $from, $until);
        $externalEvents = $this->calendarService->getExternalCalendarEvents($from, $until);

        // The answer stays a readable size: at most MAX_EVENTS events across both lists. When
        // there are more, it says so, so the assistant knows it hasn't seen them all.
        $total = count($events) + count($externalEvents);
        $shown = 0;

        $response = "## Calendar Events (tasks, and events)\n";
        $response .= $this->formatEvents($events, $shown);

        $response .= "\n## External Calendar Events (ICAL imports)\n";
        $response .= $this->formatEvents($externalEvents, $shown);

        if ($shown === 0) {
            return Response::text('No calendar events found for the specified date range.');
        }

        if ($total > $shown) {
            $response .= "Showing the first {$shown} of {$total} events. Ask for fewer days to see the rest.\n";
        }

        return Response::text($response);
    }

    /**
     * Formats events in the person's timezone until MAX_EVENTS have been shown in this answer.
     *
     * @param  array<int, array<string, mixed>>  $events  Events with dateFrom and dateTo stored in UTC.
     * @param  int  $shown  How many events this answer lists so far; increased for each one added.
     */
    private function formatEvents(array $events, int &$shown): string
    {
        $text = '';
        foreach ($events as $event) {
            if ($shown >= self::MAX_EVENTS) {
                break;
            }

            $event['dateFrom'] = dtHelper()->parseDbDateTime($event['dateFrom'])->setToUserTimezone()->toIso8601String();
            $event['dateTo'] = dtHelper()->parseDbDateTime($event['dateTo'])->setToUserTimezone()->toIso8601String();

            $text .= (new CalendarEventFormatter($event))->format()."\n\n";
            $shown++;
        }

        return $text;
    }
}

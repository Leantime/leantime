<?php

namespace Leantime\Domain\Timesheets\Tools;

use Carbon\CarbonInterface;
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
 * Get a summary of logged hours grouped by different criteria.
 */
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class GetTimesheetSummaryTool extends Tool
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
            'dateFrom' => $schema->string()
                ->description('First day, YYYY-MM-DD or in your date format (from the start of that day, your time), or an ISO 8601 datetime.')
                ->required(),
            'dateTo' => $schema->string()
                ->description('Last day, YYYY-MM-DD or in your date format (to the end of that day, your time), or an ISO 8601 datetime.')
                ->required(),
            'groupBy' => $schema->string()
                ->description('How to group the data (project, user, day, week, ticket, kind). Days are the person\'s days; weeks run Monday to Sunday, as on My Timesheets.')
                ->required(),
            'projectId' => $schema->integer()
                ->description('Project ID to filter by (optional).'),
            'userId' => $schema->integer()
                ->description('Whose time. Without it (or with 0), your own. Someone else\'s time needs the permission to see others\' timesheets (company managers and up by default).'),
        ];
    }

    public function name(): string
    {
        return 'getTimesheetSummary';
    }

    public function title(): string
    {
        return 'Get Timesheet Summary';
    }

    public function description(): string
    {
        return 'Gets a summary of logged hours grouped by different criteria.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $arguments = $request->all();

        $currentUserId = (int) session('userdata.id');

        // User ID 0 (or omitted) means the current user per server instructions. Someone else's
        // time needs timesheets.manage: the service checks it, so custom roles apply.
        $userId = (int) ($arguments['userId'] ?? 0) ?: $currentUserId;

        $range = TimesheetDateRange::fromArguments($arguments['dateFrom'] ?? null, $arguments['dateTo'] ?? null);
        if ($range === null) {
            return Response::error(TimesheetDateRange::ERROR);
        }
        [$fromDate, $toDate] = $range;
        $groupBy = $arguments['groupBy'];
        $projectId = ($arguments['projectId'] ?? null);
        $targetUserId = $userId;

        try {
            $timesheets = $this->timesheetsService->getAll(
                dateFrom: $fromDate,
                dateTo: $toDate,
                projectId: $projectId ?? -1,
                kind: 'all',
                userId: $targetUserId
            );
        } catch (LeantimeExceptionInterface $e) {
            return Response::error($e->getClientMessage());
        }

        if (empty($timesheets)) {
            return Response::text('No timesheet entries found for the specified criteria.');
        }

        $response = "## Timesheet Summary\n";
        $response .= 'From: '.$fromDate->formatDateForUser().' to '.$toDate->formatDateForUser()."\n\n";

        $totalHours = 0;
        $groupedData = [];

        foreach ($timesheets as $entry) {
            $hours = (float) $entry['hours'];
            $totalHours += $hours;

            $groupKey = '';
            $groupLabel = '';

            switch ($groupBy) {
                case 'project':
                    $groupKey = $entry['projectId'];
                    $groupLabel = $entry['name'];
                    break;
                case 'user':
                    $groupKey = $entry['userId'];
                    $groupLabel = $entry['firstname'].' '.$entry['lastname'];
                    break;
                    // Days and weeks on the person's clock, not in UTC: time logged on a Monday in
                    // Berlin is stored as Sunday 23:00 UTC. Weeks run Monday to Sunday, as on My
                    // Timesheets and in getWeeklyTimesheets, not from the language's first day.
                case 'day':
                    $date = dtHelper()->parseDbDateTime($entry['workDate'])->setToUserTimezone();
                    $groupKey = $date->format('Y-m-d');
                    $groupLabel = $date->formatDateForUser();
                    break;
                case 'week':
                    $weekStart = dtHelper()->parseDbDateTime($entry['workDate'])->setToUserTimezone()->startOfWeek(CarbonInterface::MONDAY);
                    $groupKey = $weekStart->format('Y-m-d');
                    $groupLabel = 'Week of '.$weekStart->formatDateForUser();
                    break;
                case 'ticket':
                    $groupKey = $entry['ticketId'];
                    $groupLabel = $entry['headline'] ?? 'No ticket';
                    break;
                case 'kind':
                    $groupKey = $entry['kind'];
                    $kindLabel = $this->timesheetsService->getLoggableHourTypes()[$entry['kind']] ?? $entry['kind'];
                    $groupLabel = __($kindLabel);
                    break;
                default:
                    $groupKey = 'all';
                    $groupLabel = 'All Entries';
            }

            $groupedData[$groupKey] ??= [
                'label' => $groupLabel,
                'hours' => 0,
            ];
            $groupedData[$groupKey]['hours'] += $hours;
        }

        uasort($groupedData, function ($a, $b): int {
            return $b['hours'] <=> $a['hours'];
        });

        $response .= '### Total Hours: '.number_format($totalHours, 2)."\n\n";

        $response .= '### Hours by '.ucfirst($groupBy)."\n";
        foreach ($groupedData as $group) {
            $percentage = ($group['hours'] / $totalHours) * 100;
            $response .= '- **'.$group['label'].'**: '.number_format($group['hours'], 2).
                         ' hours ('.number_format($percentage, 1)."%)\n";
        }

        return Response::text($response);
    }
}

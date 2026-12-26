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
 * Get timesheet entries for the current user.
 */
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class GetUserTimesheetsTool extends Tool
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
            'projectId' => $schema->integer()
                ->description('Project ID to filter by (optional).'),
        ];
    }

    public function name(): string
    {
        return 'getUserTimesheets';
    }

    public function title(): string
    {
        return 'Get User Timesheets';
    }

    public function description(): string
    {
        return 'Gets timesheet entries for the current user within a specified date range.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $arguments = $request->all();

        $range = TimesheetDateRange::fromArguments($arguments['dateFrom'] ?? null, $arguments['dateTo'] ?? null);
        if ($range === null) {
            return Response::error(TimesheetDateRange::ERROR);
        }
        [$fromDate, $toDate] = $range;

        $userId = session('userdata.id');
        $projectId = ($arguments['projectId'] ?? null);

        $timesheets = $this->timesheetsService->getAll(
            dateFrom: $fromDate,
            dateTo: $toDate,
            projectId: $projectId ?? -1,
            userId: $userId
        );

        if (empty($timesheets)) {
            return Response::text('No timesheet entries found for the specified date range.');
        }

        $response = "## Your Timesheet Entries\n";
        $response .= 'From: '.$fromDate->formatDateForUser().' to '.$toDate->formatDateForUser()."\n\n";

        $totalHours = 0;
        $projectTotals = [];

        foreach ($timesheets as $entry) {
            $entryProjectId = $entry['projectId'];
            $projectName = $entry['name'];
            $hours = (float) $entry['hours'];
            $date = dtHelper()->parseDbDateTime($entry['workDate'])->formatDateForUser();
            $ticketTitle = $entry['headline'] ?? 'No ticket';
            $description = Str::sanitizeForLLM($entry['description'] ?? '');
            $kind = $entry['kind'];

            $result = [
                'date' => $date,
                'project' => $projectName,
                'ticket' => $ticketTitle,
                'hours' => $hours,
                'type' => $kind,
                'description' => $description,
            ];

            $response .= Str::toMarkdown($result)."\n";

            $totalHours += $hours;

            $projectTotals[$entryProjectId] ??= [
                'name' => $projectName,
                'hours' => 0,
            ];
            $projectTotals[$entryProjectId]['hours'] += $hours;
        }

        $response .= "\n## Summary\n";
        $response .= 'Total Hours: '.number_format($totalHours, 2)."\n\n";

        $response .= "### Hours by Project\n";
        foreach ($projectTotals as $project) {
            $response .= '- **'.$project['name'].'**: '.number_format($project['hours'], 2)." hours\n";
        }

        return Response::text($response);
    }
}

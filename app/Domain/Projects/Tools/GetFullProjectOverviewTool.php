<?php

namespace Leantime\Domain\Projects\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Core\Support\PeopleText;
use Leantime\Domain\Comments\Services\Comments;
use Leantime\Domain\Projects\Services\Projects;
use Leantime\Domain\Tickets\Services\Tickets;
use Leantime\Domain\Timesheets\Services\Timesheets;

/**
 * Gets comprehensive project information in a single call.
 */
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class GetFullProjectOverviewTool extends Tool
{
    /**
     * How many open to-dos the overdue count looks at (the status summary's maximum).
     */
    private const OPEN_TASK_LIMIT = 500;

    public function __construct(
        private Projects $projectService,
        private Comments $commentsService,
        private Tickets $ticketsService,
    ) {}

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'projectId' => $schema->integer()
                ->description('Project ID to get full overview for.')
                ->required(),
            'includeTimesheets' => $schema->boolean()
                ->description('Whether to include timesheet data in the overview. Default false.'),
            'dateFrom' => $schema->string()
                ->description('Start date for timesheet data if included. ISO8601 format (example: 2024-04-30T15:00:00-04:00).'),
            'dateTo' => $schema->string()
                ->description('End date for timesheet data if included. ISO8601 format (example: 2024-04-30T15:00:00-04:00).'),
        ];
    }

    public function name(): string
    {
        return 'getFullProjectOverview';
    }

    public function title(): string
    {
        return 'Get Full Project Overview';
    }

    public function description(): string
    {
        return 'Gets comprehensive project information in a single call, combining project details, progress, comments, and optionally timesheets. Project start and end dates and status update dates are UTC (YYYY-MM-DD hh:mm:ss).';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $arguments = $request->all();

        $projectId = (int) ($arguments['projectId'] ?? 0);
        $includeTimesheets = $arguments['includeTimesheets'] ?? false;
        $dateFrom = ($arguments['dateFrom'] ?? '');
        $dateTo = ($arguments['dateTo'] ?? '');

        // This method consolidates what would normally be 3-4 separate tool calls
        $response = "# Complete Project Overview\n\n";

        try {
            // Get project details (equivalent to getProject tool)
            $project = $this->projectService->getProject($projectId);
            if (! $project) {
                return Response::error("Project with ID {$projectId} not found.");
            }

            $response .= "## Project Details\n";
            $response .= '**Name:** '.Str::sanitizeForLLM((string) $project['name'], true)."\n";
            $response .= '**Client:** '.Str::sanitizeForLLM((string) ($project['clientName'] ?? 'No client'), true)."\n";
            $response .= "**Type:** {$project['type']}\n";
            $response .= '**Status:** '.($project['state'] ?? 'Not set')."\n";
            $response .= '**Start Date (UTC):** '.($project['start'] ?? 'Not set')."\n";
            $response .= '**End Date (UTC):** '.($project['end'] ?? 'Not set')."\n";
            $response .= "**Description:**\n".PeopleText::wrap($project['details'] ?? '')."\n\n";

            // Get project progress (equivalent to getProjectProgress tool)
            $progress = $this->projectService->getProjectProgress($projectId);

            $response .= "## Progress Overview\n";
            $response .= '**Overall Progress:** '.($progress['percent'] ?? '0')."%\n";
            $response .= '**RAG Status:** '.$this->formatRagStatus($progress['ragStatus'] ?? '')."\n";
            $response .= '**Estimated Completion:** '.($progress['estimatedCompletionDate'] ?? 'Not calculated')."\n";
            $response .= '**Planned Completion:** '.($progress['plannedCompletionDate'] ?? 'Not set')."\n\n";

            // Get recent status updates/comments (equivalent to getAllProjectComments tool)
            $comments = $this->commentsService->getComments('project', $projectId);

            $response .= "## Recent Status Updates\n";
            if (empty($comments)) {
                $response .= "*No status updates found.*\n\n";
            } else {
                foreach ($comments as $comment) {
                    $status = $this->formatRagStatus($comment['status'] ?? '');
                    $response .= "**{$comment['date']} UTC** - {$status}\n";
                    $response .= '*'.Str::sanitizeForLLM(trim($comment['firstname'].' '.$comment['lastname']), true).":*\n".PeopleText::wrap($comment['text'])."\n\n";
                }
            }

            // Optionally include timesheet data
            if ($includeTimesheets) {
                $response .= "## Time Tracking Summary\n";

                // Set default date range if not provided
                if (empty($dateFrom)) {
                    $dateFrom = dtHelper()->userNow()->format('Y-m-01'); // First day of the user's current month
                }
                if (empty($dateTo)) {
                    $dateTo = dtHelper()->userNow()->format('Y-m-d'); // The user's today
                }

                try {
                    $timesheets = app(Timesheets::class)->getAll(
                        dateFrom: dtHelper()->parseUserDateTime($dateFrom)->startOfDay(),
                        dateTo: dtHelper()->parseUserDateTime($dateTo)->endOfDay(),
                        projectId: $projectId
                    );

                    if (empty($timesheets)) {
                        $response .= "*No timesheet entries found for the specified period.*\n\n";
                    } else {
                        $totalHours = 0;
                        $userHours = [];

                        foreach ($timesheets as $entry) {
                            $hours = floatval($entry['hours'] ?? 0);
                            $totalHours += $hours;
                            $user = $entry['firstname'].' '.$entry['lastname'];
                            $userHours[$user] = ($userHours[$user] ?? 0) + $hours;
                        }

                        $response .= "**Total Hours Logged:** {$totalHours}h\n";
                        $response .= "**Period:** {$dateFrom} to {$dateTo}\n";
                        $response .= "**Team Breakdown:**\n";
                        foreach ($userHours as $user => $hours) {
                            $response .= "- {$user}: {$hours}h\n";
                        }
                        $response .= "\n";
                    }
                } catch (\Exception $e) {
                    $response .= "*Could not retrieve timesheet data.*\n\n";
                }
            }

            // To-do counts by status type, from the shared status summary (all to-dos and
            // subtasks, milestones left out). The open ones come back as a list, for the
            // overdue count.
            $response .= "## Task Summary\n";
            try {
                $summary = $this->ticketsService->getStatusSummary(
                    projectId: $projectId,
                    statusType: 'NOT_DONE',
                    activeLimit: self::OPEN_TASK_LIMIT,
                );
                $taskStats = $this->taskStats($summary);

                $response .= "**Total Tasks:** {$taskStats['total']}\n";
                $response .= "**Completed:** {$taskStats['completed']} ({$taskStats['completedPercent']}%)\n";
                $response .= "**In Progress:** {$taskStats['inProgress']}\n";
                $response .= "**Not Started:** {$taskStats['notStarted']}\n";
                $response .= "**Overdue:** {$taskStats['overdue']}\n\n";
            } catch (\Exception $e) {
                $response .= "*Could not retrieve task statistics.*\n\n";
            }

            return Response::text($response);

        } catch (\Exception $e) {
            return Response::error('Error retrieving project overview: '.$e->getMessage());
        }
    }

    /**
     * Turn a status summary into the overview's task counts. Done and in-progress come from
     * each status's type (the project's own status labels), so custom statuses count too;
     * everything else counts as not started. Overdue counts the open to-dos whose due date
     * has passed: shown as "N+" when there are more open to-dos than the summary lists.
     *
     * @param  array<string, mixed>  $summary  The result of Tickets::getStatusSummary() with statusType NOT_DONE.
     * @return array<string, int|float|string> Computed statistics.
     */
    private function taskStats(array $summary): array
    {
        // To-dos in a "Not counted" status leave the total. A status without a name was removed from
        // the project; its to-dos still count.
        $notCounted = array_sum(array_column(array_filter(
            $summary['countsByStatus'] ?? [],
            fn (array $status) => ($status['statusType'] ?? '') === 'NONE' && ($status['label'] ?? '') !== ''
        ), 'count'));

        $total = (int) ($summary['total'] ?? 0) - $notCounted;
        $completed = (int) ($summary['countsByType']['DONE'] ?? 0);
        $inProgress = (int) ($summary['countsByType']['INPROGRESS'] ?? 0);

        $now = dtHelper()->dbNow();
        $overdue = 0;
        foreach ($summary['active'] ?? [] as $task) {
            $due = (string) ($task['dateToFinish'] ?? '');
            if (dtHelper()->isValidDateString($due) && dtHelper()->parseDbDateTime($due)->lessThan($now)) {
                $overdue++;
            }
        }

        return [
            'total' => $total,
            'completed' => $completed,
            'inProgress' => $inProgress,
            'notStarted' => max(0, $total - $completed - $inProgress),
            'overdue' => ! empty($summary['activeTruncated']) ? $overdue.'+' : $overdue,
            'completedPercent' => $total > 0 ? round(($completed / $total) * 100, 1) : 0,
        ];
    }

    /**
     * Format RAG status with appropriate label.
     */
    private function formatRagStatus(string $status): string
    {
        return match (strtolower($status)) {
            'green' => 'Green (On Track)',
            'yellow' => 'Yellow (At Risk)',
            'red' => 'Red (Critical)',
            default => $status ?: 'Not Set'
        };
    }
}

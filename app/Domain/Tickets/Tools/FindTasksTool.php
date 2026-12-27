<?php

namespace Leantime\Domain\Tickets\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Core\Exceptions\Contracts\LeantimeExceptionInterface;
use Leantime\Domain\Tickets\Models\Tickets as TicketModel;
use Leantime\Domain\Tickets\Services\Tickets;
use Leantime\Domain\Tickets\Support\TicketFormatter;

/**
 * Search for tasks across multiple projects efficiently.
 */
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class FindTasksTool extends Tool
{
    public function __construct(
        private readonly Tickets $ticketsService,
    ) {}

    /**
     * Get the tool name.
     */
    public function name(): string
    {
        return 'findTasks';
    }

    /**
     * Get the tool's display title.
     */
    public function title(): string
    {
        return 'Find Tasks';
    }

    /**
     * Get the tool description.
     */
    public function description(): string
    {
        return 'Search for tasks across multiple projects efficiently. This is the primary tool for task discovery and should be used for ALL task searches, whether for single projects or multiple projects. Use this instead of separate project queries. Supports filtering by user, status, status type, tags, sprint, milestone, overdue and last-modified time. Omit projectIds to search every project you can access (useful with modifiedAfter for "what changed since" checks). Dates are returned as ISO 8601 with an offset, in the person\'s timezone. Milestones are not listed: findMilestones lists them. Important: Execute this tool only ONCE. Ensure you have all project ids you want to query ready and in this array.';
    }

    /**
     * Define the tool input schema.
     *
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'projectIds' => $schema->array()->items($schema->integer())
                ->description('Array of project IDs (numbers) to search. For multiple projects use [1,3,4,5]. This is more efficient than separate calls. Omit to search all accessible projects.'),
            'modifiedAfter' => $schema->string()
                ->description('Only tasks modified (or created, if never modified) at or after this time. ISO8601 format (e.g. 2024-04-30T15:00:00-04:00).'),
            'modifiedBefore' => $schema->string()
                ->description('Only tasks modified at or before this time. ISO8601 format.'),
            'dateRangeFrom' => $schema->string()
                ->description('Alias of modifiedAfter.'),
            'dateRangeTo' => $schema->string()
                ->description('Alias of modifiedBefore.'),
            'userId' => $schema->integer()
                ->description('User ID to filter by. Empty for all users. 0 for current user.'),
            'status' => $schema->string()
                ->description('Status filter: open (not completed), done (completed), all (everything). Default is all.'),
            'statusType' => $schema->string()
                ->description('Status type filter, comma separated: NEW, INPROGRESS, DONE, NOT_DONE. Resolved per project, e.g. INPROGRESS for everything in progress.'),
            'tags' => $schema->string()
                ->description('Comma-separated whole tags; matches any tag, ignoring case.'),
            'sprintId' => $schema->integer()
                ->description('Sprint ID: only to-dos in that sprint.'),
            'milestoneId' => $schema->integer()
                ->description('Milestone ID: only to-dos in that milestone. 0 for to-dos in no milestone.'),
            'overdue' => $schema->boolean()
                ->description('true for overdue to-dos only: not done, and due on a day that is over in the person\'s timezone. A to-do due today is not overdue.'),
            'limit' => $schema->integer()
                ->description('Maximum tasks per project (or in total when projectIds is omitted). Default 20.'),
        ];
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $arguments = $request->all();

        $projectIds = is_array($arguments['projectIds'] ?? null) ? $arguments['projectIds'] : [];
        $userId = ($arguments['userId'] ?? null);
        $status = ($arguments['status'] ?? 'all');
        $limit = (int) ($arguments['limit'] ?? 20);

        $effectiveUserId = $userId;
        $effectiveUserId ??= '';
        if ($effectiveUserId === 0) {
            $effectiveUserId = session('userdata.id') ?? '';
        }

        $baseCriteria = [
            'users' => $effectiveUserId,
            'modifiedAfter' => $arguments['modifiedAfter'] ?? $arguments['dateRangeFrom'] ?? '',
            'modifiedBefore' => $arguments['modifiedBefore'] ?? $arguments['dateRangeTo'] ?? '',
            'statusType' => $arguments['statusType'] ?? '',
            'tags' => $arguments['tags'] ?? '',
            // Milestones are listed by findMilestones, not as to-dos.
            'excludeType' => 'milestone',
        ];

        if (($arguments['sprintId'] ?? null) !== null) {
            $sprintId = filter_var($arguments['sprintId'], FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);
            if ($sprintId === null || $sprintId <= 0) {
                return Response::error('sprintId must be a sprint ID from getSprints.');
            }
            $baseCriteria['sprint'] = (string) $sprintId;
        }

        if (($arguments['milestoneId'] ?? null) !== null) {
            $milestoneId = is_bool($arguments['milestoneId']) ? null : filter_var($arguments['milestoneId'], FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);
            if ($milestoneId === null || $milestoneId < 0) {
                return Response::error('milestoneId must be a milestone ID from findMilestones, or 0 for to-dos in no milestone.');
            }
            $baseCriteria['milestone'] = (string) $milestoneId;
        }

        if (($arguments['overdue'] ?? null) !== null) {
            $baseCriteria['overdue'] = $arguments['overdue'];
        }

        // status=open/done is resolved per project, so map it to the equivalent status type; that
        // also works when no project is given (the legacy not_done/done filter needs a project).
        if ($status === 'open' && $baseCriteria['statusType'] === '') {
            $baseCriteria['statusType'] = 'NOT_DONE';
        } elseif ($status === 'done' && $baseCriteria['statusType'] === '') {
            $baseCriteria['statusType'] = 'DONE';
        }

        // No projects: one search across every project the caller can access.
        $projectScopes = $projectIds === [] ? [null] : $projectIds;

        $allResults = [];
        $totalTasks = 0;

        foreach ($projectScopes as $projectId) {
            $searchCriteria = $baseCriteria;
            if ($projectId !== null) {
                $searchCriteria['currentProject'] = $projectId;
            }

            try {
                $tickets = $this->ticketsService->getAll($searchCriteria, $limit);
            } catch (LeantimeExceptionInterface $e) {
                return Response::error($e->getClientMessage());
            }

            foreach ($tickets ?: [] as $ticket) {
                $allResults[$ticket['projectId']][] = $ticket;
                $totalTasks++;
            }
        }

        if ($allResults === []) {
            return Response::text('No tasks found for the specified criteria.');
        }

        $response = "## TASK RESULTS ACROSS PROJECTS\n";
        if ($totalTasks >= ($limit * count($projectScopes))) {
            $response .= "**Showing first {$limit} results per project. Use more specific filters to reduce results.**\n\n";
        }

        foreach ($allResults as $projectId => $tickets) {
            $projectName = $tickets[0]['projectName'] ?? "Project {$projectId}";
            $response .= "## {$projectName} (Project ID: {$projectId})\n";
            $response .= '**Found '.count($tickets)." tasks**\n\n";

            // One label read per project, so each status shows by name.
            $statusLabels = $this->ticketsService->getStatusLabels((int) $projectId);

            foreach ($tickets as $ticket) {
                $ticketModel = new TicketModel($ticket);
                $formatter = new TicketFormatter($ticketModel, statusLabels: $statusLabels);
                $response .= $formatter->format()."\n\n";
            }

            $response .= "---\n\n";
        }

        return Response::text($response);
    }
}

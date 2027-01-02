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
use Leantime\Domain\Comments\Enums\CommentKind;
use Leantime\Domain\Comments\Services\Comments;
use Leantime\Domain\Projects\Services\Projects;

/**
 * Gets all projects the current user has access to with comprehensive progress information.
 */
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class GetAllProjectsTool extends Tool
{
    public function __construct(
        private readonly Projects $projectService,
        private readonly Comments $commentsService,
    ) {}

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'showClosedProjects' => $schema->boolean()
                ->description('Whether to include closed projects in the results.'),
            'includeProgressDetails' => $schema->boolean()
                ->description('Whether to include detailed progress information (RAG status, completion dates, recent comments).'),
        ];
    }

    public function name(): string
    {
        return 'getAllProjects';
    }

    public function title(): string
    {
        return 'Get All Projects';
    }

    public function description(): string
    {
        return 'Gets all projects the current user has access to with comprehensive progress information.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $arguments = $request->all();

        $showClosedProjects = $arguments['showClosedProjects'] ?? false;
        $includeProgressDetails = $arguments['includeProgressDetails'] ?? true;

        $projects = $this->projectService->getAll($showClosedProjects);

        $response = "## All Projects Overview\n";

        if ($projects === []) {
            return Response::text('No projects found.');
        }

        foreach ($projects as $project) {
            $result = [
                'id' => $project['id'],
                'name' => Str::sanitizeForLLM($project['name']),
                'clientName' => Str::sanitizeForLLM($project['clientName']),
                'type' => $project['type'],
                'state' => $project['state'],
                'start' => $project['start'] ?? 'Not set',
                'end' => $project['end'] ?? 'Not set',
                'progress' => isset($project['progress']['percent']) ? round($project['progress']['percent']).'%' : 'Not calculated',
            ];

            // Add detailed progress information if requested
            if ($includeProgressDetails) {
                try {
                    $progress = $this->projectService->getProjectProgress($project['id']);
                    // Newest first; decisions and summaries show in the feed but aren't status updates.
                    $latestComment = CommentKind::latestStatusUpdate($this->commentsService->getComments('project', $project['id'], 0) ?: []);

                    $result['progressPercent'] = isset($progress['percent']) ? round($progress['percent']).'%' : 'Not calculated';
                    $result['estimatedCompletion'] = isset($progress['estimatedCompletionDate']) ? strip_tags($progress['estimatedCompletionDate']) : 'Not set';
                    $result['plannedCompletion'] = $progress['plannedCompletionDate'] ?? 'Not set';

                    // Add RAG status and latest update
                    if ($latestComment !== null) {
                        $result['ragStatus'] = $this->formatRagStatus($latestComment['status'] ?? '');
                        $result['lastUpdate'] = [
                            'date' => format($latestComment['date'])->isoDateTimeWithOffset(),
                            'status' => $this->formatRagStatus($latestComment['status'] ?? ''),
                            'message' => PeopleText::wrap(strip_tags((string) ($latestComment['text'] ?? ''))),
                            'author' => $latestComment['firstname'].' '.$latestComment['lastname'],
                        ];
                    } else {
                        $result['ragStatus'] = 'Not set';
                        $result['lastUpdate'] = 'No updates available';
                    }
                } catch (\Exception) {
                    // Fallback to basic progress info if detailed fetch fails
                    $result['ragStatus'] = 'Unable to fetch';
                    $result['lastUpdate'] = 'Unable to fetch';
                }
            }

            $response .= Str::toMarkdown($result)."\n\n";
        }

        return Response::text($response);
    }

    /**
     * Format RAG status with appropriate emoji.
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

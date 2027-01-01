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
 * Gets detailed information about a specific project by its ID.
 */
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class GetProjectTool extends Tool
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
            'projectId' => $schema->integer()
                ->description('ID of the project to retrieve.')
                ->required(),
        ];
    }

    public function name(): string
    {
        return 'getProject';
    }

    public function title(): string
    {
        return 'Get Project';
    }

    public function description(): string
    {
        return 'Gets detailed information about a specific project by its ID and project progress.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $arguments = $request->all();

        $projectId = (int) ($arguments['projectId'] ?? 0);
        $project = $this->projectService->getProject($projectId);

        if (! $project) {
            return Response::error('Project not found.');
        }

        $progress = $this->projectService->getProjectProgress($projectId);
        // Decisions and summaries show in the feed but don't set the project's status.
        $lastUpdate = CommentKind::latestStatusUpdate($this->commentsService->getComments('project', $project['id']) ?: []);
        $project['team'] = $this->projectService->getUsersAssignedToProject($project['id']);

        if ($lastUpdate !== null) {
            $project['lastUpdate'] = [
                'id' => $lastUpdate['id'],
                'date' => format($lastUpdate['date'])->isoDateTimeWithOffset(),
                'status' => $lastUpdate['status'],
                'message' => PeopleText::wrap($lastUpdate['text']),
                'author' => Str::sanitizeForLLM($lastUpdate['firstname'].' '.$lastUpdate['lastname'], true),
            ];
            $project['status'] = $lastUpdate['status'];
        } else {
            $project['lastUpdate'] = false;
            $project['status'] = '';
        }

        $project['progress'] = $progress;

        $response = "## Project Details\n";
        $result = [
            'id' => $project['id'],
            'name' => Str::sanitizeForLLM($project['name']),
            'details' => PeopleText::wrap($project['details']),
            'clientName' => Str::sanitizeForLLM($project['clientName'] ?? ''),
            'type' => $project['type'],
            'state' => $project['state'],
            'ragStatus' => $project['status'],
            'lastUpdateMessage' => $project['lastUpdate'],
            'start' => $project['start'] ?? 'Not set',
            'end' => $project['end'] ?? 'Not set',
            'progress' => isset($progress['percent']) ? round($progress['percent']).'%' : 'Not calculated',
            'estimatedCompletionDate' => isset($progress['estimatedCompletionDate']) ? strip_tags($progress['estimatedCompletionDate']) : 'Unknown',
        ];
        $response .= Str::toMarkdown($result)."\n";

        return Response::text($response);
    }
}

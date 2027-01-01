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
use Leantime\Domain\Projects\Services\Projects;

/**
 * Searches for projects by name.
 */
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class FindProjectTool extends Tool
{
    public function __construct(
        private readonly Projects $projectService,
    ) {}

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'term' => $schema->string()
                ->description('Search term to find in project names.')
                ->required(),
        ];
    }

    public function name(): string
    {
        return 'findProject';
    }

    public function title(): string
    {
        return 'Find Project';
    }

    public function description(): string
    {
        return 'Searches for projects by name.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $arguments = $request->all();

        if (! isset($arguments['term']) || ! is_string($arguments['term'])) {
            return Response::error('The term argument is required and must be a string.');
        }

        $term = $arguments['term'];
        $projects = $this->projectService->findProject($term);

        if (empty($projects)) {
            return Response::text("No projects found matching: '$term'.");
        }

        $response = "## Projects Matching: '$term'\n";
        foreach ($projects as $project) {
            $result = [
                'id' => $project['id'],
                'name' => Str::sanitizeForLLM($project['name']),
                'clientName' => Str::sanitizeForLLM($project['clientName']),
                'type' => $project['type'],
                'state' => $project['state'],
            ];
            $response .= Str::toMarkdown($result)."\n\n";
        }

        return Response::text($response);
    }
}

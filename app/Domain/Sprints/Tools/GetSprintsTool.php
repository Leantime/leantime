<?php

namespace Leantime\Domain\Sprints\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Core\Exceptions\Contracts\LeantimeExceptionInterface;
use Leantime\Domain\Sprints\Services\Sprints;

/**
 * A project's sprints. Wraps Sprints::getAllSprints().
 */
#[IsReadOnly]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class GetSprintsTool extends Tool
{
    public function __construct(
        private readonly Sprints $sprintsService,
    ) {}

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'projectId' => $schema->integer()
                ->description('Project ID.')
                ->required(),
        ];
    }

    public function name(): string
    {
        return 'getSprints';
    }

    public function title(): string
    {
        return 'Get Sprints';
    }

    public function description(): string
    {
        return 'Lists a project\'s sprints: its own, newest first, then any its program shares with it. Each line has the id, name, first and last day, and whether it is current, upcoming or finished.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $projectId = filter_var($request->get('projectId'), FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);
        if ($projectId === null || $projectId <= 0) {
            return Response::error('Give projectId: the project whose sprints to list.');
        }

        try {
            $sprints = $this->sprintsService->getAllSprints($projectId);
        } catch (LeantimeExceptionInterface $e) {
            return Response::error($e->getClientMessage());
        }

        if ($sprints === []) {
            return Response::text("Project {$projectId} has no sprints, or you can't see it.");
        }

        return Response::text("Sprints in project {$projectId}:\n".implode("\n", array_map(SprintText::line(...), $sprints)));
    }
}

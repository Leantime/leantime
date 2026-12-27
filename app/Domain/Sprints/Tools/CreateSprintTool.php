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
 * Creates a sprint in a project. Wraps Sprints::addSprint().
 */
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class CreateSprintTool extends Tool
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
            'name' => $schema->string()
                ->description('The sprint\'s name, e.g. "Sprint 12" or "Launch week".')
                ->required(),
            'startDate' => $schema->string()
                ->description('First day, YYYY-MM-DD.')
                ->required(),
            'endDate' => $schema->string()
                ->description('Last day, YYYY-MM-DD.')
                ->required(),
        ];
    }

    public function name(): string
    {
        return 'createSprint';
    }

    public function title(): string
    {
        return 'Create Sprint';
    }

    public function description(): string
    {
        return 'Creates a sprint in a project: a name and its first and last day. To-dos join a sprint through their sprint field.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $projectId = filter_var($request->get('projectId'), FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);
        if ($projectId === null || $projectId <= 0) {
            return Response::error('Give projectId: the project the sprint is for.');
        }

        $values = ['projectId' => $projectId];
        foreach (['name', 'startDate', 'endDate'] as $field) {
            $value = $request->get($field);
            if (! is_string($value)) {
                return Response::error("Give {$field}.".($field === 'name' ? '' : ' Use YYYY-MM-DD.'));
            }
            $values[$field] = trim($value);
        }

        try {
            $id = $this->sprintsService->addSprint($values);
        } catch (LeantimeExceptionInterface $e) {
            return Response::error($e->getClientMessage());
        }

        return $id
            ? Response::text("Created sprint #{$id} in project {$projectId}.")
            : Response::error('The sprint could not be saved.');
    }
}

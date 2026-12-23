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
 * Renames a sprint or changes its dates. Wraps Sprints::patch().
 */
#[IsReadOnly(false)]
#[IsDestructive(true)]
#[IsOpenWorld(false)]
class EditSprintTool extends Tool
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
            'id' => $schema->integer()
                ->description('ID of the sprint.')
                ->required(),
            'name' => $schema->string()
                ->description('The new name.'),
            'startDate' => $schema->string()
                ->description('The new first day, YYYY-MM-DD.'),
            'endDate' => $schema->string()
                ->description('The new last day, YYYY-MM-DD.'),
        ];
    }

    public function name(): string
    {
        return 'editSprint';
    }

    public function title(): string
    {
        return 'Edit Sprint';
    }

    public function description(): string
    {
        return 'Renames a sprint or moves its first or last day. Fields left out stay as they are. The sprint stays in its project.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $id = filter_var($request->get('id'), FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);
        if ($id === null || $id <= 0) {
            return Response::error('Give id: the sprint. getSprints lists them.');
        }

        $changes = [];
        foreach (['name', 'startDate', 'endDate'] as $field) {
            $value = $request->get($field);
            if ($value === null) {
                continue;
            }
            if (! is_string($value)) {
                return Response::error("{$field} must be text.");
            }
            $changes[$field] = $value;
        }
        if ($changes === []) {
            return Response::error('Give at least one of name, startDate or endDate.');
        }

        try {
            $saved = $this->sprintsService->patch($id, $changes);
        } catch (LeantimeExceptionInterface $e) {
            return Response::error($e->getClientMessage());
        }

        return $saved
            ? Response::text("Saved sprint #{$id}.")
            : Response::error("There is no sprint with ID {$id}.");
    }
}

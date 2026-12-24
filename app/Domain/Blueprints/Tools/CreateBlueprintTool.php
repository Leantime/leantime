<?php

namespace Leantime\Domain\Blueprints\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Core\Exceptions\Contracts\LeantimeExceptionInterface;
use Leantime\Domain\Blueprints\Services\Blueprints;

/**
 * Creates a Blueprints board. Wraps Blueprints::createBlueprint().
 */
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class CreateBlueprintTool extends Tool
{
    public function __construct(
        private readonly Blueprints $blueprints,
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
            'type' => $schema->string()
                ->description('Board type key, such as swot or lean.')
                ->required(),
            'title' => $schema->string()
                ->description('Board title, up to 255 characters. Unique for this type in the project.')
                ->required(),
            'description' => $schema->string()
                ->description('Optional board description.'),
        ];
    }

    public function name(): string
    {
        return 'createBlueprint';
    }

    public function title(): string
    {
        return 'Create Blueprint';
    }

    public function description(): string
    {
        return 'Creates a Blueprints board (such as a SWOT analysis or a Lean Canvas) in a project. The board starts empty.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $projectId = filter_var($request->get('projectId'), FILTER_VALIDATE_INT);
        if (! is_int($projectId) || $projectId <= 0) {
            return Response::error('projectId must be a project ID.');
        }

        $type = $request->get('type');
        $title = $request->get('title');
        $description = $request->get('description') ?? '';
        if (! is_string($type) || ! is_string($title) || ! is_string($description)) {
            return Response::error('type, title and description must be text.');
        }

        try {
            $id = $this->blueprints->createBlueprint($projectId, $type, $title, $description);
        } catch (LeantimeExceptionInterface $e) {
            return Response::error(Str::sanitizeForLLM($e->getClientMessage(), true));
        }

        return Response::text('Created board '.$id.'.');
    }
}

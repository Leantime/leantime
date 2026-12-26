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
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Domain\Blueprints\Services\Blueprints;

/**
 * Lists a project's Blueprints boards, of every type or one type. Wraps Blueprints::getBlueprints().
 */
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class GetBlueprintsTool extends Tool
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
                ->description('A board type key such as swot or lean. Left out or empty: every type.'),
        ];
    }

    public function name(): string
    {
        return 'getBlueprints';
    }

    public function title(): string
    {
        return 'Get Blueprints';
    }

    public function description(): string
    {
        return 'Lists the Blueprints boards of a project: id, type, title, number of items, created date (UTC) and author. '
            .'Ideas, docs, goals, logic models and whiteboards are not Blueprints boards.';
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

        try {
            $boards = $this->blueprints->getBlueprints($projectId, (string) ($request->get('type') ?? ''));
        } catch (ValidationException $e) {
            return Response::error($e->getClientMessage());
        }

        if ($boards === []) {
            // Not an error: a project can simply have no boards yet.
            return Response::text('There are no Blueprints boards in this project, or Blueprints are switched off there.');
        }

        return Response::text("## Blueprints boards\n".implode('', array_map(
            static fn (array $board): string => Str::toMarkdown([
                'id' => $board['id'],
                'type' => $board['type'].' ('.$board['typeName'].')',
                'title' => $board['title'],
                'items' => $board['items'],
                'created' => $board['created'].' UTC',
                'author' => $board['author'],
            ])."\n\n",
            $boards
        )));
    }
}

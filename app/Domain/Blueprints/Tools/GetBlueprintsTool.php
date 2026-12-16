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
        private Blueprints $blueprints,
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
                ->description('A board type key such as swot or lean. Leave it out for every type.'),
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
        try {
            $boards = $this->blueprints->getBlueprints((int) $request->get('projectId'), (string) ($request->get('type') ?? ''));
        } catch (ValidationException $e) {
            return Response::error($e->getClientMessage());
        }

        if ($boards === []) {
            return Response::text('There are no Blueprints boards here, Blueprints are switched off in this project, or you can\'t view it.');
        }

        return Response::text("## Blueprints boards\n".implode('', array_map(
            static fn (array $board): string => Str::toMarkdown([
                'id' => $board['id'],
                'type' => $board['type'].' ('.$board['typeName'].')',
                'title' => $board['title'],
                'items' => $board['items'],
                'created (UTC)' => $board['created'],
                'author' => $board['author'],
            ])."\n\n",
            $boards
        )));
    }
}

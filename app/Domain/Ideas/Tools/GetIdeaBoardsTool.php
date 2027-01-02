<?php

namespace Leantime\Domain\Ideas\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Domain\Ideas\Services\Ideas;

/**
 * Lists a project's idea boards. Wraps Ideas::getAllBoards().
 */
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class GetIdeaBoardsTool extends Tool
{
    public function __construct(
        private readonly Ideas $ideasService,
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
        return 'getIdeaBoards';
    }

    public function title(): string
    {
        return 'Get Idea Boards';
    }

    public function description(): string
    {
        return 'Lists the idea boards of a project (id and title). Use a board id with getIdeas or createIdea. If there is none, create one with createIdeaBoard.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $boards = $this->ideasService->getAllBoards((int) $request->get('projectId'));

        if ($boards === []) {
            return Response::text('This project has no idea boards yet.');
        }

        return Response::text("## Idea boards\n".implode('', array_map(
            fn (array $board): string => Str::toMarkdown(['id' => (int) $board['id'], 'title' => (string) ($board['title'] ?? '')])."\n\n",
            $boards
        )));
    }
}

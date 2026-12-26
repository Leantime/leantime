<?php

namespace Leantime\Domain\Ideas\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Core\Exceptions\Contracts\LeantimeExceptionInterface;
use Leantime\Domain\Ideas\Services\Ideas;

/**
 * Adds an idea to a board. Wraps Ideas::createIdeaItem().
 */
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsOpenWorld(true)]
class CreateIdeaTool extends Tool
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
            'boardId' => $schema->integer()
                ->description('ID of the idea board the idea goes on.')
                ->required(),
            'title' => $schema->string()
                ->description('The idea, in a few words.')
                ->required(),
            'details' => $schema->string()
                ->description('More about the idea: notes, links, why it matters.'),
            'stage' => $schema->string()
                ->description('Board column: the name the board shows (getIdeas lists them) or its key: idea (default), research, prototype, validation, implemented or deferred. A key is matched first.'),
        ];
    }

    public function name(): string
    {
        return 'createIdea';
    }

    public function title(): string
    {
        return 'Create Idea';
    }

    public function description(): string
    {
        return 'Adds an idea to an idea board and returns its id. The project team is notified, as when an idea is added in Leantime.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $title = trim((string) $request->get('title'));
        if ($title === '') {
            return Response::error('The idea needs a title.');
        }

        try {
            $id = $this->ideasService->createIdeaItem([
                'canvasId' => (int) $request->get('boardId'),
                'box' => (string) ($request->get('stage') ?: 'idea'),
                'description' => $title,
                'data' => (string) ($request->get('details') ?? ''),
                'status' => '',
            ], 0, (int) session('userdata.id'));
        } catch (LeantimeExceptionInterface $e) {
            return Response::error($e->getClientMessage());
        }

        if ($id <= 0) {
            return Response::error('There is no idea board with that ID, or you can\'t see it.');
        }

        return Response::text("Idea created. ID: {$id}");
    }
}

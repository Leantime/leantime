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
 * Creates an idea board in a project. Wraps Ideas::createBoard().
 */
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class CreateIdeaBoardTool extends Tool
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
            'title' => $schema->string()
                ->description('Board title, e.g. "Party inspiration".')
                ->required(),
        ];
    }

    public function name(): string
    {
        return 'createIdeaBoard';
    }

    public function title(): string
    {
        return 'Create Idea Board';
    }

    public function description(): string
    {
        return 'Creates an idea board in a project and returns its id. A project can have several idea boards, each with its own title.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $title = trim((string) $request->get('title'));
        if ($title === '') {
            return Response::error('The board needs a title.');
        }

        try {
            $boardId = $this->ideasService->createBoard($title, (int) $request->get('projectId'), (int) session('userdata.id'));
        } catch (LeantimeExceptionInterface $e) {
            return Response::error($e->getClientMessage());
        }

        if ($boardId <= 0) {
            return Response::error('The board could not be created.');
        }

        return Response::text("Idea board created. ID: {$boardId}");
    }
}

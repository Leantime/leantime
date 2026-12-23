<?php

namespace Leantime\Domain\Ideas\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Core\Exceptions\Contracts\LeantimeExceptionInterface;
use Leantime\Domain\Ideas\Services\Ideas;

/**
 * Changes an idea or moves it to another stage. Wraps Ideas::patchIdeaItem().
 */
#[IsReadOnly(false)]
#[IsDestructive(true)]
#[IsIdempotent]
#[IsOpenWorld(false)]
class EditIdeaTool extends Tool
{
    /** Tool argument => idea column. */
    private const FIELDS = ['title' => 'description', 'details' => 'data', 'stage' => 'box', 'tags' => 'tags'];

    public function __construct(
        private readonly Ideas $ideasService,
    ) {}

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()
                ->description('ID of the idea to change.')
                ->required(),
            'title' => $schema->string()
                ->description('New title.'),
            'details' => $schema->string()
                ->description('New details (replaces the old ones).'),
            'stage' => $schema->string()
                ->description('Move to this board column: the name the board shows (getIdeas lists them) or its key: idea, research, prototype, validation, implemented or deferred. A key is matched first.'),
            'tags' => $schema->string()
                ->description('Tags, separated by commas (replaces the old ones).'),
        ];
    }

    public function name(): string
    {
        return 'editIdea';
    }

    public function title(): string
    {
        return 'Edit Idea';
    }

    public function description(): string
    {
        return 'Changes an idea\'s title, details or tags, or moves it to another stage (board column). Fields left out stay as they are.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $params = [];
        foreach (self::FIELDS as $argument => $column) {
            if ($request->get($argument) !== null) {
                $params[$column] = (string) $request->get($argument);
            }
        }

        if ($params === []) {
            return Response::error('Nothing to change: give a title, details, stage or tags.');
        }

        try {
            $updated = $this->ideasService->patchIdeaItem((int) $request->get('id'), $params);
        } catch (LeantimeExceptionInterface $e) {
            return Response::error($e->getClientMessage());
        }

        return $updated
            ? Response::text('Idea updated.')
            : Response::error('There is no idea with that ID, or you can\'t see it.');
    }
}

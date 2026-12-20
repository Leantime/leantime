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
use Leantime\Core\Support\PeopleText;
use Leantime\Domain\Ideas\Services\Ideas;

/**
 * Lists the ideas on a board, in board order. Wraps Ideas::getBoardItems().
 */
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class GetIdeasTool extends Tool
{
    public function __construct(
        private Ideas $ideasService,
    ) {}

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'boardId' => $schema->integer()
                ->description('ID of the idea board to list.')
                ->required(),
        ];
    }

    public function name(): string
    {
        return 'getIdeas';
    }

    public function title(): string
    {
        return 'Get Ideas';
    }

    public function description(): string
    {
        return 'Lists the ideas on an idea board: id, title, stage, details, tags and milestone. '
            .'The stage is the board column: idea, research, prototype, validation, implemented or deferred (a project can rename the columns).';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $ideas = $this->ideasService->getBoardItems((int) $request->get('boardId'));

        if ($ideas === []) {
            return Response::text('There are no ideas on this board, or you can\'t see it.');
        }

        return Response::text("## Ideas\n".implode('', array_map(fn (array $idea) => Str::toMarkdown([
            'id' => (int) $idea['id'],
            'title' => Str::sanitizeForLLM((string) ($idea['description'] ?? ''), true),
            'stage' => (string) (($idea['box'] ?? '') === '0' ? 'idea' : ($idea['box'] ?? '')),
            'details' => PeopleText::wrap($idea['data'] ?? ''),
            'tags' => (string) ($idea['tags'] ?? ''),
            'milestone' => (string) ($idea['milestoneHeadline'] ?? ''),
            'comments' => (int) ($idea['commentCount'] ?? 0),
        ])."\n\n", $ideas)));
    }
}

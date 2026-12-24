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
        private readonly Ideas $ideasService,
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
            .'The stage is the board column, as the board names it, with its key in brackets, for example In Review (validation). '
            .'A project can rename the columns; the keys stay idea, research, prototype, validation, implemented and deferred.';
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

        return Response::text("## Ideas\n".implode('', array_map(fn (array $idea): string => Str::toMarkdown([
            'id' => (int) $idea['id'],
            'title' => Str::sanitizeForLLM((string) ($idea['description'] ?? ''), true),
            'stage' => $this->stage($idea),
            'details' => PeopleText::wrap($idea['data'] ?? ''),
            'tags' => (string) ($idea['tags'] ?? ''),
            'milestone' => (string) ($idea['milestoneHeadline'] ?? ''),
            'comments' => (int) ($idea['commentCount'] ?? 0),
        ])."\n\n", $ideas)));
    }

    /**
     * The column as the board names it, with its key: "In Review (validation)".
     *
     * @param  array<string, mixed>  $idea
     */
    private function stage(array $idea): string
    {
        $key = (string) ($idea['stage'] ?? '');
        $name = Str::sanitizeForLLM((string) ($idea['stageName'] ?? ''), true);

        return $name === '' ? $key : $name.' ('.$key.')';
    }
}

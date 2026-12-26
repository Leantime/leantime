<?php

namespace Leantime\Domain\Comments\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Core\Exceptions\Contracts\LeantimeExceptionInterface;
use Leantime\Domain\Comments\Services\Comments;

/**
 * Replaces a comment's text. Wraps Comments::editComment(), which allows the comment's author and
 * people who can moderate comments in its project.
 */
#[IsReadOnly(false)]
#[IsDestructive(true)]
#[IsOpenWorld(false)]
class EditCommentTool extends Tool
{
    public function __construct(
        private readonly Comments $commentsService,
    ) {}

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()
                ->description('ID of the comment.')
                ->required(),
            'text' => $schema->string()
                ->description('The new text, replacing the old: HTML, or plain text (line breaks and "- " bullet lines are kept).')
                ->required(),
        ];
    }

    public function name(): string
    {
        return 'editComment';
    }

    public function title(): string
    {
        return 'Edit Comment';
    }

    public function description(): string
    {
        return 'Replaces the text of a comment, project update, decision or work summary. Your own comments can be changed, and anyone\'s if your role can moderate comments in that project. The old text is not kept.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $id = filter_var($request->get('id'), FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);
        if (is_bool($request->get('id')) || $id === null || $id <= 0) {
            return Response::error('Give id: the comment\'s ID, from getComments.');
        }

        $text = $request->get('text');
        if (! is_string($text) || trim($text) === '') {
            return Response::error('The new comment text is empty. To remove a comment, use deleteComment.');
        }

        try {
            $saved = $this->commentsService->editComment(['text' => $text], $id);
        } catch (LeantimeExceptionInterface $e) {
            return Response::error($e->getClientMessage());
        }

        return $saved
            ? Response::text("Comment #{$id} now has the new text.")
            : Response::error(self::cantChange($id));
    }

    /**
     * Why a comment wasn't changed or deleted: it doesn't exist, or the person may not change it.
     * The two aren't told apart, so an ID can't be used to find out whether a comment exists.
     */
    public static function cantChange(int $id): string
    {
        return "There is no comment #{$id}, or you can't change it: you can change your own comments, and others' only if your role can moderate comments in that project.";
    }
}

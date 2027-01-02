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
 * Deletes a comment and the replies in its thread, after confirm: true. Wraps
 * Comments::deleteComment(), which allows the comment's author and people who can moderate
 * comments in its project.
 */
#[IsReadOnly(false)]
#[IsDestructive(true)]
#[IsOpenWorld(false)]
class DeleteCommentTool extends Tool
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
            'confirm' => $schema->boolean()
                ->description('Whether the person has confirmed deleting this comment and its replies. Without true, nothing is deleted.'),
        ];
    }

    public function name(): string
    {
        return 'deleteComment';
    }

    public function title(): string
    {
        return 'Delete Comment';
    }

    public function description(): string
    {
        return 'Deletes a comment, project update, decision or work summary for good, together with every reply in its thread, also replies by other people. It can\'t be undone. Nothing is deleted without confirm: true. Your own comments can be deleted, and anyone\'s if your role can moderate comments in that project.';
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

        if ($request->get('confirm') !== true) {
            return Response::error("Nothing was deleted. Deleting comment #{$id} also deletes every reply in its thread, and it can't be undone. Ask the person to confirm, then call deleteComment again with confirm: true.");
        }

        try {
            $deleted = $this->commentsService->deleteComment($id);
        } catch (LeantimeExceptionInterface $e) {
            return Response::error($e->getClientMessage());
        }

        return $deleted
            ? Response::text("Deleted comment #{$id} and the replies in its thread.")
            : Response::error(EditCommentTool::cantChange($id));
    }
}

<?php

namespace Leantime\Domain\Comments\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Core\Exceptions\Contracts\LeantimeExceptionInterface;
use Leantime\Core\Support\PeopleText;
use Leantime\Domain\Comments\Services\Comments;

/**
 * Get all comments for a specific entity.
 */
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class GetCommentsTool extends Tool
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
            'module' => $schema->string()
                ->description('Module type (ticket, project, goal, etc.).')
                ->required(),
            'entityId' => $schema->integer()
                ->description('ID of the entity to get comments for.')
                ->required(),
            'commentOrder' => $schema->integer()
                ->description('Order of comments (0 = newest first, 1 = oldest first).'),
        ];
    }

    public function name(): string
    {
        return 'getComments';
    }

    public function title(): string
    {
        return 'Get Comments';
    }

    public function description(): string
    {
        return 'Gets all comments on a to-do, project, doc, idea, goal or board item, with each comment\'s replies listed under it. To answer a comment, pass its ID as parentId to addComment.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $arguments = $request->all();

        $module = $arguments['module'];
        $entityId = (int) ($arguments['entityId'] ?? 0);
        $commentOrder = (int) ($arguments['commentOrder'] ?? 0);

        // Strict: an unknown module or a missing entity is an error, not "no comments".
        // parent -1 reads every comment, replies included, in one query.
        try {
            $comments = $this->commentsService->getComments($module, $entityId, $commentOrder, -1, strict: true);
        } catch (LeantimeExceptionInterface $e) {
            return Response::error($e->getClientMessage());
        }

        if (empty($comments)) {
            return Response::text("No comments found for {$module} ID: {$entityId}");
        }

        // Threads are one level deep: each reply sits under the comment it answers, oldest first.
        $threads = [];
        $replies = [];
        foreach ($comments as $comment) {
            $parentId = (int) ($comment['commentParent'] ?? 0);
            if ($parentId > 0) {
                $replies[$parentId][] = $comment;
            } else {
                $threads[] = $comment;
            }
        }

        $response = "## Comments for {$module} #{$entityId}\n";
        foreach ($threads as $comment) {
            $response .= Str::toMarkdown($this->commentFields($comment))."\n";

            $answers = $replies[(int) $comment['id']] ?? [];
            unset($replies[(int) $comment['id']]);
            usort($answers, self::oldestFirst(...));
            if ($answers !== []) {
                $response .= '### Replies to comment #'.$comment['id']."\n";
                foreach ($answers as $reply) {
                    $response .= Str::toMarkdown($this->commentFields($reply))."\n";
                }
            }
        }

        // Replies whose first comment was deleted still belong to the discussion.
        foreach ($replies as $parentId => $orphans) {
            $response .= "### Replies to deleted comment #{$parentId}\n";
            usort($orphans, self::oldestFirst(...));
            foreach ($orphans as $reply) {
                $response .= Str::toMarkdown($this->commentFields($reply))."\n";
            }
        }

        return Response::text($response);
    }

    /**
     * Sorts replies oldest first, by date and then id.
     *
     * @param  array<string, mixed>  $a  A comment row.
     * @param  array<string, mixed>  $b  A comment row.
     */
    private static function oldestFirst(array $a, array $b): int
    {
        return strcmp((string) $a['date'], (string) $b['date']) ?: ((int) $a['id'] <=> (int) $b['id']);
    }

    /**
     * The fields shown for one comment.
     *
     * @param  array<string, mixed>  $comment  A comment row.
     * @return array<string, mixed>
     */
    private function commentFields(array $comment): array
    {
        return [
            'id' => $comment['id'],
            'text' => PeopleText::wrap($comment['text']),
            'date' => format($comment['date'])->isoDateTimeWithOffset(),
            'userId' => $comment['userId'],
            'author' => $comment['firstname'].' '.$comment['lastname'],
            'status' => $comment['status'] ?: 'None',
        ];
    }
}

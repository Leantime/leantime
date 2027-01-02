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
 * Add a new comment to a specific entity.
 */
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsOpenWorld(true)]
class AddCommentTool extends Tool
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
            'text' => $schema->string()
                ->description('Comment text: HTML, or plain text (line breaks and "- " bullet lines are kept).')
                ->required(),
            'module' => $schema->string()
                ->description('Module type: ticket (a to-do or milestone), project, article (wiki), idea, goal or {type}canvasitem.')
                ->required(),
            'entityId' => $schema->integer()
                ->description('ID of the entity to add comment to.')
                ->required(),
            'status' => $schema->string()
                ->description('Status indicator for project updates (green, yellow, red). Only used for project comments.'),
            // Integer or string, so whatever the client sends reaches the service, which refuses anything
            // that isn't a whole comment id (40.9 is not comment #40).
            'parentId' => $schema->union(['integer', 'string'])
                ->description('To reply in a thread: the ID of the comment you\'re answering (a whole number, from getComments). Leave out to start a new comment.'),
            // The same union: the service refuses anything that isn't the id of someone who can be asked.
            'questionFor' => $schema->union(['integer', 'string'])
                ->description('To ask someone a question on a to-do or milestone: the user ID of the person asked (from getUsersAssignedToProject). They get a notice, and the comment shows as a question until they reply. Not for replies, and not for yourself.'),
        ];
    }

    public function name(): string
    {
        return 'addComment';
    }

    public function title(): string
    {
        return 'Add Comment';
    }

    public function description(): string
    {
        return 'Adds a comment to a to-do, project, doc, idea, goal or board item. To answer a comment, send its ID as parentId: the reply goes into that comment\'s thread. To ask one person a question on a to-do or milestone, send their user ID as questionFor. Returns the new comment\'s ID.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $arguments = $request->all();

        $module = (string) ($arguments['module'] ?? '');
        $entityId = (int) ($arguments['entityId'] ?? 0);

        if (trim((string) ($arguments['text'] ?? '')) === '') {
            return Response::error('The comment text is empty.');
        }

        $values = [
            'text' => (string) $arguments['text'],
            // Passed as given, so the service can refuse a parent id that isn't a number.
            'father' => $arguments['parentId'] ?? 0,
            'status' => ($arguments['status'] ?? ''),
            'questionFor' => $arguments['questionFor'] ?? null,
        ];

        // The service resolves (and access-checks) the entity from module + id, normalizes module
        // aliases such as "tickets"/"goal", and reports unknown modules or missing entities as
        // errors. A placeholder entity used to be passed for unknown modules, which stored
        // comments under modules nothing reads (#3704).
        try {
            $result = $this->commentsService->addComment($values, $module, $entityId);
        } catch (LeantimeExceptionInterface $e) {
            return Response::error($e->getClientMessage());
        }

        if ($result) {
            $parentId = (int) ($arguments['parentId'] ?? 0);
            $where = $parentId > 0 ? "a reply in the thread of comment #{$parentId} on" : 'added to';

            $asked = ($arguments['questionFor'] ?? '') === '' ? '' : ", as a question for user #{$arguments['questionFor']}";

            return Response::text("Comment #{$result} is {$where} {$module} #{$entityId}{$asked}.");
        }

        return Response::error('Failed to add comment. Please check the provided information.');
    }
}

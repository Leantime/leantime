<?php

namespace Leantime\Domain\Comments\Events;

use Leantime\Core\Events\Concerns\InteractsWithEvents;
use Leantime\Core\Events\Contracts\LeantimeEvent;

/**
 * Fired after a comment was stored on any entity (ticket, project, idea, canvas item, ...).
 *
 * Introduced with the class-based event system, so it has no legacy string name.
 */
final readonly class CommentAdded implements LeantimeEvent
{
    use InteractsWithEvents;

    /**
     * @param  int  $commentId  The id of the new comment.
     * @param  string  $module  The comment module (ticket, project, idea, {type}canvasitem, ...).
     * @param  int  $moduleId  The id of the commented entity.
     * @param  int|null  $projectId  The project the comment was authorized against, when known.
     * @param  bool  $isReply  Whether the comment replies to another comment.
     * @param  bool  $hasMention  Whether the comment @mentions a user.
     */
    public function __construct(
        public int $commentId,
        public string $module,
        public int $moduleId,
        public ?int $projectId,
        public bool $isReply = false,
        public bool $hasMention = false,
    ) {}
}

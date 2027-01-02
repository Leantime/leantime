<?php

namespace Leantime\Domain\Projects\Events;

use Leantime\Core\Events\Concerns\InteractsWithEvents;
use Leantime\Core\Events\Contracts\LeantimeEvent;

/**
 * Fired after a project status update (a project comment carrying a status) was posted. CommentAdded fires as well.
 *
 * Introduced with the class-based event system, so it has no legacy string name.
 */
final readonly class ProjectStatusUpdatePosted implements LeantimeEvent
{
    use InteractsWithEvents;

    /**
     * @param  int  $projectId  The project the update was posted on.
     * @param  int  $commentId  The id of the status update comment.
     * @param  string  $status  The posted status (green, yellow, red, ...).
     */
    public function __construct(
        public int $projectId,
        public int $commentId,
        public string $status,
    ) {}
}

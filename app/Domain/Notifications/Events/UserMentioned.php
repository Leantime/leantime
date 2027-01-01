<?php

namespace Leantime\Domain\Notifications\Events;

use Leantime\Core\Events\Concerns\InteractsWithEvents;
use Leantime\Core\Events\Contracts\LeantimeEvent;

/**
 * Fired once per mentioned user that was actually notified (in-app + email) about an @mention.
 *
 * Introduced with the class-based event system, so it has no legacy string name.
 */
final readonly class UserMentioned implements LeantimeEvent
{
    use InteractsWithEvents;

    /**
     * @param  int  $mentionedUserId  The user who was mentioned.
     * @param  string  $module  The module the mention lives in (comments, tickets, projects, canvas).
     * @param  int|null  $moduleId  The id of the entity holding the mention.
     * @param  int|null  $projectId  The project of the notification, when known.
     */
    public function __construct(
        public int $mentionedUserId,
        public string $module,
        public ?int $moduleId,
        public ?int $projectId,
    ) {}
}

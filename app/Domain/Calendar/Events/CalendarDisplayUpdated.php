<?php

namespace Leantime\Domain\Calendar\Events;

use Leantime\Core\Events\Concerns\InteractsWithClientEvents;
use Leantime\Core\Events\Concerns\InteractsWithEvents;
use Leantime\Core\Events\Contracts\EmitsClientEvent;
use Leantime\Core\Events\Contracts\LeantimeEvent;

/**
 * Fired after someone changed what their calendars show ("Hide done to-dos"). On htmx requests it
 * also tells the browser (lt:calendar:display.updated), so another calendar on the page follows.
 */
final class CalendarDisplayUpdated implements EmitsClientEvent, LeantimeEvent
{
    use InteractsWithClientEvents, InteractsWithEvents;

    public const CLIENT_EVENT = 'lt:calendar:display.updated';

    /**
     * @param  int  $userId  Whose calendars changed.
     */
    public function __construct(
        public readonly int $userId,
    ) {}
}

<?php

namespace Leantime\Domain\Reminders;

use Illuminate\Console\Scheduling\Schedule;
use Leantime\Core\Events\EventDispatcher;

// Weekly and morning summaries. Every five minutes: each run queues the summaries that have come
// due, so a missed run catches up; the scheduler's queue run (Queue/register.php) sends them. Never
// two runs at once, and on one server only where the cache store can share locks between servers,
// so the same people aren't looked up twice. The overlap lock expires after 10 minutes.
//
// The weekly kind is queued first: when someone's morning summary is due in the same run, the
// weekly message includes it and counts as both, so the morning job then skips them.
EventDispatcher::add_event_listener('leantime.core.console.consolekernel.schedule.cron', function ($params) {
    if (get_class($scheduler = $params['schedule']) !== Schedule::class) {
        return;
    }

    $scheduler
        // Returns nothing: schedule:test reads a returned 2 or 3 as "failed" / "skipped".
        ->call(function (): void {
            app()->make(Services\WeeklySummaryDispatcher::class)->run();
            app()->make(Services\ReminderDispatcher::class)->run();
        })
        ->everyFiveMinutes()
        ->name('reminders:dispatch')
        ->withoutOverlapping(10)
        ->onOneServer();
});

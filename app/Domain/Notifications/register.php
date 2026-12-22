<?php

use Illuminate\Console\Scheduling\Schedule;
use Leantime\Core\Events\EventDispatcher;
use Leantime\Domain\Notifications\Listeners\NotifyAssignee;
use Leantime\Domain\Notifications\Listeners\NotifyProjectMember;
use Leantime\Domain\Notifications\Listeners\NotifyProjectUsers;
use Leantime\Domain\Notifications\Services\ReminderDispatcher;
use Leantime\Domain\Notifications\Services\WebhookQueue;
use Leantime\Domain\Notifications\Services\WeeklySummaryDispatcher;
use Leantime\Domain\Projects\Events\ProjectMemberAdded;
use Leantime\Domain\Tickets\Events\TicketAssigned;

EventDispatcher::add_event_listener('leantime.domain.projects.services.projects.notifyProjectUsers.notifyProjectUsers', NotifyProjectUsers::class);

// "Assigned to you": the one person a to-do was assigned to, on every assignment from the web or the app.
EventDispatcher::add_event_listener(TicketAssigned::class, NotifyAssignee::class);

// "Added you to a project": the one person who joined a project's team.
EventDispatcher::add_event_listener(ProjectMemberAdded::class, NotifyProjectMember::class);

// Scheduled jobs.
EventDispatcher::add_event_listener('leantime.core.console.consolekernel.schedule.cron', function ($params): void {

    if (get_class($scheduler = $params['schedule']) !== Schedule::class) {
        return;
    }

    // Personal webhooks drain their own queue channel every minute, independent of the DEFAULT
    // queue. The overlap lock expires after 10 minutes, so a run that crashed holding it stalls
    // deliveries for at most that long instead of Laravel's default 24 hours.
    $scheduler
        ->call(fn () => app()->make(WebhookQueue::class)->processQueue())
        ->everyMinute()
        ->name('queue:webhooks')
        ->withoutOverlapping(10);

    // Weekly and morning summaries. Every five minutes: each run queues the summaries that have
    // come due, so a missed run catches up; the scheduler's queue run (Queue/register.php) sends
    // them. Never two runs at once, and on one server only where the cache store can share locks
    // between servers, so the same people aren't looked up twice. The overlap lock expires after
    // 10 minutes.
    //
    // The weekly kind is queued first: when someone's morning summary is due in the same run, the
    // weekly message includes it and counts as both, so the morning job then skips them.
    $scheduler
        // Returns nothing: schedule:test reads a returned 2 or 3 as "failed" / "skipped".
        ->call(function (): void {
            app()->make(WeeklySummaryDispatcher::class)->run();
            app()->make(ReminderDispatcher::class)->run();
        })
        ->everyFiveMinutes()
        ->name('reminders:dispatch')
        ->withoutOverlapping(10)
        ->onOneServer();
});

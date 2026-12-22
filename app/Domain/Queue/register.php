<?php

namespace Leantime\Domain\Queue;

use Illuminate\Console\Scheduling\Schedule;
use Leantime\Core\Console\ConsoleKernel;
use Leantime\Core\Events\EventDispatcher;
use Leantime\Domain\Queue\Workers\Workers;

EventDispatcher::add_event_listener('leantime.core.console.consolekernel.schedule.cron', function ($params): void {

    if (get_class($scheduler = $params['schedule']) !== Schedule::class) {
        return;
    }

    $scheduler
        ->call(fn () => app()->make(Services\Queue::class)->processQueue(Workers::EMAILS))
        ->name('queue:emails')
        ->everyMinute();

    $scheduler
        ->call(fn () => app()->make(Services\Queue::class)->processQueue(Workers::HTTPREQUESTS))
        ->name('queue:httprequests')
        ->everyFiveMinutes();

    $scheduler
        ->call(fn () => app()->make(Services\Queue::class)->processQueue(Workers::DEFAULT))
        ->name('queue:default')
        ->everyFiveMinutes();

    // Laravel's job queue (zp_jobs): queued jobs such as scheduled summaries. Every minute the
    // scheduler runs a worker until the queue is empty, so jobs run wherever the scheduler runs:
    // schedule:work (Docker), cron, or the request-based scheduler. A separate `queue:work`
    // process can share the work. In this process, so it needs no shell; --timeout=0 because a
    // job timeout would end the scheduler's own process. --max-time stops it from starting new
    // jobs after four minutes; the next minute's run continues.
    $scheduler
        ->call(function (): void {
            app()->make(ConsoleKernel::class)->call('queue:work', [
                '--stop-when-empty' => true,
                '--max-time' => 240,
                '--timeout' => 0,
                '--tries' => 1,
            ]);
        })
        ->name('queue:work')
        ->everyMinute()
        ->withoutOverlapping(5)
        ->onOneServer();
});

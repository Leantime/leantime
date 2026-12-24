<?php

use Illuminate\Console\Scheduling\Schedule;
use Leantime\Core\Events\EventDispatcher;
use Leantime\Domain\Cron\Services\Cron;
use Leantime\Domain\Cron\Services\MissedJobs;

// After every domain and plugin has added its jobs, so a late priority.
EventDispatcher::add_event_listener('leantime.core.console.consolekernel.schedule.cron', function ($params): void {

    if (get_class($schedule = $params['schedule']) !== Schedule::class) {
        return;
    }

    app()->make(MissedJobs::class)->prepare($schedule, startedByPage: app()->bound(Cron::STARTED_BY_PAGE));
}, 1000);

<?php

use Illuminate\Console\Scheduling\Schedule;
use Leantime\Core\Events\EventDispatcher;
use Leantime\Domain\Cron\Services\Cron;
use Leantime\Domain\Cron\Services\MissedJobs;

// After every domain and plugin has added its jobs, so a late priority.
EventDispatcher::add_event_listener('leantime.core.console.consolekernel.schedule.cron', function ($params) {

    if (get_class($schedule = $params['schedule']) !== Schedule::class) {
        return;
    }

    $missedJobs = app()->make(MissedJobs::class);

    // First, because a missed job is given another schedule below.
    $missedJobs->rememberRuns($schedule);

    if (app()->bound(Cron::STARTED_BY_PAGE)) {
        $missedJobs->makeMissedJobsDue($schedule);
    }
}, 1000);

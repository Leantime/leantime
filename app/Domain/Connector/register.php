<?php

use Illuminate\Console\Scheduling\Schedule;
use Leantime\Core\Events\EventDispatcher;
use Leantime\Domain\Connector\Services\FullImportRun;

// A file with everyone's work doesn't stay when someone leaves "Import everything" halfway.
EventDispatcher::add_event_listener('leantime.core.console.consolekernel.schedule.cron', function ($params): void {

    if (get_class($scheduler = $params['schedule']) !== Schedule::class) {
        return;
    }

    $scheduler
        ->call(fn () => FullImportRun::deleteExpired())
        ->daily()
        ->name('connector:fullImportCleanup');
});

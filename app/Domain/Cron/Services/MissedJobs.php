<?php

namespace Leantime\Domain\Cron\Services;

use Cron\CronExpression;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;

/**
 * Lets scheduled jobs run late on installs without a scheduler.
 *
 * Laravel only runs a job in the exact minute it's due: at :00, :05 and :10 for "every five
 * minutes", at midnight for "daily". A scheduler asks every minute, so it never misses one. An open
 * page only asks every five minutes, at any minute, so it could miss the same jobs every time.
 *
 * So each run is remembered, whoever started it, and a run started by a page also takes the jobs
 * that came due since they last ran. A job that a scheduler already ran isn't run again.
 *
 * Not part of the JSON-RPC surface.
 */
class MissedJobs
{
    private const EVERY_MINUTE = '* * * * *';

    /**
     * Remembers when each job runs. Jobs that run every minute can't be missed. Call it before
     * {@see makeMissedJobsDue()}, which gives missed jobs another schedule.
     */
    public function rememberRuns(Schedule $schedule): void
    {
        foreach ($this->jobs($schedule) as $job) {
            $job->before(fn () => Cache::forever($this->key($job), Date::now()->getTimestamp()));
        }
    }

    /**
     * Makes the jobs due now that came due since they last ran.
     */
    public function makeMissedJobsDue(Schedule $schedule): void
    {
        $now = Date::now();

        foreach ($this->jobs($schedule) as $job) {
            if ($job->isDue(app())) {
                continue;
            }

            $lastRun = Cache::get($this->key($job));

            if ($lastRun === null) {
                // Never seen before, so there is nothing to have missed yet. Count from here.
                Cache::forever($this->key($job), $now->getTimestamp());

                continue;
            }

            $wasDue = (new CronExpression($job->expression))
                ->getPreviousRunDate($now->toDateTimeImmutable(), 0, true, $this->timezone($job))
                ->getTimestamp();

            // The claim keeps two people's pages from both running it.
            if ($wasDue > (int) $lastRun && Cache::add($this->key($job).'.'.$wasDue, true, now()->addDay())) {
                $job->cron(self::EVERY_MINUTE);
            }
        }
    }

    /**
     * The jobs that don't run every minute.
     *
     * @return list<Event>
     */
    private function jobs(Schedule $schedule): array
    {
        return array_values(array_filter(
            $schedule->events(),
            fn (Event $job): bool => $job->expression !== self::EVERY_MINUTE
        ));
    }

    private function key(Event $job): string
    {
        return 'cron.lastRun.'.sha1($job->description ?? $job->command ?? $job->mutexName());
    }

    /**
     * The timezone Laravel reads the job's schedule in.
     */
    private function timezone(Event $job): string
    {
        $timezone = $job->timezone ?: date_default_timezone_get();

        return $timezone instanceof \DateTimeZone ? $timezone->getName() : (string) $timezone;
    }
}

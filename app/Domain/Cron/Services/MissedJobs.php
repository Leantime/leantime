<?php

namespace Leantime\Domain\Cron\Services;

use Cron\CronExpression;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;

/**
 * Lets scheduled jobs run late on installs without a scheduler.
 *
 * Laravel only runs a job in the exact minute it's due: at :00, :05 and :10 for "every five
 * minutes", at midnight for "daily". A scheduler asks every minute, so it never misses one. An open
 * page only asks every five minutes, at any minute, so it could miss the same jobs every time.
 *
 * So each run is remembered, whoever started it. A run started by a page also takes the jobs that
 * came due since they last ran, and each time a job is due, it runs once: a page doesn't repeat
 * what a scheduler ran, or the other way around.
 *
 * Not part of the JSON-RPC surface.
 */
class MissedJobs
{
    private const EVERY_MINUTE = '* * * * *';

    /**
     * Prepares the jobs that don't run every minute. Those that do can't be missed. A closure
     * without a name can't be told apart from another one, so it isn't remembered: it runs when
     * Laravel says it's due.
     *
     * @param  bool  $startedByPage  Whether a page visit, not a scheduler, starts this run.
     */
    public function prepare(Schedule $schedule, bool $startedByPage): void
    {
        foreach ($schedule->events() as $job) {
            if ($job->expression === self::EVERY_MINUTE || $this->identity($job) === null) {
                continue;
            }

            $wasDue = $this->lastTimeDue($job);

            if ($startedByPage && ! $job->isDue(app()) && $this->wasMissed($job, $wasDue)) {
                $job->cron(self::EVERY_MINUTE);
            }

            // Asked right before the job would run.
            $job->when(fn (): bool => $this->claim($job, $wasDue));
        }
    }

    /**
     * Whether a job came due since it last ran.
     */
    private function wasMissed(Event $job, int $wasDue): bool
    {
        try {
            $firstSeenKey = $this->key($job).'.firstSeen';
            $lastRun = Cache::get($this->key($job)) ?? Cache::get($firstSeenKey);

            if ($lastRun === null) {
                // Never seen before, so there is nothing to have missed yet. Count from here. Kept apart
                // from the last run, so a scheduler that already picked this job still runs it.
                Cache::forever($firstSeenKey, Date::now()->getTimestamp());

                return false;
            }

            return $wasDue > (int) $lastRun;
        } catch (\Throwable $e) {
            Log::error('Couldn\'t read when a scheduled job last ran: '.$e->getMessage());

            return false;
        }
    }

    /**
     * Records that a job runs now, unless it already ran since it was last due. The lock keeps two
     * runs at the same moment from both getting it. When the cache doesn't work, the job runs:
     * twice is better than never.
     */
    private function claim(Event $job, int $wasDue): bool
    {
        try {
            return (bool) Cache::lock($this->key($job).'.lock', 10)->get(function () use ($job, $wasDue): bool {
                if ((int) Cache::get($this->key($job)) >= $wasDue) {
                    return false;
                }

                Cache::forever($this->key($job), Date::now()->getTimestamp());

                return true;
            });
        } catch (\Throwable $e) {
            Log::error('Couldn\'t record a scheduled job\'s run: '.$e->getMessage());

            return true;
        }
    }

    /**
     * The last time the job was due, up to and including this minute.
     */
    private function lastTimeDue(Event $job): int
    {
        // The timezone Laravel reads the job's schedule in.
        $timezone = $job->timezone ?: date_default_timezone_get();

        return (new CronExpression($job->expression))
            ->getPreviousRunDate(
                Date::now()->toDateTimeImmutable(),
                0,
                true,
                $timezone instanceof \DateTimeZone ? $timezone->getName() : (string) $timezone
            )
            ->getTimestamp();
    }

    private function identity(Event $job): ?string
    {
        return $job->description ?? $job->command;
    }

    private function key(Event $job): string
    {
        return 'cron.lastRun.'.sha1((string) $this->identity($job));
    }
}

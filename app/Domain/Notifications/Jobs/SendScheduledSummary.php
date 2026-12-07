<?php

namespace Leantime\Domain\Notifications\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Leantime\Domain\Notifications\Contracts\ScheduledSummary;
use Leantime\Domain\Notifications\Services\ScheduledSummaries;

/**
 * Sends one person's scheduled summary (morning, weekly) for one period. Queued by
 * {@see ScheduledSummaries::queueDue()}; the work is {@see ScheduledSummaries::sendOne()}.
 */
class SendScheduledSummary implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /**
     * A few tries. The send never throws (failures are logged and the person stays due), so a
     * second try only happens when a worker picked the job up again because the first one took
     * longer than the queue's retry_after; the inbox check under the send lock stops a second
     * summary. A summary is for a moment, so the period check ends it once it's stale.
     */
    public int $tries = 3;

    /**
     * How long this job keeps another one for the same person and period out of the queue. Longer
     * than any summary window, so the scheduled runs queue it once while it waits; the lock goes
     * as soon as the job has run.
     */
    public int $uniqueFor = 4 * 60 * 60;

    /**
     * @param  string  $kind  A {@see ScheduledSummary} class name. It is stored in the queue table, so
     *                        {@see handle()} checks it again before building anything from it.
     * @param  string  $periodStartUtc  The period this summary is for (see ScheduledSummary::periodStartIfDue()).
     */
    public function __construct(
        public string $kind,
        public int $userId,
        public string $periodStartUtc,
    ) {}

    public function uniqueId(): string
    {
        return $this->kind.':'.$this->userId.':'.$this->periodStartUtc;
    }

    public function handle(ScheduledSummaries $summaries): void
    {
        // The class name comes from the queue table: only a summary kind is ever built from it.
        if (! is_a($this->kind, ScheduledSummary::class, true)) {
            Log::warning('Scheduled summary job for an unknown kind: '.$this->kind);

            return;
        }

        $summaries->sendOne(app()->make($this->kind), $this->userId, $this->periodStartUtc);
    }
}

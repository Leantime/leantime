<?php

namespace Leantime\Domain\Notifications\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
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
     * One try. A summary is for a moment: one that failed is queued again by the next scheduled
     * run while it is still due, and not after.
     */
    public int $tries = 1;

    /**
     * How long this job keeps another one for the same person and period out of the queue. Longer
     * than any summary window, so the scheduled runs queue it once while it waits; the lock goes
     * as soon as the job has run.
     */
    public int $uniqueFor = 4 * 60 * 60;

    /**
     * @param  class-string<ScheduledSummary>  $kind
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

    /**
     * One summary of a kind being sent to a person at a time, even with more than one worker:
     * a second one waits for nothing and is dropped (the inbox check would stop it anyway).
     *
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping($this->kind.':'.$this->userId))->dontRelease()->expireAfter(120)];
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

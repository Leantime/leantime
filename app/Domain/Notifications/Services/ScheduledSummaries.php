<?php

namespace Leantime\Domain\Notifications\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Leantime\Domain\Notifications\Contracts\ScheduledSummary;
use Leantime\Domain\Notifications\Jobs\SendScheduledSummary;

/**
 * Sends scheduled summaries (the morning summary, a weekly one) through Laravel's queue.
 *
 * A kind's scheduled job calls {@see queueDue()}: it finds who is due and has no summary yet this
 * period, and queues one {@see SendScheduledSummary} per person. Nothing is built there, so it is
 * quick. The scheduler works through the queue every minute (Queue/register.php), so this works
 * the same with schedule:work (Docker), cron and the request-based scheduler; a separate
 * `queue:work` process works too.
 *
 * Each job calls {@see sendOne()}, which checks again that the summary is still due and unsent
 * (the job may have waited), builds it, writes the inbox row and then emails and pushes. One
 * queued job per person and period at a time (ShouldBeUnique), and one being sent per person at a
 * time (WithoutOverlapping), so a person gets at most one summary per period.
 */
class ScheduledSummaries
{
    /** How many users are read at a time while queueing. */
    public const USERS_PER_CHUNK = 200;

    /**
     * Queues this kind's summary for everyone it's due for and who hasn't had it this period.
     *
     * @param  CarbonImmutable|null  $nowUtc  The time to check against; now when null.
     * @return int How many people were due (each has a job queued or already waiting).
     */
    public function queueDue(ScheduledSummary $kind, ?CarbonImmutable $nowUtc = null): int
    {
        $nowUtc ??= CarbonImmutable::now('UTC');

        if (! $kind->startRun($nowUtc)) {
            return 0;
        }

        $queued = 0;
        $afterId = 0;

        while (($users = $kind->usersAfter($afterId, self::USERS_PER_CHUNK)) !== []) {
            $afterId = (int) end($users)['id'];
            $settings = $kind->settingsFor(array_column($users, 'id'));

            // Who is due now, and since when their current period started.
            $since = [];
            foreach ($users as $user) {
                $mine = $settings[$user['id']] ?? null;
                $periodStart = $mine === null ? null : $kind->periodStartIfDue($mine, $nowUtc);
                if ($periodStart !== null) {
                    $since[(int) $user['id']] = $periodStart;
                }
            }

            $alreadySent = $since === [] ? [] : $kind->sentSince($since);

            foreach ($since as $userId => $periodStart) {
                if (! isset($alreadySent[$userId])) {
                    SendScheduledSummary::dispatch($kind::class, $userId, $periodStart);
                    $queued++;
                }
            }

            if (count($users) < self::USERS_PER_CHUNK) {
                break;
            }
        }

        return $queued;
    }

    /**
     * Sends one person's summary for one period, if it is still due and not sent yet. Run by
     * {@see SendScheduledSummary}.
     *
     * The job may have waited in the queue, so this checks again: the person's settings now, still
     * the same period and inside its window (a morning summary that waited until the afternoon is
     * stale), and no inbox row yet. Then it builds the summary, writes the inbox row, and emails
     * and pushes. A failure is logged and nothing more is sent; the person stays due, so the next
     * scheduled run queues them again.
     *
     * @param  string  $periodStartUtc  The period the job was queued for.
     * @param  CarbonImmutable|null  $nowUtc  The send time; now when null.
     * @return bool Whether a summary went out.
     */
    public function sendOne(ScheduledSummary $kind, int $userId, string $periodStartUtc, ?CarbonImmutable $nowUtc = null): bool
    {
        $nowUtc ??= CarbonImmutable::now('UTC');

        try {
            $mine = $kind->settingsFor([$userId])[$userId] ?? null;
            if ($mine === null || $kind->periodStartIfDue($mine, $nowUtc) !== $periodStartUtc) {
                return false;
            }

            if (isset($kind->sentSince([$userId => $periodStartUtc])[$userId])) {
                return false;
            }

            $summary = $kind->buildFor($userId, $nowUtc, $mine);
            if ($summary === null) {
                return false;
            }

            $user = $kind->activeUser($userId);
            if ($user === null) {
                return false;
            }

            $kind->record($user, $summary, $nowUtc);
            $kind->deliver($user, $summary, $mine);

            return true;
        } catch (\Throwable $e) {
            Log::warning($kind->label().' failed for user '.$userId.': '.$e->getMessage());

            return false;
        }
    }
}

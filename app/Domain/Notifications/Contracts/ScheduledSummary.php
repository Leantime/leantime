<?php

namespace Leantime\Domain\Notifications\Contracts;

use Carbon\CarbonImmutable;

/**
 * One kind of scheduled summary (the morning summary, a weekly one): who it is due for, how it is
 * built, recorded and delivered. {@see \Leantime\Domain\Notifications\Services\ScheduledSummaries}
 * does the rest the same way for every kind: it queues one job per person who is due, and the job
 * sends at most one summary per person and period.
 *
 * The inbox is the record of what was sent: a kind writes its inbox row first ({@see record()}),
 * then emails and pushes ({@see deliver()}).
 *
 * Implementations are resolved from the container by class name when a queued job runs, and the
 * class name is part of each job's unique id ({@see \Leantime\Domain\Notifications\Jobs\SendScheduledSummary::uniqueId()}).
 */
interface ScheduledSummary
{
    /**
     * Runs before anything is queued (a heartbeat, a workspace switch).
     *
     * @return bool False to queue nothing this time.
     */
    public function startRun(CarbonImmutable $nowUtc): bool;

    /**
     * Active users after an id, in id order.
     *
     * @return list<array{id: int|string}>
     */
    public function usersAfter(int $afterId, int $limit): array;

    /**
     * Each user's settings for this kind (whatever {@see periodStartIfDue()}, {@see buildFor()} and
     * {@see deliver()} need), keyed by user id.
     *
     * @param  array<int, int|string>  $userIds
     * @return array<int, array<string, mixed>>
     */
    public function settingsFor(array $userIds): array;

    /**
     * When the person's current period started (UTC, 'Y-m-d H:i:s'), if their summary is due at
     * $nowUtc; null when it isn't due. Two calls in the same period return the same value.
     *
     * @param  array<string, mixed>  $mine
     */
    public function periodStartIfDue(array $mine, CarbonImmutable $nowUtc): ?string;

    /**
     * Which of these people already have this kind's inbox row since their period start.
     *
     * @param  array<int, string>  $sinceByUser  user id => period start (UTC)
     * @return array<int, true>
     */
    public function sentSince(array $sinceByUser): array;

    /**
     * The person's summary, or null when there's nothing to send. Called when the queued job runs,
     * so it is also where a switch turned off since queueing (e.g. for the workspace) stops it.
     *
     * @param  array<string, mixed>  $mine
     * @return array<string, mixed>|null
     */
    public function buildFor(int $userId, CarbonImmutable $nowUtc, array $mine): ?array;

    /**
     * The recipient (still active), or null.
     *
     * @return array<string, mixed>|null
     */
    public function activeUser(int $userId): ?array;

    /**
     * Writes the inbox row, the record that this period's summary went out. A failure must throw:
     * then nothing is delivered and the person stays due.
     *
     * @param  array<string, mixed>  $user
     * @param  array<string, mixed>  $summary
     */
    public function record(array $user, array $summary, CarbonImmutable $sendNowUtc): void;

    /**
     * Email and push, after the inbox row is written.
     *
     * @param  array<string, mixed>  $user
     * @param  array<string, mixed>  $summary
     * @param  array<string, mixed>  $mine
     */
    public function deliver(array $user, array $summary, array $mine): void;

    /** How log lines name one summary of this kind ("Morning summary failed for user 7: …"). */
    public function label(): string;
}

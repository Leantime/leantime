<?php

namespace Unit\app\Domain\Notifications\Services;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Leantime\Domain\Notifications\Contracts\ScheduledSummary;
use Leantime\Domain\Notifications\Jobs\SendScheduledSummary;
use Leantime\Domain\Notifications\Services\ScheduledSummaries;
use Unit\TestCase;

/**
 * Scheduled summaries, with a stand-in kind that isn't the morning summary (a weekly one, due on
 * Mondays from 08:00): the service itself knows nothing about days. The morning summary's own
 * behaviour is covered by ReminderDispatcherTest.
 */
class ScheduledSummariesTest extends TestCase
{
    private WeeklyTestSummary $kind;

    protected function setUp(): void
    {
        parent::setUp();

        config(['queue.default' => 'sync']);
        $this->kind = new WeeklyTestSummary(users: [1, 2]);
        app()->instance(WeeklyTestSummary::class, $this->kind);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function clockAt(string $utc): CarbonImmutable
    {
        $now = CarbonImmutable::parse($utc, 'UTC');
        CarbonImmutable::setTestNow($now);
        Carbon::setTestNow($now);

        return $now;
    }

    public function test_a_kind_sends_once_per_its_own_period(): void
    {
        $summaries = new ScheduledSummaries;

        $summaries->queueDue($this->kind, $this->clockAt('2026-11-23 08:00:00'));   // Monday
        $summaries->queueDue($this->kind, $this->clockAt('2026-11-23 08:05:00'));   // same week
        $summaries->queueDue($this->kind, $this->clockAt('2026-11-24 08:00:00'));   // Tuesday: not due
        $summaries->queueDue($this->kind, $this->clockAt('2026-11-30 08:00:00'));   // next Monday

        $this->assertSame([1, 2, 1, 2], array_column($this->kind->delivered, 'user'));
        $this->assertSame(['2026-11-23 08:00:00', '2026-11-23 08:00:00', '2026-11-30 08:00:00', '2026-11-30 08:00:00'], array_column($this->kind->inbox, 'at'));
    }

    public function test_nothing_to_send_records_nothing_and_a_failed_record_delivers_nothing(): void
    {
        $this->kind = new WeeklyTestSummary(users: [1, 2, 3]);
        app()->instance(WeeklyTestSummary::class, $this->kind);
        $this->kind->emptyFor = [2];
        $this->kind->recordFailsFor = [3];

        (new ScheduledSummaries)->queueDue($this->kind, $this->clockAt('2026-11-23 08:00:00'));

        $this->assertSame([1], array_column($this->kind->inbox, 'user'));
        $this->assertSame([1], array_column($this->kind->delivered, 'user'), 'no email or push without the inbox row');
    }

    public function test_one_job_per_person_and_period_with_the_kind_in_its_unique_id(): void
    {
        Queue::fake();
        $summaries = new ScheduledSummaries;

        $this->assertSame(2, $summaries->queueDue($this->kind, $this->clockAt('2026-11-23 08:00:00')));
        $summaries->queueDue($this->kind, $this->clockAt('2026-11-23 08:05:00'));

        Queue::assertPushed(SendScheduledSummary::class, 2);
        $ids = Queue::pushed(SendScheduledSummary::class)->map(fn (SendScheduledSummary $job) => $job->uniqueId())->all();
        $this->assertSame([WeeklyTestSummary::class.':1:2026-11-23 00:00:00', WeeklyTestSummary::class.':2:2026-11-23 00:00:00'], $ids);
    }

    public function test_the_send_checks_again_and_records_the_send_time(): void
    {
        Queue::fake();
        (new ScheduledSummaries)->queueDue($this->kind, $this->clockAt('2026-11-23 08:00:00'));

        // User 2 got theirs another way meanwhile; the jobs run a few minutes later.
        $this->kind->inbox[] = ['user' => 2, 'at' => '2026-11-23 08:01:00'];
        $this->clockAt('2026-11-23 08:03:00');
        Queue::pushed(SendScheduledSummary::class)->each(fn (SendScheduledSummary $job) => $job->handle(new ScheduledSummaries));

        $this->assertSame([1], array_column($this->kind->delivered, 'user'));
        $this->assertSame(['2026-11-23 08:01:00', '2026-11-23 08:03:00'], array_column($this->kind->inbox, 'at'));
    }

    public function test_a_summary_whose_period_ended_while_it_was_built_is_not_sent(): void
    {
        // Building takes until Tuesday: last week's summary is stale by the time it would be written.
        $this->kind->whileBuilding = fn () => $this->clockAt('2026-11-24 00:00:01');

        (new ScheduledSummaries)->queueDue($this->kind, $this->clockAt('2026-11-23 23:59:59'));

        $this->assertSame([], $this->kind->inbox);
        $this->assertSame([], $this->kind->delivered);
    }

    public function test_the_row_carries_the_time_it_was_written_not_when_building_started(): void
    {
        $this->kind->whileBuilding = fn () => $this->clockAt('2026-11-23 08:00:40');

        (new ScheduledSummaries)->queueDue($this->kind, $this->clockAt('2026-11-23 08:00:00'));

        $this->assertSame(['2026-11-23 08:00:40', '2026-11-23 08:00:40'], array_column($this->kind->inbox, 'at'));
    }

    /** The lock is per person, whatever the kind: the weekly and morning jobs share it. */
    public function test_a_person_whose_summary_another_job_is_writing_is_skipped(): void
    {
        $lock = Cache::lock('scheduled-summary:1', 30);
        $this->assertTrue($lock->get());

        (new ScheduledSummaries)->queueDue($this->kind, $this->clockAt('2026-11-23 08:00:00'));
        $this->assertSame([2], array_column($this->kind->delivered, 'user'));

        $lock->release();
    }

    public function test_a_job_only_ever_builds_a_summary_kind(): void
    {
        $job = new SendScheduledSummary(\stdClass::class, 1, '2026-11-23 00:00:00');
        $job->handle(new ScheduledSummaries);

        $this->assertSame([], $this->kind->delivered);
    }

    public function test_a_kind_that_doesnt_start_queues_nothing(): void
    {
        Queue::fake();
        $this->kind->starts = false;

        $this->assertSame(0, (new ScheduledSummaries)->queueDue($this->kind, $this->clockAt('2026-11-23 08:00:00')));
        Queue::assertNothingPushed();
    }
}

/**
 * A weekly summary kind for the test: due on Mondays from 08:00 UTC, its period is the week.
 */
class WeeklyTestSummary implements ScheduledSummary
{
    /** @var list<array{user: int, at: string}> */
    public array $inbox = [];

    /** @var list<array{user: int}> */
    public array $delivered = [];

    /** @var list<int> */
    public array $emptyFor = [];

    /** @var list<int> */
    public array $recordFailsFor = [];

    public bool $starts = true;

    /** Runs while a summary is built (e.g. moves the clock on). */
    public ?\Closure $whileBuilding = null;

    /**
     * @param  list<int>  $users
     */
    public function __construct(private array $users) {}

    public function key(): string
    {
        return 'test-weekly';
    }

    public function startRun(CarbonImmutable $nowUtc): bool
    {
        return $this->starts;
    }

    public function usersAfter(int $afterId, int $limit): array
    {
        $after = array_values(array_filter($this->users, fn (int $id): bool => $id > $afterId));

        return array_map(fn (int $id): array => ['id' => $id], array_slice($after, 0, $limit));
    }

    public function settingsFor(array $userIds): array
    {
        return array_fill_keys(array_map('intval', $userIds), ['weekly' => true]);
    }

    public function periodStartIfDue(array $mine, CarbonImmutable $nowUtc): ?string
    {
        if (! $nowUtc->isMonday() || $nowUtc->format('H:i') < '08:00') {
            return null;
        }

        return $nowUtc->startOfWeek(\Carbon\CarbonInterface::MONDAY)->format('Y-m-d H:i:s');
    }

    public function sentSince(array $sinceByUser): array
    {
        $sent = [];
        foreach ($this->inbox as $row) {
            if (isset($sinceByUser[$row['user']]) && $row['at'] >= $sinceByUser[$row['user']]) {
                $sent[$row['user']] = true;
            }
        }

        return $sent;
    }

    public function buildFor(int $userId, CarbonImmutable $nowUtc, array $mine): ?array
    {
        if ($this->whileBuilding !== null) {
            ($this->whileBuilding)();
        }

        return in_array($userId, $this->emptyFor, true) ? null : ['items' => [1]];
    }

    public function activeUser(int $userId): ?array
    {
        return ['id' => $userId];
    }

    public function record(array $user, array $summary, CarbonImmutable $sendNowUtc): void
    {
        if (in_array($user['id'], $this->recordFailsFor, true)) {
            throw new \RuntimeException('inbox row not written');
        }

        $this->inbox[] = ['user' => $user['id'], 'at' => $sendNowUtc->format('Y-m-d H:i:s')];
    }

    public function deliver(array $user, array $summary, array $mine): void
    {
        $this->delivered[] = ['user' => $user['id']];
    }

    public function label(): string
    {
        return 'Test weekly summary';
    }
}

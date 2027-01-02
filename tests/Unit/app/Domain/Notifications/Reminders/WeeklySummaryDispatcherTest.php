<?php

namespace Unit\app\Domain\Notifications\Reminders;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Leantime\Domain\Notifications\Services\ReminderDispatcher;
use Leantime\Domain\Notifications\Services\ReminderNotifier;
use Leantime\Domain\Notifications\Services\ReminderSettings;
use Leantime\Domain\Notifications\Services\ScheduledSummaries;
use Leantime\Domain\Notifications\Services\SummaryBuilder;
use Leantime\Domain\Notifications\Services\WeeklySummaryBuilder;
use Leantime\Domain\Notifications\Services\WeeklySummaryDispatcher;
use Unit\TestCase;

/**
 * The weekly summary goes out at most once a week, on the person's day, inside the window after
 * their time. When their morning summary is due in the same run, the two are one message that
 * counts as both. Runs both kinds the way the job does (weekly, then morning) on the real inbox
 * check on SQLite. The queue is synchronous here, so each run's summaries are sent before it
 * returns. 2026-11-23 is a Monday.
 */
final class WeeklySummaryDispatcherTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;
    use ReminderDatabase;

    /** @var array<int, array{0: string, 1: int, 2?: bool}> what went out: kind, user, whether Today was folded in */
    private array $sent = [];

    /** @var array<int, array<string, mixed>> */
    private array $userSettings = [];

    /** @var array<int, true> users whose week has nothing to show */
    private array $emptyWeek = [];

    /** @var array<int, true> users whose day has nothing to show */
    private array $emptyDay = [];

    private bool $workspaceEnabled = true;

    /** Another run records this user's morning summary while the weekly one is being built. */
    private ?int $morningRecordedMeanwhile = null;

    /** Building Today takes until this time (UTC), as a slow build would. */
    private ?string $buildEndsAt = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createReminderDatabase();
        $this->addUser(7);
        $this->addUser(8);
        $this->sent = [];
        $this->emptyWeek = [];
        $this->emptyDay = [];
        $this->workspaceEnabled = true;
        $this->morningRecordedMeanwhile = null;
        $this->buildEndsAt = null;
        config(['queue.default' => 'sync']);

        $settings = ['summary' => true, 'summaryTime' => '08:00', 'taskPreset' => 'default', 'timezone' => 'UTC', 'weekly' => true, 'weeklyDay' => 1, 'weeklyTime' => '08:00', 'weeklyLookBack' => true];
        $this->userSettings = [7 => $settings, 8 => $settings];
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** One run of the reminder job: the weekly kind, then the morning kind. */
    private function job(string $nowUtc): void
    {
        // The queued jobs read the clock when they send.
        $now = CarbonImmutable::parse($nowUtc, 'UTC');
        CarbonImmutable::setTestNow($now);
        Carbon::setTestNow($now);

        $settings = $this->make(ReminderSettings::class, [
            'forUsers' => fn (array $ids): array => array_intersect_key($this->userSettings, array_flip($ids)),
            'workspaceEnabled' => fn (): bool => $this->workspaceEnabled,
            'recordHeartbeat' => fn (): null => null,
        ]);
        $morning = $this->make(SummaryBuilder::class, [
            'build' => function (int $userId) use ($now): array {
                if ($this->morningRecordedMeanwhile === $userId) {
                    $this->morningRecordedMeanwhile = null;
                    $this->addSummaryRow($userId, $now->format('Y-m-d H:i:s'));
                }
                if ($this->buildEndsAt !== null) {
                    CarbonImmutable::setTestNow(CarbonImmutable::parse($this->buildEndsAt, 'UTC'));
                    Carbon::setTestNow(CarbonImmutable::parse($this->buildEndsAt, 'UTC'));
                }

                return ['isEmpty' => isset($this->emptyDay[$userId]), 'items' => [['id' => 1]]];
            },
        ]);
        $weekly = $this->make(WeeklySummaryBuilder::class, [
            'buildWeek' => fn (int $userId, $now, array $mine, ?array $today = null): array => [
                'isEmpty' => isset($this->emptyWeek[$userId]),
                'today' => $today !== null && ! $today['isEmpty'] ? $today : null,
                'sections' => $today !== null && ! $today['isEmpty'] ? [['kind' => 'today'], ['kind' => 'ahead']] : [['kind' => 'ahead']],
            ],
        ]);
        $notifier = $this->make(ReminderNotifier::class, [
            'recordSummary' => fn (array $user, array $summary, CarbonImmutable $at) => $this->addSummaryRow($user['id'], $at->format('Y-m-d H:i:s')),
            'deliverSummary' => function (array $user): void {
                $this->sent[] = ['morning', $user['id']];
            },
            'recordWeekly' => fn (array $user, array $week, CarbonImmutable $at) => $this->addSummaryRow($user['id'], $at->format('Y-m-d H:i:s'), 'weekly_summary', $week['today'] !== null ? 1 : 0),
            'deliverWeekly' => function (array $user, array $week): void {
                $this->sent[] = ['weekly', $user['id'], $week['today'] !== null];
            },
        ]);

        // Bound in the container: the queued job builds its kind from there.
        $weeklyKind = new WeeklySummaryDispatcher($this->repository(), $settings, $weekly, $morning, $notifier, new ScheduledSummaries);
        $morningKind = new ReminderDispatcher($this->repository(), $settings, $morning, $notifier, new ScheduledSummaries);
        app()->instance(WeeklySummaryDispatcher::class, $weeklyKind);
        app()->instance(ReminderDispatcher::class, $morningKind);

        $weeklyKind->run($now);
        $morningKind->run($now);
    }

    private function sentTo(int $userId): array
    {
        return array_values(array_filter($this->sent, fn (array $sent): bool => $sent[1] === $userId));
    }

    public function test_with_the_defaults_monday_is_one_message_that_counts_as_both(): void
    {
        $this->job('2026-11-23 08:00:00');
        $this->job('2026-11-23 08:05:00');
        $this->job('2026-11-23 10:00:00');

        $this->assertSame([['weekly', 7, true]], $this->sentTo(7), 'one message with Today folded in');
        $this->assertSame([['weekly', 8, true]], $this->sentTo(8));
        $this->assertSame(['weekly_summary'], $this->db->table('zp_notifications')->where('userId', 7)->pluck('type')->all(), 'one inbox row');

        $this->job('2026-11-24 08:00:00');
        $this->assertSame([['weekly', 7, true], ['morning', 7]], $this->sentTo(7), 'Tuesday is a morning summary again');
    }

    public function test_with_the_morning_summary_on_the_week_comes_with_it_whatever_its_own_time_says(): void
    {
        // The weekly time only counts while the morning summary is off (ReminderSettings::weeklySendTime).
        $this->userSettings[7]['weeklyTime'] = '17:00';

        $this->job('2026-11-23 08:00:00');
        $this->assertSame([['weekly', 7, true]], $this->sentTo(7), 'one message at the morning time, with Today');

        $this->job('2026-11-23 17:00:00');
        $this->assertSame([['weekly', 7, true]], $this->sentTo(7), 'nothing more at the old weekly time');
    }

    public function test_with_the_morning_summary_off_the_week_comes_at_its_own_time(): void
    {
        $this->userSettings[7]['summary'] = false;
        $this->userSettings[7]['weeklyTime'] = '17:00';

        $this->job('2026-11-23 08:00:00');
        $this->assertSame([], $this->sentTo(7));

        $this->job('2026-11-23 17:00:00');
        $this->assertSame([['weekly', 7, false]], $this->sentTo(7));
    }

    public function test_a_weekly_summary_sent_before_the_morning_one_was_due_does_not_count_as_it(): void
    {
        // The week went out at 08:00 while the morning summary was off; it was turned on for 10:00
        // afterwards. The weekly row has no Today, so the morning summary still goes out.
        $this->userSettings[7]['summary'] = false;

        $this->job('2026-11-23 08:00:00');
        $this->assertSame([['weekly', 7, false]], $this->sentTo(7), 'the morning summary was off');

        $this->userSettings[7]['summary'] = true;
        $this->userSettings[7]['summaryTime'] = '10:00';
        $this->job('2026-11-23 10:00:00');
        $this->assertSame([['weekly', 7, false], ['morning', 7]], $this->sentTo(7));
    }

    public function test_a_weekly_summary_without_today_never_counts_as_the_morning_one(): void
    {
        // The week went out at 08:00 with the morning summary off, which was then turned on for
        // 08:02. However late a weekly row without Today is written, the morning summary still goes
        // out with the 08:05 run.
        $this->userSettings[7]['summary'] = false;

        $this->job('2026-11-23 08:00:00');
        $this->userSettings[7]['summary'] = true;
        $this->userSettings[7]['summaryTime'] = '08:02';
        // Another weekly row without Today for the same person, written late (after the morning
        // summary became due): it still doesn't count as the morning summary.
        $this->addSummaryRow(7, '2026-11-23 08:03:00', 'weekly_summary');
        $this->job('2026-11-23 08:05:00');

        $this->assertSame([['weekly', 7, false], ['morning', 7]], $this->sentTo(7));
    }

    public function test_today_is_checked_again_under_the_lock_and_dropped_when_it_already_went_out(): void
    {
        // An overlapping run records user 7's morning summary while this run builds the week.
        $this->morningRecordedMeanwhile = 7;

        $this->job('2026-11-23 08:00:00');

        $this->assertSame([['weekly', 7, false]], $this->sentTo(7), 'the week goes out without Today, and no second morning summary');
        $this->assertSame([['morning_summary', 0], ['weekly_summary', 0]],
            $this->db->table('zp_notifications')->where('userId', 7)->orderBy('id')->get()->map(fn ($r): array => [$r->type, (int) $r->moduleId])->all());
    }

    public function test_nothing_goes_out_late_when_the_window_closes_while_building(): void
    {
        // Morning summary at 05:00, so the week comes with it and both are due until 08:00. The
        // 08:00 run starts in time, but the build takes until 08:01: neither goes out late, as
        // for the morning summary alone.
        $this->userSettings[7]['summaryTime'] = '05:00';
        $this->buildEndsAt = '2026-11-23 08:01:00';

        $this->job('2026-11-23 08:00:00');

        $this->assertSame([], $this->sentTo(7));
        $this->assertSame([], $this->db->table('zp_notifications')->where('userId', 7)->pluck('type')->all());
    }

    public function test_it_goes_out_once_a_week_even_when_the_day_changes(): void
    {
        $this->job('2026-11-23 08:00:00');
        $this->userSettings[7]['weeklyDay'] = 3;
        $this->job('2026-11-25 08:00:00');

        $this->assertSame([['weekly', 7, true], ['morning', 7]], $this->sentTo(7), 'Wednesday of the same week: the morning summary only');

        $this->job('2026-12-02 08:00:00');
        $this->assertSame(['weekly', 7, true], $this->sentTo(7)[2], 'the next Wednesday');
    }

    public function test_only_on_the_day_and_inside_the_window(): void
    {
        $this->userSettings[7]['summary'] = false;
        $this->userSettings[7]['weeklyDay'] = 5;

        $this->job('2026-11-23 08:00:00');                  // Monday
        $this->job('2026-11-27 07:55:00');                  // Friday, before the time
        $this->job('2026-11-27 11:05:00');                  // Friday, after the window
        $this->assertSame([], $this->sentTo(7));

        $this->job('2026-11-27 11:00:00');                  // the window's last run
        $this->assertSame([['weekly', 7, false]], $this->sentTo(7));
    }

    public function test_the_day_and_time_are_the_person_s_own(): void
    {
        $this->userSettings[7]['timezone'] = 'America/Los_Angeles';

        $this->job('2026-11-23 08:00:00');                  // Monday 00:00 in Los Angeles
        $this->assertSame([], $this->sentTo(7));

        $this->job('2026-11-23 16:00:00');                  // Monday 08:00 there
        $this->assertSame([['weekly', 7, true]], $this->sentTo(7));
    }

    public function test_an_empty_week_sends_the_morning_summary_on_its_own(): void
    {
        $this->emptyWeek[7] = true;

        $this->job('2026-11-23 08:00:00');

        $this->assertSame([['morning', 7]], $this->sentTo(7));
        $this->assertSame(['morning_summary'], $this->db->table('zp_notifications')->where('userId', 7)->pluck('type')->all());
    }

    public function test_an_empty_day_still_sends_the_week_without_today(): void
    {
        $this->emptyDay[7] = true;

        $this->job('2026-11-23 08:00:00');

        $this->assertSame([['weekly', 7, false]], $this->sentTo(7));
    }

    public function test_turned_off_by_the_person_or_the_workspace(): void
    {
        $this->userSettings[7]['weekly'] = false;
        $this->job('2026-11-23 08:00:00');
        $this->assertSame([['morning', 7]], $this->sentTo(7), 'the morning summary is separate');

        $this->sent = [];
        $this->db->table('zp_notifications')->delete();
        $this->workspaceEnabled = false;
        $this->job('2026-11-30 08:00:00');
        $this->assertSame([], $this->sent);
    }

    public function test_a_failed_inbox_write_leaves_nothing_for_the_next_delivery(): void
    {
        $delivered = [];
        $notifier = $this->make(ReminderNotifier::class, [
            'recordWeekly' => function (): never {
                throw new \RuntimeException('inbox write failed');
            },
            'deliverWeekly' => function (array $user, array $week) use (&$delivered): void {
                $delivered[] = $week['sections'];
            },
        ]);
        $dispatcher = new WeeklySummaryDispatcher(
            $this->repository(),
            $this->makeEmpty(ReminderSettings::class),
            $this->makeEmpty(WeeklySummaryBuilder::class),
            $this->makeEmpty(SummaryBuilder::class),
            $notifier,
            new ScheduledSummaries,
        );
        $user = ['id' => 7];
        $failed = ['today' => null, 'sections' => [['kind' => 'failed']]];

        try {
            $dispatcher->record($user, $failed, CarbonImmutable::parse('2026-11-23 08:00:00', 'UTC'));
            $this->fail('the write error reaches the job, which retries');
        } catch (\RuntimeException) {
        }

        $dispatcher->deliver($user, ['today' => null, 'sections' => [['kind' => 'retried']]], ['weeklyDay' => 1, 'weeklyTime' => '08:00']);
        $this->assertSame([[['kind' => 'retried']]], $delivered, 'the retry delivers its own summary, not the failed one');
    }

    public function test_due_since_is_the_local_monday_and_respects_the_last_run(): void
    {
        $mine = ['weekly' => true, 'weeklyDay' => 4, 'weeklyTime' => '23:58', 'timezone' => 'Europe/Berlin'];

        // Thursday 23:55 in Berlin is 22:55 UTC; 23:58 is due at the day's last run.
        $this->assertSame('2026-11-22 23:00:00', WeeklySummaryDispatcher::dueSince($mine, CarbonImmutable::parse('2026-11-26 22:55:00', 'UTC')));
        $this->assertNull(WeeklySummaryDispatcher::dueSince($mine, CarbonImmutable::parse('2026-11-26 22:50:00', 'UTC')));
        $this->assertNull(WeeklySummaryDispatcher::dueSince(['weekly' => false] + $mine, CarbonImmutable::parse('2026-11-26 22:55:00', 'UTC')));
    }

    /**
     * Santiago starts daylight saving at midnight on Sunday 2026-09-06, so that day has no 00:00.
     * The week still starts at Monday 00:00 (-04, 04:00 UTC), on every day of it, so a summary
     * sent early on Monday counts when the weekly day moves to Sunday.
     */
    public function test_due_since_is_the_same_monday_when_daylight_saving_starts_at_midnight(): void
    {
        $sunday = ['weekly' => true, 'weeklyDay' => 7, 'weeklyTime' => '09:00', 'timezone' => 'America/Santiago'];
        $monday = ['weeklyDay' => 1, 'weeklyTime' => '00:30'] + $sunday;

        // Sunday 09:00 -03 is 12:00 UTC; Monday 00:30 -04 is 04:30 UTC.
        $this->assertSame('2026-08-31 04:00:00', WeeklySummaryDispatcher::dueSince($sunday, CarbonImmutable::parse('2026-09-06 12:00:00', 'UTC')));
        $this->assertSame('2026-08-31 04:00:00', WeeklySummaryDispatcher::dueSince($monday, CarbonImmutable::parse('2026-08-31 04:30:00', 'UTC')));
    }
}

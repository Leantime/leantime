<?php

namespace Unit\app\Domain\Cron\Services;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Leantime\Domain\Cron\Services\MissedJobs;
use Unit\TestCase;

/**
 * Without a scheduler, open pages start the jobs every five minutes, at any minute. Laravel only
 * runs a job in the exact minute it's due, so reminders (every five minutes) and daily jobs could
 * be missed every time. A page's run now also takes what came due since the job last ran.
 */
class MissedJobsTest extends TestCase
{
    /** @var array<string, int> How often each job ran. */
    private array $ran = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.default' => 'array']);
        $this->ran = ['minute' => 0, 'five' => 0, 'fifteen' => 0, 'daily' => 0];
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** One `schedule:run` at a time of day, started by a page or by a scheduler. */
    private function runAt(string $time, bool $byPage): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-'.$time, 'UTC'));

        $schedule = new Schedule('UTC');
        $schedule->call(fn () => $this->ran['minute']++)->name('minute')->everyMinute();
        $schedule->call(fn () => $this->ran['five']++)->name('five')->everyFiveMinutes();
        $schedule->call(fn () => $this->ran['fifteen']++)->name('fifteen')->everyFifteenMinutes();
        $schedule->call(fn () => $this->ran['daily']++)->name('daily')->daily();

        $missedJobs = new MissedJobs;
        $missedJobs->rememberRuns($schedule);
        if ($byPage) {
            $missedJobs->makeMissedJobsDue($schedule);
        }

        foreach ($schedule->dueEvents(app()) as $job) {
            $job->run(app());
        }
    }

    public function test_a_page_that_always_comes_at_the_wrong_minute_still_runs_every_job(): void
    {
        foreach (['22 23:48', '22 23:53', '22 23:58', '23 00:03', '23 00:08', '23 00:13', '23 00:18'] as $time) {
            $this->runAt($time, byPage: true);
        }

        // The first run only starts the count.
        $this->assertSame(['minute' => 7, 'five' => 6, 'fifteen' => 2, 'daily' => 1], $this->ran);
    }

    public function test_after_a_quiet_weekend_a_daily_job_runs_once(): void
    {
        $this->runAt('18 16:02', byPage: true);
        $this->runAt('21 09:02', byPage: true);
        $this->runAt('21 09:07', byPage: true);

        $this->assertSame(1, $this->ran['daily']);
    }

    public function test_a_page_does_not_repeat_what_the_scheduler_ran(): void
    {
        $this->runAt('23 00:00', byPage: false);
        $this->runAt('23 00:02', byPage: true);
        $this->runAt('23 00:04', byPage: true);

        $this->assertSame(1, $this->ran['five']);
        $this->assertSame(1, $this->ran['daily']);
    }

    public function test_two_pages_at_once_run_a_missed_job_once(): void
    {
        $this->runAt('22 10:58', byPage: true);

        // Both pages build their schedule before either job has run.
        Carbon::setTestNow(Carbon::parse('2026-12-22 11:03', 'UTC'));
        $due = [];
        foreach ([1, 2] as $page) {
            $schedule = new Schedule('UTC');
            $schedule->call(fn () => null)->name('five')->everyFiveMinutes();
            (new MissedJobs)->makeMissedJobsDue($schedule);
            $due[] = $schedule->dueEvents(app())->count();
        }

        $this->assertSame([1, 0], $due);
    }

    public function test_a_scheduler_runs_jobs_only_when_they_are_due(): void
    {
        $this->runAt('22 10:58', byPage: false);
        $this->runAt('22 11:03', byPage: false);

        $this->assertSame(0, $this->ran['five']);
    }
}

<?php

namespace Unit\app\Domain\Cron\Services;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Leantime\Domain\Cron\Services\MissedJobs;
use Unit\TestCase;

/**
 * Without a scheduler, open pages start the jobs every five minutes, at any minute. Laravel only
 * runs a job in the exact minute it's due, so reminders (every five minutes) and daily jobs could
 * be missed every time. A page's run now also takes what came due since the job last ran.
 */
final class MissedJobsTest extends TestCase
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

        (new MissedJobs)->prepare($schedule, $byPage);
        $this->finish($schedule);
    }

    /** What `schedule:run` does with the jobs that are due. */
    private function finish(Schedule $schedule): void
    {
        foreach ($schedule->dueEvents(app()) as $job) {
            if ($job->filtersPass(app())) {
                $job->run(app());
            }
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

    public function test_a_page_in_the_same_minute_does_not_repeat_the_scheduler(): void
    {
        $this->runAt('23 00:00:01', byPage: false);
        $this->runAt('23 00:00:30', byPage: true);

        $this->assertSame(1, $this->ran['daily']);
        $this->assertSame(1, $this->ran['five']);
    }

    /** Two runs that both picked their jobs before either has run one. */
    private function runBothAt(string $firstTime, bool $firstByPage, string $secondTime, bool $secondByPage): void
    {
        $schedules = [];
        foreach ([[$firstTime, $firstByPage], [$secondTime, $secondByPage]] as [$time, $byPage]) {
            Carbon::setTestNow(Carbon::parse('2026-12-'.$time, 'UTC'));
            $schedule = new Schedule('UTC');
            $schedule->call(fn () => $this->ran['daily']++)->name('daily')->daily();
            (new MissedJobs)->prepare($schedule, $byPage);
            $schedules[] = [$schedule, $schedule->dueEvents(app())];
        }

        foreach (array_reverse($schedules) as [, $due]) {
            foreach ($due as $job) {
                if ($job->filtersPass(app())) {
                    $job->run(app());
                }
            }
        }
    }

    public function test_two_pages_at_once_run_a_missed_job_once(): void
    {
        $this->runAt('22 10:58', byPage: true);
        $this->runBothAt('23 00:03', true, '23 00:03', true);

        $this->assertSame(1, $this->ran['daily']);
    }

    public function test_a_scheduler_that_is_running_late_does_not_repeat_a_page(): void
    {
        $this->runAt('22 10:58', byPage: true);
        // The scheduler picked the job at midnight, but a page ran it before it got there.
        $this->runBothAt('23 00:00', false, '23 00:03', true);

        $this->assertSame(1, $this->ran['daily']);
    }

    public function test_a_page_that_sees_a_job_for_the_first_time_does_not_stop_a_late_scheduler(): void
    {
        // Empty cache: the scheduler picked the job at midnight and a page comes before it runs.
        $this->runBothAt('23 00:00', false, '23 00:03', true);

        $this->assertSame(1, $this->ran['daily']);
    }

    public function test_jobs_still_run_when_the_cache_does_not_work(): void
    {
        Cache::shouldReceive('lock')->andThrow(new \RuntimeException('Permission denied'));

        Cache::shouldReceive('get')->andThrow(new \RuntimeException('Permission denied'));

        $this->runAt('23 00:00', byPage: false);
        $this->runAt('23 00:03', byPage: true);

        $this->assertSame(['minute' => 2, 'five' => 1, 'fifteen' => 1, 'daily' => 1], $this->ran);
    }

    public function test_a_scheduler_runs_jobs_only_when_they_are_due(): void
    {
        $this->runAt('22 10:58', byPage: false);
        $this->runAt('22 11:03', byPage: false);

        $this->assertSame(0, $this->ran['five']);
    }

    public function test_unnamed_jobs_due_at_the_same_time_all_run(): void
    {
        foreach ([false, true] as $byPage) {
            Carbon::setTestNow(Carbon::parse('2026-12-23 00:00', 'UTC'));
            $ran = [];
            $schedule = new Schedule('UTC');
            $schedule->call(function () use (&$ran): void {
                $ran[] = 'hourly';
            })->hourly();
            $schedule->call(function () use (&$ran): void {
                $ran[] = 'daily';
            })->daily();

            (new MissedJobs)->prepare($schedule, $byPage);
            $this->finish($schedule);

            $this->assertSame(['hourly', 'daily'], $ran);
        }
    }
}

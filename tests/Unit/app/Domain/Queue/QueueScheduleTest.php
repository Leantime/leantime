<?php

namespace Unit\app\Domain\Queue;

use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel as KernelContract;
use Leantime\Core\Console\ConsoleKernel;
use Leantime\Core\Events\EventDispatcher;
use Unit\TestCase;

/**
 * Laravel's job queue runs wherever the scheduler runs: every minute the scheduler works through
 * it in its own process, one run at a time, on one server.
 */
final class QueueScheduleTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private function queueWorkEvent(): CallbackEvent
    {
        $registerFile = realpath(APP_ROOT.'/app/Domain/Queue/register.php');
        $cronListeners = array_filter(
            EventDispatcher::getEventRegistry()['leantime.core.console.consolekernel.schedule.cron'] ?? [],
            fn (array $entry): bool => $entry['listener'] instanceof \Closure
                && realpath((new \ReflectionFunction($entry['listener']))->getFileName()) === $registerFile
        );
        $this->assertCount(1, $cronListeners, 'Queue/register.php schedules the queue jobs');

        $schedule = new Schedule;
        (array_values($cronListeners)[0]['listener'])(['schedule' => $schedule]);

        $events = array_values(array_filter($schedule->events(), fn (Event $event): bool => $event->description === 'queue:work'));
        $this->assertCount(1, $events);
        $this->assertInstanceOf(CallbackEvent::class, $events[0]);

        return $events[0];
    }

    public function test_the_queue_is_worked_every_minute_one_run_at_a_time_on_one_server(): void
    {
        $event = $this->queueWorkEvent();

        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(5, $event->expiresAt);
        $this->assertTrue($event->onOneServer);
    }

    public function test_it_works_until_the_queue_is_empty_without_a_timeout_that_would_end_the_scheduler(): void
    {
        $event = $this->queueWorkEvent();

        $calls = [];
        app()->instance(ConsoleKernel::class, $this->make(ConsoleKernel::class, [
            'call' => function ($command, array $parameters = []) use (&$calls): int {
                $calls[] = [$command, $parameters];

                return 0;
            },
        ]));
        $event->run(app());

        $this->assertSame([['queue:work', ['--stop-when-empty' => true, '--max-time' => 240, '--timeout' => 0, '--tries' => 1]]], $calls);
    }

    public function test_the_queue_work_command_is_available(): void
    {
        // PHP always sets this on the command line. Tests that open a page replace $_SERVER.
        $_SERVER['PHP_SELF'] ??= 'bin/leantime';

        $this->assertTrue(app(KernelContract::class)->getArtisan()->has('queue:work'));
    }
}

<?php

namespace Unit\app\Domain\Timesheets\Tools;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Leantime\Domain\Timesheets\Services\Timesheets;
use Leantime\Domain\Timesheets\Tools\StartTimerTool;
use Leantime\Domain\Timesheets\Tools\StopTimerTool;
use Unit\TestCase;

/**
 * The timer tools say what happened: which to-do, how many hours were logged, or that none were.
 */
final class TimerToolsTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /** @var array<int, int> to-dos a timer was stopped or started on */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        session(['userdata.id' => 1]);
    }

    private function stop(array $arguments, array|false $running, float|false|int $hours, bool $error = false): string
    {
        $response = (new StopTimerTool($this->make(Timesheets::class, [
            'isClocked' => fn () => $running,
            'punchOut' => function (int $ticketId) use ($hours): float|false|int {
                $this->calls[] = $ticketId;

                return $hours;
            },
        ])))->handle(new Request($arguments));
        $this->assertSame($error, $response->isError());

        return (string) $response->content();
    }

    private function start(array $arguments, bool $started = true, array|false $running = false): Response
    {
        return (new StartTimerTool($this->make(Timesheets::class, [
            'isClocked' => fn () => $running,
            'punchIn' => function (int $ticketId) use ($started): bool {
                $this->calls[] = $ticketId;

                return $started;
            },
        ])))->handle(new Request($arguments));
    }

    public function test_stopping_says_how_many_hours_were_logged_and_where(): void
    {
        $running = ['id' => 12, 'headline' => 'Confirm the rooms'];

        $this->assertSame('The timer on to-do #12 (Confirm the rooms) is stopped. Hours logged: 1.5.', $this->stop([], $running, 1.5));
        $this->assertSame('The timer on to-do #12 (Confirm the rooms) is stopped. Hours logged: 1.5.', $this->stop(['ticketId' => 12], $running, 1.5));
        $this->assertSame('The timer on to-do #9 is stopped. Hours logged: 0.25.', $this->stop(['ticketId' => 9], $running, 0.25), 'another timer\'s name is not used');
        $this->assertSame([12, 12, 9], $this->calls);
    }

    public function test_stopping_says_when_nothing_was_logged(): void
    {
        $running = ['id' => 12, 'headline' => null];

        $this->assertSame('The timer on to-do #12 is stopped. It ran for less than a minute, so no time was logged.', $this->stop([], $running, 0));
        $this->assertSame('No time was logged: you have no timer running on to-do #9.', $this->stop(['ticketId' => 9], $running, false, error: true));
        $this->assertSame('The timer on to-do #12 is stopped, but its time was not logged: you can\'t log time there any more.', $this->stop([], ['id' => 12, 'headline' => 'Confirm the rooms'], false, error: true), 'a to-do they may not see any more is not named');

        $this->calls = [];
        $this->assertSame('No timer is running.', $this->stop([], false, 1.5));
        $this->assertSame([], $this->calls);
    }

    public function test_an_id_that_is_not_a_whole_number_stops_nothing(): void
    {
        foreach (['abc', '12.9', -1, [12], true] as $bad) {
            $message = $this->stop(['ticketId' => $bad], ['id' => 12, 'headline' => 'Confirm the rooms'], 1.5, error: true);
            $this->assertStringStartsWith('ticketId must be', $message, json_encode($bad));
            $this->assertTrue($this->start(['taskId' => $bad, 'duration' => '25m'])->isError(), json_encode($bad));
        }
        $this->assertSame([], $this->calls);
    }

    public function test_a_second_countdown_goes_with_the_timer_that_already_runs(): void
    {
        $running = ['id' => 12, 'headline' => 'Confirm the rooms'];

        $this->assertStringStartsWith('[timer ', (string) $this->start(['taskId' => 12, 'duration' => '25m'], started: false, running: $running)->content());
        $this->assertSame('The timer on to-do #12 is running.', (string) $this->start(['taskId' => 12], started: false, running: $running)->content());
        $this->assertTrue($this->start(['taskId' => 9, 'duration' => '25m'], started: false, running: $running)->isError());
    }

    public function test_a_timer_on_a_to_do_needs_no_duration(): void
    {
        $response = $this->start(['taskId' => 12]);

        $this->assertFalse($response->isError());
        $this->assertSame('The timer on to-do #12 is running.', (string) $response->content());
        $this->assertSame([12], $this->calls);
    }

    public function test_a_duration_returns_the_countdown(): void
    {
        $this->assertMatchesRegularExpression("/^\[timer startTime='\d+' duration='5400' type='work'\]$/", (string) $this->start(['taskId' => 12, 'duration' => '1h30m'])->content());
        $this->assertStringContainsString("duration='1500' type='break'", (string) $this->start(['duration' => '25m', 'type' => 'break'])->content());
        $this->assertSame([12], $this->calls, 'a countdown alone starts no timer on a to-do');
    }

    public function test_a_timer_that_cannot_start_is_an_error(): void
    {
        foreach ([[], ['duration' => 'soon'], ['taskId' => 12, 'duration' => 'soon']] as $bad) {
            $this->assertTrue($this->start($bad)->isError(), json_encode($bad));
        }
        $this->assertSame([], $this->calls);
        $this->assertTrue($this->start(['taskId' => 12], started: false)->isError());
    }
}

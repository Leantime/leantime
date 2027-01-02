<?php

namespace Unit\app\Domain\Timesheets\Tools;

use Carbon\Exceptions\InvalidDateException;
use Carbon\Exceptions\InvalidFormatException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Core\Exceptions\MissingParameterException;
use Leantime\Domain\Timesheets\Services\Timesheets;
use Leantime\Domain\Timesheets\Tools\LogTimeTool;
use Unit\TestCase;

/**
 * logTime passes missing arguments on to the service, which names what's missing, and returns
 * the service's own message instead of a generic "try again".
 */
final class LogTimeToolTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    public function test_a_missing_kind_reaches_the_service_and_its_message_comes_back(): void
    {
        $sent = null;
        $timesheets = $this->make(Timesheets::class, [
            'logTime' => function (int $ticketId, array $params) use (&$sent): never {
                $sent = $params;

                throw new MissingParameterException('Timesheet type is a required field');
            },
        ]);

        $result = (new LogTimeTool($timesheets))->handle(new Request(['ticketId' => 7, 'hours' => 1.5, 'date' => '2026-12-10']));

        $this->assertTrue($result->isError());
        $this->assertStringContainsString('Timesheet type is a required field', (string) $result->content());
        $this->assertNull($sent['kind']);
        $this->assertSame('2026-12-10', $sent['date']);
    }

    /**
     * Hours that aren't a number above 0 and at most 24 are refused before anything is saved, so
     * "1:30" isn't stored as 1. Numbers, also sent as text, are logged as numbers.
     */
    public function test_hours_must_be_a_number_above_0_and_at_most_24(): void
    {
        $sent = [];
        $timesheets = $this->make(Timesheets::class, [
            'logTime' => function (int $ticketId, array $params) use (&$sent): bool {
                $sent[] = $params['hours'];

                return true;
            },
        ]);
        $tool = new LogTimeTool($timesheets);
        $log = fn (mixed $hours): Response => $tool->handle(new Request(['ticketId' => 7, 'hours' => $hours, 'date' => '2026-12-10', 'kind' => 'GENERAL_BILLABLE']));

        foreach (['1:30', '1,5', '1h 30m', 0, -1, 24.5, '', true, [1], 'INF', 'NAN'] as $hours) {
            $result = $log($hours);
            $this->assertTrue($result->isError(), var_export($hours, true).' is refused');
            $this->assertStringContainsString('a number above 0 and at most 24', (string) $result->content());
        }
        $this->assertSame([], $sent, 'nothing refused reaches the service');

        $this->assertStringContainsString('logged: 1.5 hours on ticket #7', (string) $log('1.5')->content());
        $this->assertStringContainsString('logged: 24 hours', (string) $log(24)->content());
        $this->assertSame([1.5, 24.0], $sent);
    }

    public function test_missing_hours_reach_the_service_and_its_message_comes_back(): void
    {
        $timesheets = $this->make(Timesheets::class, [
            'logTime' => function (): void {
                throw new MissingParameterException('Hours is a required field');
            },
        ]);

        $result = (new LogTimeTool($timesheets))->handle(new Request(['ticketId' => 7, 'date' => '2026-12-10', 'kind' => 'GENERAL_BILLABLE']));

        $this->assertStringContainsString('Hours is a required field', (string) $result->content());
    }

    public function test_a_refused_permission_says_so(): void
    {
        $timesheets = $this->make(Timesheets::class, [
            'logTime' => function (): never {
                throw new AuthorizationException('You can\'t log time on this to-do.');
            },
        ]);

        $result = (new LogTimeTool($timesheets))->handle(new Request(['ticketId' => 7, 'hours' => 1, 'date' => '2026-12-10', 'kind' => 'GENERAL_BILLABLE']));

        $this->assertTrue($result->isError());
        $this->assertStringContainsString("You can't log time on this to-do.", (string) $result->content());
    }

    public function test_an_unreadable_date_says_which_formats_work(): void
    {
        $timesheets = $this->make(Timesheets::class, [
            'logTime' => function (): never {
                throw new InvalidFormatException('The string is not a valid date time string to parse as user datetime string');
            },
        ]);

        $result = (new LogTimeTool($timesheets))->handle(new Request(['ticketId' => 7, 'hours' => 1, 'date' => 'next Tuesday', 'kind' => 'GENERAL_BILLABLE']));

        $this->assertTrue($result->isError());
        $this->assertStringContainsString('Use YYYY-MM-DD', (string) $result->content());
    }

    public function test_a_date_that_is_no_date_says_which_formats_work(): void
    {
        $timesheets = $this->make(Timesheets::class, [
            'logTime' => function (): never {
                throw new InvalidDateException('date', '0000-00-00 00:00:00');
            },
        ]);

        $result = (new LogTimeTool($timesheets))->handle(new Request(['ticketId' => 7, 'hours' => 1, 'date' => '0000-00-00 00:00:00', 'kind' => 'GENERAL_BILLABLE']));

        $this->assertTrue($result->isError());
        $this->assertStringContainsString('Use YYYY-MM-DD', (string) $result->content());
    }

    public function test_a_logged_entry_reports_success(): void
    {
        $timesheets = $this->make(Timesheets::class, ['logTime' => fn (): bool => true]);

        $result = (new LogTimeTool($timesheets))->handle(new Request(['ticketId' => 7, 'hours' => 2, 'date' => '2026-12-10', 'kind' => 'GENERAL_BILLABLE']));

        $this->assertFalse($result->isError(), (string) $result->content());
        $this->assertStringContainsString('2 hours on ticket #7', (string) $result->content());
    }
}

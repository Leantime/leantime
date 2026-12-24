<?php

namespace Unit\app\Domain\Timesheets\Tools;

use Carbon\Exceptions\InvalidDateException;
use Carbon\Exceptions\InvalidFormatException;
use Laravel\Mcp\Request;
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

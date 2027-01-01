<?php

namespace Unit\app\Domain\Timesheets\Tools;

use Laravel\Mcp\Request;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Domain\Timesheets\Services\Timesheets;
use Leantime\Domain\Timesheets\Tools\DeleteTimeEntryTool;
use Leantime\Domain\Timesheets\Tools\EditTimeEntryTool;
use Leantime\Domain\Timesheets\Tools\GetTimeEntriesTool;
use Leantime\Domain\Timesheets\Tools\MarkTimeInvoicedTool;
use Unit\TestCase;

/**
 * The time entry tools wrap the Timesheets service's @api methods. Who may see or change an
 * entry, and that invoiced or paid entries stay as they are, is the service's job.
 */
final class TimeEntryToolsTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    protected function setUp(): void
    {
        parent::setUp();
        session(['userdata.id' => 1]);
    }

    private function entry(int $id, float $hours, int $invoiced, int $paid = 0): array
    {
        return ['id' => $id, 'workDate' => '2026-12-10 00:00:00', 'firstname' => 'Ana', 'lastname' => 'Lopez', 'ticketId' => 3, 'headline' => 'Design review', 'name' => 'Website', 'hours' => $hours, 'kind' => 'GENERAL_BILLABLE', 'description' => 'Call', 'invoicedEmpl' => $invoiced, 'paid' => $paid];
    }

    public function test_entries_show_their_ids_and_whether_they_are_invoiced(): void
    {
        $calls = [];
        $tool = new GetTimeEntriesTool($this->make(Timesheets::class, ['getAll' => function ($dateFrom, $dateTo, $projectId = -1, $kind = 'all', $userId = null, $invEmpl = '-1', $invComp = '-1', $ticketFilter = '-1', $paid = '-1') use (&$calls): array {
            $calls[] = compact('projectId', 'userId', 'invEmpl', 'paid');

            return [$this->entry(7, 2.5, 0), $this->entry(8, 1, 1, 1)];
        }]));

        $text = (string) $tool->handle(new Request(['dateFrom' => '2026-12-01', 'dateTo' => '2026-12-31', 'projectId' => 9, 'invoiced' => 'no']))->content();

        $this->assertStringStartsWith("2 entries, 3.5 hours (2.5 not invoiced yet):\n", $text);
        $this->assertStringContainsString('- #7 · 2026-12-10 · Ana Lopez · to-do #3 Design review (Website) · 2.5 h · GENERAL_BILLABLE · not invoiced · Call', $text);
        $this->assertStringContainsString('#8 · ', $text);
        $this->assertStringContainsString('invoiced, paid', $text);
        $this->assertSame(9, $calls[0]['projectId']);
        $this->assertSame(1, $calls[0]['userId'], 'only your own entries unless everyone is asked for');
        $this->assertSame('0', $calls[0]['invEmpl']);

        $tool->handle(new Request(['dateFrom' => '2026-12-01', 'dateTo' => '2026-12-31', 'everyone' => true]));
        $this->assertNull($calls[1]['userId']);

        foreach ([['dateFrom' => 'soon', 'dateTo' => '2026-12-31'], ['dateFrom' => ['x'], 'dateTo' => '2026-12-31'], ['dateFrom' => '2026-12-01', 'dateTo' => '2026-12-31', 'invoiced' => 'maybe']] as $bad) {
            $this->assertTrue($tool->handle(new Request($bad))->isError(), json_encode($bad));
        }
        $this->assertCount(2, $calls);
    }

    public function test_everyones_entries_need_the_right_to_manage_timesheets(): void
    {
        $tool = new GetTimeEntriesTool($this->make(Timesheets::class, ['getAll' => fn (): never => throw new AuthorizationException('You don\'t have permission to do this.')]));

        $response = $tool->handle(new Request(['dateFrom' => '2026-12-01', 'dateTo' => '2026-12-31', 'everyone' => true]));
        $this->assertTrue($response->isError());
    }

    public function test_edit_passes_only_the_given_fields_and_returns_the_services_refusal(): void
    {
        $calls = [];
        $tool = new EditTimeEntryTool($this->make(Timesheets::class, ['patchTime' => function (int $id, array $params) use (&$calls): bool {
            $calls[] = [$id, $params];
            if ($id === 51) {
                throw new ValidationException(['id' => ['This time entry is invoiced or paid, so it stays as it is.']], 'This time entry is invoiced or paid, so it stays as it is.');
            }

            return $id === 50;
        }]));

        $this->assertSame('Saved time entry #50.', (string) $tool->handle(new Request(['id' => 50, 'hours' => 1.5, 'description' => 'Review']))->content());
        $this->assertSame([50, ['hours' => 1.5, 'description' => 'Review']], $calls[0]);
        $this->assertSame('This time entry is invoiced or paid, so it stays as it is.', (string) $tool->handle(new Request(['id' => 51, 'hours' => 2]))->content());
        $this->assertTrue($tool->handle(new Request(['id' => 99, 'hours' => 2]))->isError());
        $this->assertSame('Give at least one of hours, date, kind or description.', (string) $tool->handle(new Request(['id' => 50]))->content());
    }

    public function test_delete_needs_confirm_and_keeps_invoiced_entries(): void
    {
        $calls = [];
        $tool = new DeleteTimeEntryTool($this->make(Timesheets::class, ['deleteTime' => function (int $id, bool $keepInvoiced = false) use (&$calls): bool {
            $calls[] = [$id, $keepInvoiced];

            return $id === 50;
        }]));

        $this->assertStringStartsWith('Nothing was deleted.', (string) $tool->handle(new Request(['id' => 50]))->content());
        $this->assertSame([], $calls);

        $this->assertSame('Deleted time entry #50.', (string) $tool->handle(new Request(['id' => 50, 'confirm' => true]))->content());
        $this->assertSame([[50, true]], $calls, 'the assistant always asks to keep invoiced entries');
        $this->assertTrue($tool->handle(new Request(['id' => 99, 'confirm' => true]))->isError());
    }

    public function test_mark_invoiced_reports_what_happened(): void
    {
        $calls = [];
        $tool = new MarkTimeInvoicedTool($this->make(Timesheets::class, ['markInvoiced' => function (array $ids, bool $paid = false) use (&$calls): array {
            $calls[] = [$ids, $paid];

            return ['invoiced' => 1, 'paid' => $paid ? 2 : 0, 'alreadyInvoiced' => 1, 'unknown' => [99], 'withoutTodo' => []];
        }]));

        $this->assertSame('Marked 1 time entry as invoiced. 1 were already invoiced and keep their invoice date. No time entry with ID 99.', (string) $tool->handle(new Request(['entryIds' => [7, 8, 99]]))->content());
        $this->assertSame([[7, 8, 99], false], $calls[0]);
        $this->assertStringStartsWith('Marked 1 time entry as invoiced and 2 as paid.', (string) $tool->handle(new Request(['entryIds' => [7, 8], 'paid' => true]))->content());

        foreach ([['entryIds' => []], ['entryIds' => 7], ['entryIds' => range(1, 501)]] as $bad) {
            $this->assertTrue($tool->handle(new Request($bad))->isError(), json_encode($bad));
        }
        $this->assertCount(2, $calls);
    }

    /** The entry exists, so "No time entry with ID" would send people looking for a mistake. */
    public function test_mark_invoiced_says_where_to_mark_time_that_is_not_on_a_to_do(): void
    {
        $answer = fn (array $withoutTodo, array $unknown = []): string => (string) (new MarkTimeInvoicedTool($this->make(Timesheets::class, [
            'markInvoiced' => fn (): array => ['invoiced' => 0, 'paid' => 0, 'alreadyInvoiced' => 0, 'unknown' => $unknown, 'withoutTodo' => $withoutTodo],
        ])))->handle(new Request(['entryIds' => [1]]))->content();

        $this->assertSame('Marked 0 time entries as invoiced. Not marked, because it isn\'t on a to-do: time entry 9. It can be marked in All Timesheets.', $answer([9]));
        $this->assertSame('Marked 0 time entries as invoiced. Not marked, because they aren\'t on a to-do: time entries 9, 10. They can be marked in All Timesheets. No time entry with ID 99.', $answer([9, 10], [99]));
    }

    /**
     * The window is the user's whole days, in UTC: a New York user's December runs from
     * 05:00 UTC on Dec 1 to 04:59:59 UTC on Jan 1.
     */
    public function test_the_date_window_is_the_users_whole_days(): void
    {
        session(['usersettings.timezone' => 'America/New_York', 'usersettings.date_format' => 'm/d/Y']);
        app()->forgetInstance(\Leantime\Core\Support\DateTimeHelper::class);

        try {
            $window = [];
            $tool = new GetTimeEntriesTool($this->make(Timesheets::class, ['getAll' => function ($dateFrom, $dateTo) use (&$window): array {
                $window = [$dateFrom->format('Y-m-d H:i:s e'), $dateTo->format('Y-m-d H:i:s e')];

                return [];
            }]));

            $tool->handle(new Request(['dateFrom' => '2026-12-01', 'dateTo' => '2026-12-31']));
            $this->assertSame(['2026-12-01 05:00:00 UTC', '2027-01-01 04:59:59 UTC'], $window);

            // A day that doesn't exist is refused, not rolled over to the next month.
            foreach ([['2026-02-30', '2026-03-31'], ['02/01/2026', '02/30/2026']] as [$from, $to]) {
                $window = [];
                $response = $tool->handle(new Request(['dateFrom' => $from, 'dateTo' => $to]));
                $this->assertTrue($response->isError(), $from.' to '.$to);
                $this->assertSame([], $window);
            }
        } finally {
            session(['usersettings.timezone' => null, 'usersettings.date_format' => null]);
            app()->forgetInstance(\Leantime\Core\Support\DateTimeHelper::class);
        }
    }

    public function test_descriptions_state_facts_without_naming_tools(): void
    {
        $service = $this->make(Timesheets::class, ['getLoggableHourTypes' => fn (): array => ['GENERAL_BILLABLE' => 'label.general_billable']]);
        foreach ([GetTimeEntriesTool::class, EditTimeEntryTool::class, DeleteTimeEntryTool::class, MarkTimeInvoicedTool::class] as $class) {
            $tool = new $class($service);
            $text = $tool->description().' '.json_encode($tool->toArray()['inputSchema']);
            $this->assertDoesNotMatchRegularExpression('/\b(get|edit|delete|log)Time[A-Za-z]*\b|markTimeInvoiced/', $text, $class);
        }
    }
}

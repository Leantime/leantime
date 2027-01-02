<?php

declare(strict_types=1);

namespace Unit\app\Domain\Timesheets\Support;

use Leantime\Core\Support\Format;
use Leantime\Domain\Timesheets\Support\TimesheetTableRows;
use Unit\TestCase;

/** The rows of All Timesheets hold the same values the page used to format one cell at a time. */
final class TimesheetTableRowsTest extends TestCase
{
    private const KINDS = ['GENERAL_BILLABLE' => 'label.general_billable', 'TESTING' => 'label.testing'];

    public function test_each_value_is_what_the_table_showed_before(): void
    {
        $entries = [
            $this->entry(['id' => 1, 'hours' => 1.5, 'planHours' => 2]),
            $this->entry(['id' => 2, 'hours' => 0.1, 'planHours' => 0.3, 'kind' => 'TESTING', 'workDate' => '2026-03-08 23:30:00']),
            $this->entry(['id' => 3, 'invoicedEmpl' => 1, 'invoicedEmplDate' => '2026-12-01 10:00:00', 'paid' => '1', 'paidDate' => null]),
            // An entry without a to-do (general work) and one with a kind that no longer exists.
            $this->entry(['id' => 4, 'planHours' => null, 'headline' => null, 'ticketId' => null, 'name' => null, 'clientName' => null, 'kind' => null, 'milestone' => null, 'tags' => null, 'description' => null]),
            $this->entry(['id' => 5, 'kind' => 'REMOVED', 'hours' => -0.25]),
        ];

        $rows = (new TimesheetTableRows(self::KINDS))->build($entries);

        $this->assertCount(count($entries), $rows);
        foreach ($entries as $index => $entry) {
            $this->assertSame([
                (string) $entry['id'],
                $entry['workDate'],
                (string) format($entry['workDate'])->date(),
                (string) $entry['hours'],
                Format::hoursMinutes($entry['hours'], __('text.hours_minutes_short')),
                (string) $entry['planHours'],
                (string) ($entry['planHours'] - $entry['hours']),
                (string) $entry['ticketId'],
                (string) $entry['headline'],
                (string) $entry['projectId'],
                (string) $entry['name'],
                (string) $entry['clientId'],
                (string) $entry['clientName'],
                sprintf(__('text.full_name'), $entry['firstname'], $entry['lastname']),
                __(self::KINDS[$entry['kind'] ?? 'GENERAL_BILLABLE'] ?? self::KINDS['GENERAL_BILLABLE']),
                (string) $entry['milestone'],
                (string) $entry['tags'],
                (string) $entry['description'],
                $entry['invoicedEmpl'] == '1' ? (string) format($entry['invoicedEmplDate'])->date() : null,
                $entry['invoicedComp'] == '1' ? (string) format($entry['invoicedCompDate'])->date() : null,
                $entry['paid'] == '1' ? (string) format($entry['paidDate'])->date() : null,
            ], $rows[$index], 'Entry '.$entry['id']);
        }
    }

    public function test_a_stored_label_shows_as_its_type(): void
    {
        [$label, $madeUp] = (new TimesheetTableRows(self::KINDS))->build([
            $this->entry(['kind' => 'label.testing']),
            $this->entry(['kind' => 'Consulting']),
        ]);

        $this->assertSame(__('label.testing'), $label[14]);
        $this->assertSame(__('label.general_billable'), $madeUp[14]);
    }

    public function test_an_entry_that_is_not_invoiced_is_not_the_same_as_one_without_a_date(): void
    {
        [$notInvoiced, $noDate] = (new TimesheetTableRows(self::KINDS))->build([
            $this->entry(['invoicedComp' => 0]),
            $this->entry(['invoicedComp' => 1, 'invoicedCompDate' => null]),
        ]);

        $this->assertNull($notInvoiced[19], 'Shows a checkbox.');
        $this->assertSame('', $noDate[19], 'Shows an empty cell.');
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function entry(array $changes = []): array
    {
        return array_merge([
            'id' => 1,
            'workDate' => '2026-12-18 12:00:00',
            'hours' => 2.0,
            'planHours' => 4.0,
            'ticketId' => 3,
            'headline' => 'Visit the partner school & "library"',
            'projectId' => 2,
            'name' => 'Early literacy',
            'clientId' => 1,
            'clientName' => 'Riverbend',
            'firstname' => 'Ana',
            'lastname' => "O'Neil",
            'kind' => 'GENERAL_BILLABLE',
            'milestone' => 'Baseline survey',
            'tags' => 'grant A',
            'description' => 'On site',
            'invoicedEmpl' => 0,
            'invoicedEmplDate' => null,
            'invoicedComp' => 0,
            'invoicedCompDate' => null,
            'paid' => 0,
            'paidDate' => null,
        ], $changes);
    }
}

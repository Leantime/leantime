<?php

declare(strict_types=1);

namespace Leantime\Domain\Timesheets\Support;

use Leantime\Core\Support\Format;

/**
 * Turns time entries into the compact rows the All Timesheets table draws from.
 *
 * A period can hold tens of thousands of entries, so the page carries their values and the browser
 * draws only the rows it shows (timesheetsController.js, allTimesheetsColumns). A year of entries
 * repeats the same few hundred dates and lengths: each is formatted once.
 */
class TimesheetTableRows
{
    /** @var array<string, string> */
    private array $dates = [];

    /** @var array<string, string> */
    private array $durations = [];

    /** @var array<string, string> */
    private array $kindLabels = [];

    /**
     * @param  array<string, string>  $kinds  Language keys by kind of booking.
     */
    public function __construct(private readonly array $kinds) {}

    /**
     * One list per entry, in the order timesheetsController.js reads it: id, stored work date (UTC),
     * work date as the person reads it, hours, hours as "1h 30m", planned hours, planned minus logged,
     * to-do id and headline, project id and name, client id and name, employee, kind (translated),
     * milestone, tags, description, and the dates it was invoiced, invoiced (company) and paid:
     * null when it wasn't.
     *
     * Values are plain text: the browser escapes them. Only the kind is a translation, which may hold HTML.
     *
     * @param  array<int, array<string, mixed>>  $entries  Rows from Timesheets::getAll().
     * @return list<list<string|null>>
     */
    public function build(array $entries): array
    {
        $fullName = __('text.full_name');
        $rows = [];

        foreach ($entries as $entry) {
            $rows[] = [
                (string) $entry['id'],
                (string) $entry['workDate'],
                $this->date($entry['workDate']),
                (string) $entry['hours'],
                $this->duration($entry['hours']),
                (string) $entry['planHours'],
                (string) ($entry['planHours'] - $entry['hours']),
                (string) $entry['ticketId'],
                (string) $entry['headline'],
                (string) $entry['projectId'],
                (string) $entry['name'],
                (string) $entry['clientId'],
                (string) $entry['clientName'],
                sprintf($fullName, $entry['firstname'], $entry['lastname']),
                $this->kindLabel((string) ($entry['kind'] ?? '')),
                (string) $entry['milestone'],
                (string) $entry['tags'],
                (string) $entry['description'],
                $entry['invoicedEmpl'] == '1' ? $this->date($entry['invoicedEmplDate']) : null,
                $entry['invoicedComp'] == '1' ? $this->date($entry['invoicedCompDate']) : null,
                $entry['paid'] == '1' ? $this->date($entry['paidDate']) : null,
            ];
        }

        return $rows;
    }

    private function date(mixed $stored): string
    {
        return $this->dates[(string) $stored] ??= (string) format($stored)->date();
    }

    private function duration(mixed $hours): string
    {
        return $this->durations[(string) $hours] ??= Format::hoursMinutes($hours, __('text.hours_minutes_short'));
    }

    private function kindLabel(string $kind): string
    {
        return $this->kindLabels[$kind] ??= (string) __($this->kinds[$kind] ?? $this->kinds['GENERAL_BILLABLE']);
    }
}

<?php

namespace Unit\app\Domain\Timesheets\Repositories;

use Illuminate\Database\SQLiteConnection;
use Leantime\Domain\Timesheets\Repositories\Timesheets;
use Unit\TestCase;

/**
 * The invoice-safe writes against a real (in-memory) database: each checks "not invoiced or paid
 * yet" in the same statement it writes with, so nothing done meanwhile is overwritten.
 */
final class InvoiceMarkingTest extends TestCase
{
    private Timesheets $timesheets;

    private SQLiteConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $this->connection->statement('CREATE TABLE zp_timesheets (id INTEGER PRIMARY KEY, hours REAL, invoicedEmpl INTEGER NULL, invoicedEmplDate TEXT NULL, paid INTEGER NULL, paidDate TEXT NULL, modified TEXT NULL, workDate TEXT NULL, kind TEXT NULL, description TEXT NULL)');
        foreach ([
            ['id' => 1, 'hours' => 2, 'invoicedEmpl' => null, 'invoicedEmplDate' => null, 'paid' => null, 'paidDate' => null],
            ['id' => 2, 'hours' => 3, 'invoicedEmpl' => 1, 'invoicedEmplDate' => '2026-11-30 10:00:00', 'paid' => 0, 'paidDate' => null],
            ['id' => 3, 'hours' => 1, 'invoicedEmpl' => 0, 'invoicedEmplDate' => null, 'paid' => 1, 'paidDate' => '2026-12-01 10:00:00'],
        ] as $row) {
            $this->connection->table('zp_timesheets')->insert($row);
        }

        $this->timesheets = (new \ReflectionClass(Timesheets::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Timesheets::class, 'db'))->setValue($this->timesheets, $this->connection);
    }

    public function test_marking_counts_only_entries_it_changed_and_keeps_existing_dates(): void
    {
        $this->assertSame(2, $this->timesheets->markWhereUnmarked([1, 2, 3], 'invoicedEmpl'));
        $this->assertSame(0, $this->timesheets->markWhereUnmarked([1, 2, 3], 'invoicedEmpl'), 'a second run changes nothing');
        $this->assertSame('2026-11-30 10:00:00', $this->connection->table('zp_timesheets')->where('id', 2)->value('invoicedEmplDate'));

        $this->assertSame(2, $this->timesheets->markWhereUnmarked([1, 2, 3], 'paid'));
        $this->assertSame('2026-12-01 10:00:00', $this->connection->table('zp_timesheets')->where('id', 3)->value('paidDate'));
    }

    public function test_time_that_is_not_on_a_to_do_is_found_without_a_project(): void
    {
        $this->connection->statement('ALTER TABLE zp_timesheets ADD COLUMN ticketId INTEGER NULL');
        $this->connection->statement('CREATE TABLE zp_tickets (id INTEGER PRIMARY KEY, projectId INTEGER)');
        $this->connection->table('zp_tickets')->insert(['id' => 5, 'projectId' => 4]);
        $this->connection->table('zp_timesheets')->where('id', 1)->update(['ticketId' => 5]);
        $this->connection->table('zp_timesheets')->where('id', 2)->update(['ticketId' => Timesheets::GENERAL_WORK_TICKET_ID]);

        $entries = array_column($this->timesheets->getEntriesForInvoicing([1, 2, 99]), null, 'id');

        $this->assertSame([1, 2], array_keys($entries), 'an id that doesn\'t exist is not in the answer');
        $this->assertSame([5, 4], [$entries[1]['todoId'], $entries[1]['projectId']]);
        $this->assertSame([null, null], [$entries[2]['todoId'], $entries[2]['projectId']]);
    }

    public function test_edits_and_deletes_only_touch_entries_still_open(): void
    {
        $this->assertTrue($this->timesheets->patchTime(1, ['hours' => 4]));
        $this->assertFalse($this->timesheets->patchTime(2, ['hours' => 4]), 'invoiced');
        $this->assertFalse($this->timesheets->patchTime(3, ['hours' => 4]), 'paid');
        $this->assertSame(3.0, (float) $this->connection->table('zp_timesheets')->where('id', 2)->value('hours'));

        $this->assertFalse($this->timesheets->deleteTimeIfNotInvoiced(2));
        $this->assertTrue($this->timesheets->deleteTimeIfNotInvoiced(1));
        $this->assertSame([2, 3], $this->connection->table('zp_timesheets')->orderBy('id')->pluck('id')->all());
    }
}

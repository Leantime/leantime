<?php

namespace Unit\app\Domain\Timesheets\Repositories;

use Carbon\CarbonImmutable;
use Illuminate\Database\MySqlConnection;
use Leantime\Core\Db\DatabaseHelper;
use Leantime\Core\Db\Db;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Core\Language;
use Leantime\Core\Support\CarbonMacros;
use Leantime\Domain\Setting\Repositories\Setting;
use Leantime\Domain\Tickets\Repositories\Tickets;
use Leantime\Domain\Timesheets\Repositories\Timesheets;
use PDO;
use Unit\TestCase;

final class TimesheetTicketLockTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private const VALUES = [
        'userId' => 2,
        'ticket' => 5,
        'date' => '2026-06-01 00:00:00',
        'kind' => 'GENERAL_BILLABLE',
        'hours' => 1,
        'id' => 8,
        'description' => '',
        'invoicedEmpl' => null,
        'invoicedComp' => null,
        'invoicedEmplDate' => null,
        'invoicedCompDate' => null,
        'paid' => null,
        'paidDate' => null,
    ];

    /**
     * Build the real repositories and query builder, without opening a MySQL connection.
     *
     * @return array{Timesheets, MySqlConnection}
     */
    private function repositories(): array
    {
        $connection = $this->getMockBuilder(MySqlConnection::class)
            ->setConstructorArgs([$this->createMock(PDO::class)])
            ->onlyMethods(['select', 'insert', 'affectingStatement'])
            ->getMock();
        $db = $this->make(Db::class, ['getConnection' => $connection]);
        $helper = $this->make(DatabaseHelper::class);
        $tickets = new Tickets($db, $this->make(Language::class), $helper, $this->make(Setting::class));

        return [new Timesheets($db, $helper, $tickets), $connection];
    }

    public function test_time_writes_lock_the_ticket_before_writing(): void
    {
        session(['userdata.id' => 2, 'usersettings.timezone' => 'UTC']);
        CarbonImmutable::mixin(new CarbonMacros('UTC', 'en-US', 'Y-m-d', 'H:i'));

        foreach (['addTime', 'upsertTimesheetEntry', 'punchOut', 'updateTime'] as $method) {
            [$timesheets, $connection] = $this->repositories();
            $locked = false;
            $wrote = false;
            $connection->method('select')->willReturnCallback(function ($sql, $bindings) use ($connection, &$locked): array {
                if (str_contains($sql, 'from `zp_tickets`')) {
                    $this->assertStringEndsWith('for update', $sql);
                    $this->assertSame([5], $bindings);
                    $this->assertSame(1, $connection->transactionLevel());
                    $locked = true;

                    return [(object) ['id' => 5]];
                }

                $this->assertTrue($locked, $sql);

                return str_contains($sql, 'from `zp_punch_clock`') ? [(object) ['punchIn' => time() - 3600]] : [];
            });
            $connection->method('insert')->willReturnCallback(function ($sql) use ($connection, &$locked, &$wrote): bool {
                $this->assertTrue($locked, $sql);
                $this->assertGreaterThan(0, $connection->transactionLevel());
                $this->assertStringStartsWith('insert into `zp_timesheets`', $sql);
                $wrote = true;

                return true;
            });
            $connection->method('affectingStatement')->willReturnCallback(function ($sql) use ($connection, &$locked, &$wrote): int {
                if (str_starts_with($sql, 'insert into `zp_timesheets`') || str_contains($sql, 'set `ticketId` = ?')) {
                    $this->assertTrue($locked, $sql);
                    $this->assertGreaterThan(0, $connection->transactionLevel());
                    $wrote = true;
                }

                return 0;
            });

            if ($method === 'punchOut') {
                $this->assertSame(1.0, $timesheets->punchOut(5));
            } else {
                $timesheets->{$method}(self::VALUES);
            }

            $this->assertTrue($wrote, $method);
            $this->assertSame(0, $connection->transactionLevel());
        }
    }

    public function test_time_writes_fail_if_the_ticket_was_deleted(): void
    {
        [$timesheets, $connection] = $this->repositories();
        $connection->expects($this->exactly(4))->method('select')->willReturn([]);
        $connection->expects($this->never())->method('insert');
        $connection->expects($this->once())->method('affectingStatement')
            ->with($this->stringContains('delete from `zp_punch_clock`'))->willReturn(1);

        foreach (['addTime', 'upsertTimesheetEntry', 'updateTime'] as $method) {
            try {
                $timesheets->{$method}(self::VALUES);
                $this->fail($method.' accepted a deleted ticket.');
            } catch (AuthorizationException) {
                $this->assertSame(0, $connection->transactionLevel());
            }
        }

        $this->assertFalse($timesheets->punchOut(5));
    }

    /** General work (ticket id -1) has no ticket to lock, but still writes in a transaction. */
    public function test_general_work_is_written_without_a_ticket(): void
    {
        foreach (['addTime', 'upsertTimesheetEntry', 'updateTime'] as $method) {
            [$timesheets, $connection] = $this->repositories();
            $wrote = false;
            $connection->method('select')->willReturnCallback(function ($sql): array {
                $this->assertStringNotContainsString('`zp_tickets`', $sql);

                return [];
            });
            $write = function ($sql, $bindings) use ($connection, &$wrote): int {
                if (! str_starts_with($sql, 'delete')) {
                    $this->assertContains(-1, $bindings);
                    $this->assertGreaterThan(0, $connection->transactionLevel());
                    $wrote = true;
                }

                return 1;
            };
            $connection->method('insert')->willReturnCallback(fn ($sql, $bindings): bool => (bool) $write($sql, $bindings));
            $connection->method('affectingStatement')->willReturnCallback($write);

            $timesheets->{$method}(['ticket' => Timesheets::GENERAL_WORK_TICKET_ID] + self::VALUES);

            $this->assertTrue($wrote, $method);
            $this->assertSame(0, $connection->transactionLevel());
        }
    }
}

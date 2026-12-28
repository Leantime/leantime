<?php

declare(strict_types=1);

namespace Unit\app\Domain\Timesheets\Repositories;

use Carbon\CarbonImmutable;
use Illuminate\Database\SQLiteConnection;
use Leantime\Domain\Timesheets\Repositories\Timesheets;
use Unit\TestCase;

/** The type filter finds entries under the type the lists show for them. */
final class WorkTypeFilterTest extends TestCase
{
    private Timesheets $timesheets;

    protected function setUp(): void
    {
        parent::setUp();

        $connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        foreach ([
            'zp_timesheets (id INTEGER PRIMARY KEY, userId INTEGER, ticketId INTEGER, workDate TEXT, hours REAL, description TEXT, kind TEXT NULL, invoicedEmpl INTEGER, invoicedComp INTEGER, invoicedEmplDate TEXT, invoicedCompDate TEXT, paid INTEGER, paidDate TEXT)',
            'zp_user (id INTEGER, firstname TEXT, lastname TEXT)',
            'zp_tickets (id INTEGER, projectId INTEGER, headline TEXT, planHours REAL, tags TEXT, modified TEXT, milestoneid INTEGER)',
            'zp_projects (id INTEGER, name TEXT, clientId INTEGER)',
            'zp_clients (id INTEGER, name TEXT)',
        ] as $table) {
            $connection->statement('CREATE TABLE '.$table);
        }
        foreach ([1 => 'Consulting', 2 => 'label.development', 3 => 'DEVELOPMENT', 4 => 'GENERAL_BILLABLE', 5 => null, 6 => 'label.general_not_billable'] as $id => $kind) {
            $connection->table('zp_timesheets')->insert(['id' => $id, 'userId' => 1, 'ticketId' => 3, 'workDate' => '2026-12-22 12:00:00', 'hours' => 1, 'kind' => $kind]);
        }

        $this->timesheets = (new \ReflectionClass(Timesheets::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Timesheets::class, 'db'))->setValue($this->timesheets, $connection);
    }

    public function test_the_type_filter_finds_what_the_lists_show_under_that_type(): void
    {
        $this->assertSame([1, 2, 3, 4, 5, 6], $this->idsOfKind('all'));
        $this->assertSame([1, 4, 5], $this->idsOfKind('GENERAL_BILLABLE'), 'unknown types show as General, billable');
        $this->assertSame([2, 3], $this->idsOfKind('DEVELOPMENT'));
        $this->assertSame([6], $this->idsOfKind('GENERAL_NOT_BILLABLE'));
        $this->assertSame([], $this->idsOfKind('TESTING'));
        $this->assertSame([1], $this->idsOfKind('Consulting'), 'an API caller can still ask for a stored type');
    }

    /** @return list<int> */
    private function idsOfKind(string $kind): array
    {
        $rows = $this->timesheets->getAll(-1, $kind, CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-12-31'), null, '-1', '-1', '-1', -1, -1);
        $ids = array_map(intval(...), array_column($rows ?: [], 'id'));
        sort($ids);

        return $ids;
    }
}

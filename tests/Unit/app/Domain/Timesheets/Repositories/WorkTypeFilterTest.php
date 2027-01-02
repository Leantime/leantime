<?php

declare(strict_types=1);

namespace Unit\app\Domain\Timesheets\Repositories;

use Carbon\CarbonImmutable;
use Illuminate\Database\SQLiteConnection;
use Leantime\Domain\Timesheets\Repositories\Timesheets;
use Leantime\Domain\Timesheets\Support\WorkType;
use Unit\TestCase;

/** The type filter finds entries under the type the lists show for them. */
final class WorkTypeFilterTest extends TestCase
{
    /** The type stored on each entry, by entry id. */
    private const STORED = [
        1 => 'Consulting',
        2 => 'label.development',
        3 => 'DEVELOPMENT',
        4 => 'GENERAL_BILLABLE',
        5 => null,
        6 => 'label.general_not_billable',
        7 => 'development',
        8 => 'Label.Development',
        9 => 'general_billable',
    ];

    private Timesheets $timesheets;

    /** @param string $collation NOCASE compares like MySQL's default collation, BINARY like PostgreSQL. */
    private function createEntries(string $collation): void
    {
        $connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        foreach ([
            'zp_timesheets (id INTEGER PRIMARY KEY, userId INTEGER, ticketId INTEGER, workDate TEXT, hours REAL, description TEXT, kind TEXT COLLATE '.$collation.' NULL, invoicedEmpl INTEGER, invoicedComp INTEGER, invoicedEmplDate TEXT, invoicedCompDate TEXT, paid INTEGER, paidDate TEXT)',
            'zp_user (id INTEGER, firstname TEXT, lastname TEXT)',
            'zp_tickets (id INTEGER, projectId INTEGER, headline TEXT, planHours REAL, tags TEXT, modified TEXT, milestoneid INTEGER)',
            'zp_projects (id INTEGER, name TEXT, clientId INTEGER)',
            'zp_clients (id INTEGER, name TEXT)',
        ] as $table) {
            $connection->statement('CREATE TABLE '.$table);
        }
        foreach (self::STORED as $id => $kind) {
            $connection->table('zp_timesheets')->insert(['id' => $id, 'userId' => 1, 'ticketId' => 3, 'workDate' => '2026-12-22 12:00:00', 'hours' => 1, 'kind' => $kind]);
        }

        $this->timesheets = (new \ReflectionClass(Timesheets::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Timesheets::class, 'db'))->setValue($this->timesheets, $connection);
    }

    /** @dataProvider collations */
    public function test_the_type_filter_finds_what_the_lists_show_under_that_type(string $collation): void
    {
        $this->createEntries($collation);

        $this->assertSame([1, 2, 3, 4, 5, 6, 7, 8, 9], $this->idsOfKind('all'));
        $this->assertSame([1, 4, 5, 9], $this->idsOfKind('GENERAL_BILLABLE'), 'unknown types and no type show as General, billable');
        $this->assertSame([2, 3, 7, 8], $this->idsOfKind('DEVELOPMENT'), 'upper and lower case read the same');
        $this->assertSame([2, 3, 7, 8], $this->idsOfKind('development'));
        $this->assertSame([6], $this->idsOfKind('GENERAL_NOT_BILLABLE'));
        $this->assertSame([], $this->idsOfKind('TESTING'));
        $this->assertSame([1], $this->idsOfKind('Consulting'), 'an API caller can still ask for a stored type');
    }

    /**
     * Every entry is under exactly the type the lists show for it, on both kinds of column.
     *
     * @dataProvider collations
     */
    public function test_the_filter_and_the_lists_agree_on_every_entry(string $collation): void
    {
        $this->createEntries($collation);

        $shown = [];
        foreach (self::STORED as $id => $kind) {
            $shown[WorkType::shownAs($kind, $this->timesheets->kind)][] = $id;
        }
        foreach (array_keys($this->timesheets->kind) as $type) {
            $this->assertSame($shown[$type] ?? [], $this->idsOfKind($type), $type);
        }
    }

    /** @return array<string, array{string}> */
    public static function collations(): array
    {
        return ['case matters' => ['BINARY'], 'case is ignored' => ['NOCASE']];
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

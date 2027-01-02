<?php

namespace Unit\app\Domain\Timesheets\Repositories;

use Illuminate\Database\MySqlConnection;
use Illuminate\Database\PostgresConnection;
use Leantime\Core\Db\DatabaseHelper;
use Leantime\Domain\Timesheets\Repositories\Timesheets;
use Unit\TestCase;

/**
 * The hours on a to-do are added up per day, and each day keeps one row. Two entries on one day can have different
 * times (people in different time zones), so the time may not be part of the grouping: a second row for the same day
 * would replace the first, and its hours would be missing from the total.
 *
 * Checks the statement in pretend mode: nothing runs.
 */
final class LoggedHoursPerDayTest extends TestCase
{
    /** @dataProvider databases */
    public function test_a_day_is_one_row(string $connectionClass, string $driver, string $column): void
    {
        $connection = new $connectionClass(new \PDO('sqlite::memory:'), '', '', ['driver' => $driver]);
        $timesheets = (new \ReflectionClass(Timesheets::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Timesheets::class, 'db'))->setValue($timesheets, $connection);
        (new \ReflectionProperty(Timesheets::class, 'dbHelper'))->setValue($timesheets, new DatabaseHelper($connection));

        $queries = $connection->pretend(fn () => $timesheets->getLoggedHoursForTicket(2));

        $this->assertCount(1, $queries);
        $statement = (string) $queries[0]['query'];
        $this->assertStringContainsString('MIN(zp_timesheets.'.$column.') AS workdate', $statement);
        $this->assertSame(1, preg_match('/group by (.*) order by/is', $statement, $grouping));
        // Only the day, month and year taken from the date, never the date with its time.
        $withoutFunctions = preg_replace('/\w+\((?:EXTRACT)?[^()]*\)/i', '', $grouping[1]);
        $this->assertStringNotContainsString('workDate', $withoutFunctions);
    }

    public static function databases(): array
    {
        return [
            'PostgreSQL' => [PostgresConnection::class, 'pgsql', '"workDate"'],
            'MySQL' => [MySqlConnection::class, 'mysql', '`workDate`'],
        ];
    }
}

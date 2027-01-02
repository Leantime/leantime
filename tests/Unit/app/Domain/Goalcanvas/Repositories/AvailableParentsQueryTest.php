<?php

namespace Unit\app\Domain\Goalcanvas\Repositories;

use Codeception\Test\Feature\Stub;
use Illuminate\Database\PostgresConnection;
use Leantime\Core\Db\DatabaseHelper;
use Leantime\Domain\Goalcanvas\Repositories\Goalcanvas;
use Leantime\Domain\Logicmodelcanvas\Repositories\Logicmodelcanvas;
use PHPUnit\Framework\Attributes\DataProvider;
use Unit\TestCase;

/**
 * The list of parent goals joins tables that all have an id, so its grouping has to say whose id.
 * Checks the statement built for PostgreSQL, in pretend mode: nothing runs. Logic models use the
 * older Canvas repository, which has its own copy of the query.
 */
final class AvailableParentsQueryTest extends TestCase
{
    use Stub;

    /**
     * @return array<string, array{class-string}>
     */
    public static function repositories(): array
    {
        return ['goals' => [Goalcanvas::class], 'logic models' => [Logicmodelcanvas::class]];
    }

    /**
     * @dataProvider repositories
     *
     * @param  class-string  $class
     */
    #[DataProvider('repositories')]
    public function test_the_grouping_says_whose_id(string $class): void
    {
        $connection = new PostgresConnection(new \PDO('sqlite::memory:'), '', '', ['driver' => 'pgsql']);
        $repository = $this->make($class, ['connection' => $connection, 'dbHelper' => new DatabaseHelper($connection)]);

        $queries = $connection->pretend(fn () => $repository->getAllAvailableParents(5));

        $this->assertCount(1, $queries);
        $this->assertStringContainsString('group by "zp_canvas_items"."id", "board"."id"', $queries[0]['query']);
    }
}

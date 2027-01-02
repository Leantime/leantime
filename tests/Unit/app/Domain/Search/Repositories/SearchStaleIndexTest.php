<?php

namespace Unit\app\Domain\Search\Repositories;

use Illuminate\Database\MySqlConnection;
use Leantime\Core\Db\DatabaseHelper;
use Leantime\Domain\Search\Models\SearchQuery;
use Leantime\Domain\Search\Repositories\Search;
use Unit\TestCase;

/**
 * A stale MySQL full-text index returns no rows and no error, so a search that finds nothing there has to
 * look again with LIKE (#4158).
 */
final class SearchStaleIndexTest extends TestCase
{
    /**
     * Search comments on a fake MySQL connection and report which paths ran.
     *
     * @param  bool  $indexHasMatches  Whether the full-text index knows any matching row.
     * @param  int  $offset  Where the page starts; the index's only match is on the first page.
     * @return array{paths: list<string>, rows: list<mixed>}
     */
    private function search(bool $indexHasMatches, int $offset = 0): array
    {
        $connection = new class(new \PDO('sqlite::memory:'), '', '', ['driver' => 'mysql']) extends MySqlConnection
        {
            /** @var list<string> */
            public array $paths = [];

            public bool $indexHasMatches = false;

            public int $offset = 0;

            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = [])
            {
                if (! str_contains($query, 'AGAINST')) {
                    $this->paths[] = 'like';

                    return [(object) ['id' => 2]];
                }

                if (str_starts_with($query, 'select exists')) {
                    $this->paths[] = 'exists';

                    return [(object) ['exists' => (int) $this->indexHasMatches]];
                }

                $this->paths[] = 'fulltext';

                return $this->indexHasMatches && $this->offset === 0 ? [(object) ['id' => 1]] : [];
            }
        };
        $connection->indexHasMatches = $indexHasMatches;
        $connection->offset = $offset;

        $search = (new \ReflectionClass(Search::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Search::class, 'connection'))->setValue($search, $connection);
        (new \ReflectionProperty(Search::class, 'dbHelper'))->setValue($search, new DatabaseHelper($connection));

        $rows = $search->searchComments(new SearchQuery('report', 1, [1, 2], 10, $offset));

        return ['paths' => $connection->paths, 'rows' => array_column($rows, 'id')];
    }

    public function test_like_is_used_when_the_index_finds_nothing(): void
    {
        $this->assertSame(['paths' => ['fulltext', 'like'], 'rows' => [2]], $this->search(false));
        $this->assertSame(['paths' => ['fulltext', 'exists', 'like'], 'rows' => [2]], $this->search(false, 10));
    }

    public function test_like_is_not_used_when_the_index_has_matches(): void
    {
        $this->assertSame(['paths' => ['fulltext'], 'rows' => [1]], $this->search(true));
        $this->assertSame(['paths' => ['fulltext', 'exists'], 'rows' => []], $this->search(true, 10));
    }
}

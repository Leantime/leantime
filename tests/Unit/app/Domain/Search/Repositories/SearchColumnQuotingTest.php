<?php

namespace Unit\app\Domain\Search\Repositories;

use Illuminate\Database\PostgresConnection;
use Leantime\Core\Db\DatabaseHelper;
use Leantime\Domain\Search\Models\SearchQuery;
use Leantime\Domain\Search\Repositories\Search;
use PHPUnit\Framework\Attributes\DataProvider;
use Unit\TestCase;

/**
 * PostgreSQL lower-cases names that aren't quoted and reserves the word user, so every camelCase
 * name and every use of the user alias has to be quoted. Checks the SQL each search builds for
 * PostgreSQL, in pretend mode: nothing runs.
 */
class SearchColumnQuotingTest extends TestCase
{
    /**
     * @return array<string, array{callable(Search): mixed}>
     */
    public static function searches(): array
    {
        $query = new SearchQuery('report', 1, [1, 2]);

        return [
            'comments' => [fn (Search $search) => $search->searchComments($query)],
            'comment target' => [fn (Search $search) => $search->getCommentTarget(1, 1)],
            'files' => [fn (Search $search) => $search->searchFiles($query)],
            'file target' => [fn (Search $search) => $search->getFileTarget(1)],
            'users' => [fn (Search $search) => $search->searchUsers($query)],
            'tickets' => [fn (Search $search) => $search->searchTickets($query)],
            'projects' => [fn (Search $search) => $search->searchProjects($query)],
        ];
    }

    /**
     * @dataProvider searches
     */
    #[DataProvider('searches')]
    public function test_names_are_quoted_for_postgresql(callable $run): void
    {
        $connection = new PostgresConnection(new \PDO('sqlite::memory:'), '', '', ['driver' => 'pgsql']);
        $search = (new \ReflectionClass(Search::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Search::class, 'connection'))->setValue($search, $connection);
        (new \ReflectionProperty(Search::class, 'dbHelper'))->setValue($search, new DatabaseHelper($connection));

        $queries = $connection->pretend(fn () => $run($search));

        $this->assertNotEmpty($queries);
        foreach ($queries as $query) {
            $unquoted = preg_replace(["/'[^']*'/", '/"[^"]*"/'], ' ', $query['query']);

            $this->assertDoesNotMatchRegularExpression('/\b[a-z]+[A-Z]\w*/', $unquoted, 'unquoted camelCase name');
            $this->assertDoesNotMatchRegularExpression('/\buser\b/', $unquoted, 'unquoted reserved word');
        }
    }
}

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
final class SearchColumnQuotingTest extends TestCase
{
    /** Columns whose real names are all lower case, so PostgreSQL finds them without quotes. */
    private const LOWER_CASE_NAMES = ['ticket.headline', 'item.title', 'item.description', 'comment.module'];

    /** The camelCase columns and aliases these searches use, quoted or not, as they are really spelled. */
    private const CAMEL_CASE_NAMES = ['projectId', 'moduleId', 'userId', 'editorId', 'canvasId', 'clientId', 'realName', 'encName', 'jobTitle', 'hostProject', 'hostTitle', 'projectName', 'clientName', 'authorFirstname', 'authorLastname'];

    /**
     * @return array<string, array{callable(Search): mixed}>
     */
    public static function searches(): array
    {
        $query = new SearchQuery('report', 1, [1, 2]);

        return [
            'comments' => [fn (Search $search): array => $search->searchComments($query)],
            'comment target' => [fn (Search $search): ?array => $search->getCommentTarget(1, 1)],
            'files' => [fn (Search $search): array => $search->searchFiles($query)],
            'file target' => [fn (Search $search): ?array => $search->getFileTarget(1)],
            'users' => [fn (Search $search): array => $search->searchUsers($query)],
            'tickets' => [fn (Search $search): array => $search->searchTickets($query)],
            'projects' => [fn (Search $search): array => $search->searchProjects($query)],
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
            $names = preg_replace("/'[^']*'/", ' ', $query['query']);
            preg_match_all('/"([^"]*)"/', $names, $quoted);
            $this->assertSame([], preg_grep('/\./', $quoted[1]), 'table and column quoted as one name');

            preg_match_all('/\w+/', $names, $words);
            $spelling = array_combine(array_map(strtolower(...), self::CAMEL_CASE_NAMES), self::CAMEL_CASE_NAMES);
            $misspelled = array_filter($words[0], fn (string $word): bool => ($spelling[strtolower($word)] ?? $word) !== $word);
            $this->assertSame([], array_values($misspelled), 'name in the wrong case');

            // Without quotes a name is lower-cased, so only these all-lower-case ones may go without.
            $unquoted = preg_replace('/"[^"]*"/', ' ', $names);
            preg_match_all('/\b\w+\.\w+/', $unquoted, $references);
            $this->assertSame([], array_values(array_diff($references[0], self::LOWER_CASE_NAMES)), 'unquoted column');
            $this->assertDoesNotMatchRegularExpression('/\b[a-z]+[A-Z]\w*/', $unquoted, 'unquoted camelCase name');
            $this->assertDoesNotMatchRegularExpression('/\buser\b/i', $unquoted, 'unquoted reserved word');
        }
    }
}

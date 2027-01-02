<?php

namespace Unit\app\Domain\Reports\Repositories;

use Illuminate\Database\PostgresConnection;
use Leantime\Core\Db\DatabaseHelper;
use Leantime\Domain\Reports\Repositories\ReportEngine;
use Unit\TestCase;

/**
 * PostgreSQL lower-cases names that aren't quoted, so every camelCase name has to be quoted.
 * Checks the SQL built for PostgreSQL, in pretend mode: nothing runs.
 */
final class ReportEngineColumnQuotingTest extends TestCase
{
    public function test_names_are_quoted_for_postgresql(): void
    {
        $connection = new PostgresConnection(new \PDO('sqlite::memory:'), '', '', ['driver' => 'pgsql']);
        $engine = (new \ReflectionClass(ReportEngine::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(ReportEngine::class, 'connection'))->setValue($engine, $connection);
        (new \ReflectionProperty(ReportEngine::class, 'dbHelper'))->setValue($engine, new DatabaseHelper($connection));

        $queries = $connection->pretend(function () use ($engine): void {
            $engine->getLatestStatusUpdateForProjects([1, 2]);
            $engine->getHoursLoggedForProjects([1, 2], '2026-12-01 00:00:00', '2026-12-31 23:59:59');
        });

        $this->assertCount(2, $queries);
        foreach ($queries as $query) {
            $unquoted = preg_replace(["/'[^']*'/", '/"[^"]*"/'], ' ', $query['query']);
            $this->assertDoesNotMatchRegularExpression('/\b[a-z]+[A-Z]\w*/', $unquoted);
        }
    }
}

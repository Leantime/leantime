<?php

namespace Unit\app\Domain\Install\Services;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use Leantime\Core\Plugins\Plugins;
use Leantime\Core\UI\Template;
use Leantime\Domain\Install\Services\DatabaseCheck;
use Unit\TestCase;

/**
 * The installer says what is wrong with the database connection before it shows the form. The page
 * is public, so it only names the kind of problem.
 */
final class DatabaseCheckTest extends TestCase
{
    /** A connection error the way Laravel throws it: the driver's PDOException, wrapped. */
    private static function connectionError(string $message, int $code): QueryException
    {
        $driverError = new \PDOException($message, $code);
        $driverError->errorInfo = ['HY000', $code, $message];

        return new QueryException('mysql', 'select 1', [], $driverError);
    }

    /**
     * @return array<string, array{0: string, 1: int, 2: string}>
     */
    public static function errors(): array
    {
        return [
            'MySQL: not running' => ['SQLSTATE[HY000] [2002] Connection refused', 2002, DatabaseCheck::UNREACHABLE],
            'MySQL: too many connections' => ['SQLSTATE[HY000] [1040] Too many connections', 1040, DatabaseCheck::UNREACHABLE],
            'MySQL: wrong password' => ["SQLSTATE[HY000] [1045] Access denied for user 'lt'@'10.0.0.5' (using password: YES)", 1045, DatabaseCheck::SIGN_IN],
            'MySQL: no such database' => ["SQLSTATE[HY000] [1049] Unknown database 'lt'", 1049, DatabaseCheck::MISSING],
            'MySQL: no rights on the database' => ["SQLSTATE[HY000] [1044] Access denied for user 'lt'@'%' to database 'lt'", 1044, DatabaseCheck::MISSING],
            'PostgreSQL: not running' => ['SQLSTATE[08006] [7] connection to server at "db", port 5432 failed: Connection refused', 7, DatabaseCheck::UNREACHABLE],
            'PostgreSQL: wrong password' => ['SQLSTATE[08006] [7] connection to server at "db" failed: FATAL:  password authentication failed for user "lt"', 7, DatabaseCheck::SIGN_IN],
            'PostgreSQL: no password set' => ['SQLSTATE[08006] [7] connection to server at "db" failed: fe_sendauth: no password supplied', 7, DatabaseCheck::SIGN_IN],
            'PostgreSQL: no such database' => ['SQLSTATE[08006] [7] connection to server at "db" failed: FATAL:  database "lt" does not exist', 7, DatabaseCheck::MISSING],
            'something else' => ['could not find driver', 0, DatabaseCheck::UNREACHABLE],
        ];
    }

    /**
     * @dataProvider errors
     */
    public function test_it_names_the_kind_of_problem(string $message, int $code, string $expected): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('select')->willThrowException(self::connectionError($message, $code));
        $db = $this->createStub(DatabaseManager::class);
        $db->method('connection')->willReturn($connection);

        $this->assertSame($expected, (new DatabaseCheck($db))->problem());
    }

    public function test_a_working_database_is_no_problem(): void
    {
        $db = $this->createStub(DatabaseManager::class);
        $db->method('connection')->willReturn($this->createStub(Connection::class));

        $this->assertNull((new DatabaseCheck($db))->problem());
    }

    public function test_every_kind_has_its_own_text(): void
    {
        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }

        $plugins = $this->createStub(Plugins::class);
        $plugins->method('getEnabledPluginPaths')->willReturn([]);
        app()->instance(Plugins::class, $plugins);
        app('view')->share('tpl', $this->createStub(Template::class));

        $texts = [];
        foreach ([DatabaseCheck::UNREACHABLE, DatabaseCheck::SIGN_IN, DatabaseCheck::MISSING] as $problem) {
            $html = view('install::databaseProblem', ['layout' => 'global::layouts.blank', 'problem' => $problem])->render();

            $this->assertStringNotContainsString('text.database_problem', $html, 'The text for '.$problem.' is missing.');
            $texts[] = $html;
        }

        $this->assertCount(3, array_unique($texts));
    }
}

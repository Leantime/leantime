<?php

namespace Unit\app\Core\Db;

use Codeception\Test\Feature\Stub;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\SQLiteConnection;
use Leantime\Core\Db\DatabaseHelper;
use Leantime\Core\Db\Db;
use Leantime\Domain\Connector\Models\Integration;
use Leantime\Domain\Connector\Repositories\Integrations;
use Unit\TestCase;

/**
 * The shared repository's patch(), insert() and get(), which the calendar, clients and integrations
 * use. Names are quoted the way each database needs, and an update has no LIMIT, which PostgreSQL
 * doesn't know. SQLite runs the statements and takes the same quotes as PostgreSQL.
 */
final class RepositoryWritesTest extends TestCase
{
    use Stub;

    private SQLiteConnection $connection;

    /** @var array<int, string> */
    private array $statements = [];

    private function repository(): Integrations
    {
        $pdo = new class('sqlite::memory:') extends \PDO
        {
            /** @var array<int, string> */
            public array $prepared = [];

            public function prepare(string $query, array $options = []): \PDOStatement|false
            {
                $this->prepared[] = $query;

                return parent::prepare($query, $options);
            }
        };
        $this->statements = &$pdo->prepared;
        $this->connection = new SQLiteConnection($pdo);
        $this->connection->getPdo()->exec('CREATE TABLE zp_integration (id INTEGER PRIMARY KEY, "providerId" TEXT, method TEXT, entity TEXT, fields TEXT, schedule TEXT, notes TEXT, auth TEXT, meta TEXT, "createdOn" TEXT, "createdBy" INTEGER, "lastSync" TEXT)');

        app()->instance(DatabaseHelper::class, new DatabaseHelper(new PostgresConnection($pdo, '', '', ['driver' => 'pgsql'])));
        $db = $this->make(Db::class, ['getConnection' => fn (): SQLiteConnection => $this->connection]);
        (new \ReflectionProperty(Db::class, 'connection'))->setValue($db, $this->connection);
        app()->instance(Db::class, $db);

        return new Integrations;
    }

    public function test_a_record_is_added_read_and_changed(): void
    {
        $repository = $this->repository();
        $integration = new Integration;
        $integration->providerId = 'csv';
        $integration->createdBy = 7;

        $id = (int) $repository->insert($integration);
        $this->connection->table('zp_integration')->insert(['id' => $id + 1, 'providerId' => 'other']);
        $this->assertTrue($repository->patch($id, ['providerId' => 'trello', 'notes' => 'Changed']));

        $saved = $repository->get($id);
        $this->assertSame('trello', $saved->providerId);
        $this->assertSame('Changed', $saved->notes);
        $this->assertSame('other', $this->connection->table('zp_integration')->where('id', $id + 1)->value('providerId'), 'only one record changes');

        $this->assertCount(3, preg_grep('/^(INSERT|UPDATE|SELECT).*zp_integration/', $this->statements), 'insert, patch and get');
        $written = implode("\n", preg_grep('/providerId/', $this->statements));
        $this->assertDoesNotMatchRegularExpression('/`|LIMIT/', $written);
        $this->assertDoesNotMatchRegularExpression('/[ (,]providerId/', $written, 'the name is quoted');
    }
}

<?php

namespace Unit\app\Domain\Clients\Repositories;

use Illuminate\Database\SQLiteConnection;
use Leantime\Domain\Clients\Repositories\Clients;
use Unit\TestCase;

/**
 * clientNameExists() against a real (in-memory) database: a client's name is matched ignoring
 * case and spaces around it.
 */
final class ClientNameTest extends TestCase
{
    private Clients $clients;

    protected function setUp(): void
    {
        parent::setUp();

        $connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $connection->statement('CREATE TABLE zp_clients (id INTEGER PRIMARY KEY, name VARCHAR(200))');
        $connection->table('zp_clients')->insert([['id' => 1, 'name' => ' Harbor Coffee '], ['id' => 2, 'name' => 'Acme']]);

        $this->clients = (new \ReflectionClass(Clients::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Clients::class, 'db'))->setValue($this->clients, $connection);
    }

    public function test_a_name_matches_ignoring_case_and_spaces_around_it(): void
    {
        $this->assertTrue($this->clients->clientNameExists('harbor coffee'));
        $this->assertTrue($this->clients->clientNameExists('  HARBOR COFFEE'));
        $this->assertTrue($this->clients->clientNameExists('acme'));
        $this->assertFalse($this->clients->clientNameExists('Harbor'));
        $this->assertFalse($this->clients->clientNameExists('Harbor Coffee Roasters'));
    }
}

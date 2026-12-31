<?php

namespace Unit\app\Domain\Users\Repositories;

use Codeception\Test\Feature\Stub;
use Illuminate\Database\SQLiteConnection;
use Leantime\Core\Configuration\Environment;
use Leantime\Domain\Users\Repositories\Users;
use Unit\TestCase;

/**
 * A calendar feed address carries a hash of its owner's id. The owner is found without a SHA1
 * function in the database; SQLite, like PostgreSQL, doesn't have one.
 */
final class UserOfCalendarFeedTest extends TestCase
{
    use Stub;

    public function test_the_feeds_owner_is_found_by_the_hash_of_their_id(): void
    {
        $connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $connection->statement('CREATE TABLE zp_user (id INTEGER PRIMARY KEY, username TEXT)');
        $connection->table('zp_user')->insert([['id' => 1, 'username' => 'ada'], ['id' => 12, 'username' => 'bo']]);
        $config = $this->make(Environment::class);
        $config->sessionPassword = 'test-session-password';
        $users = $this->make(Users::class, ['connection' => $connection, 'config' => $config]);

        $this->assertSame('bo', $users->getUserBySha(sha1('12test-session-password'))['username']);
        $this->assertFalse($users->getUserBySha(sha1('99test-session-password')));
        $this->assertFalse($users->getUserBySha(sha1('12another-password')));
        $this->assertFalse($users->getUserBySha(''));
    }
}

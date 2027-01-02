<?php

namespace Unit\app\Domain\Users\Repositories;

use Codeception\Test\Feature\Stub;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\Log;
use Leantime\Domain\Auth\Repositories\Auth as AuthRepository;
use Leantime\Domain\Auth\Services\AuthUser;
use Leantime\Domain\Users\Repositories\Users;
use Unit\TestCase;

/**
 * Finding a user by email address gives the same answer whichever way the database compares accents.
 */
final class UserByEmailTest extends TestCase
{
    use Stub;

    /**
     * @param  list<array{id: int, username: string, status: string}>  $rows
     */
    private function users(array $rows): Users
    {
        // Compares like MySQL's default collation: without accents, capitals and trailing spaces.
        $plain = fn (string $text): string => strtr(mb_strtolower(rtrim($text)), ['á' => 'a', 'é' => 'e']);
        $pdo = new \PDO('sqlite::memory:');
        $pdo->sqliteCreateCollation('LOOSE', fn (string $a, string $b): int => $plain($a) <=> $plain($b));
        $connection = new SQLiteConnection($pdo);
        $connection->statement('CREATE TABLE zp_user (id INTEGER PRIMARY KEY, username TEXT COLLATE LOOSE, status TEXT)');
        $connection->table('zp_user')->insert($rows);

        return $this->make(Users::class, ['connection' => $connection]);
    }

    public function test_capitals_and_spaces_around_the_address_do_not_matter(): void
    {
        $users = $this->users([['id' => 4, 'username' => 'Jane@example.com', 'status' => 'a']]);

        foreach (['Jane@example.com', 'jane@example.com', 'JANE@EXAMPLE.COM', 'jane@example.com '] as $address) {
            $this->assertSame(4, $users->getUserByEmail($address)['id'] ?? null, $address);
        }
    }

    public function test_accents_are_part_of_the_address(): void
    {
        $users = $this->users([
            ['id' => 4, 'username' => 'rene@example.com', 'status' => 'a'],
            ['id' => 5, 'username' => 'andré@example.com', 'status' => 'i'],
        ]);

        foreach (['', 'a', 'i'] as $status) {
            foreach (['rené@example.com', 'andre@example.com', 'ren@example.com', ''] as $address) {
                $this->assertFalse($users->getUserByEmail($address, $status), $address);
            }
        }

        $this->assertSame(5, $users->getUserByEmail('André@example.com', 'i')['id']);
        $this->assertFalse($users->getUserByEmail('andré@example.com'), 'only active users by default');
    }

    public function test_andre_and_andre_with_an_accent_are_two_people(): void
    {
        $users = $this->users([
            ['id' => 4, 'username' => 'andre@example.com', 'status' => 'a'],
            ['id' => 5, 'username' => 'andré@example.com', 'status' => 'a'],
        ]);

        $this->assertSame(4, $users->getUserByEmail('andre@example.com')['id']);
        $this->assertSame(5, $users->getUserByEmail('andré@example.com')['id']);
    }

    public function test_an_address_the_database_already_has_adds_no_account(): void
    {
        $users = $this->users([['id' => 4, 'username' => 'andré@example.com', 'status' => '']]);
        $connection = (new \ReflectionProperty(Users::class, 'connection'))->getValue($users);
        foreach (['firstname', 'lastname', 'phone', 'role', 'notifications', 'clientId', 'password', 'source', 'pwReset',
            'createdOn', 'jobTitle', 'jobLevel', 'department', 'weekly_hours', 'employment_type', 'modified'] as $column) {
            $connection->statement('ALTER TABLE zp_user ADD COLUMN '.$column.' TEXT');
        }
        $connection->statement('CREATE UNIQUE INDEX username ON zp_user (username)');
        $new = ['role' => 20, 'password' => '', 'status' => 'a', 'source' => 'oidc'];
        Log::spy();

        // How Google, Microsoft and SAML sign-ins find or add an account.
        config()->set('auth.create_user', true);
        $signIn = $this->make(AuthUser::class, [
            'userRepo' => $users,
            'authRepo' => $this->make(AuthRepository::class, ['userRepo' => $users]),
        ]);
        $this->assertFalse($signIn->getOrCreateUser(['email' => 'andre@example.com', 'firstname' => 'A', 'lastname' => ''], 'google'));

        $this->assertFalse($users->addUser(['user' => 'andre@example.com'] + $new));
        $this->assertSame(1, $connection->table('zp_user')->count());
        Log::shouldHaveReceived('error')->twice()->withArgs(fn (string $message, array $context): bool => ! str_contains($message.json_encode($context), 'example.com'));

        $this->assertSame('5', $users->addUser(['user' => 'jane@example.com'] + $new));
    }
}

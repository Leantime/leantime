<?php

declare(strict_types=1);

namespace Unit\app\Domain\Users\Repositories;

use Illuminate\Database\SQLiteConnection;
use Leantime\Core\Db\DatabaseHelper;
use Leantime\Domain\Auth\Repositories\Auth as AuthRepository;
use Leantime\Domain\Projects\Repositories\Projects as ProjectRepository;
use Leantime\Domain\Users\Repositories\Users as UsersRepository;
use Unit\TestCase;

/**
 * Active users are stored with status 'a' or 'A' (onboarding and the user:add command save 'A').
 * MySQL compares the two case-insensitively, PostgreSQL does not, so a filter on 'a' alone left
 * every 'A' user out there: the active-user count was 0 and the marketplace switched paid plugins off.
 *
 * Runs against an in-memory SQLite database. Its = compares case-sensitively like PostgreSQL; its
 * LIKE ignores case unless case_sensitive_like is on, so setUp() turns that on.
 */
final class ActiveUserStatusTest extends TestCase
{
    private SQLiteConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $this->connection->statement('PRAGMA case_sensitive_like = ON');
        $this->connection->statement('CREATE TABLE zp_user (
            id INTEGER PRIMARY KEY, username TEXT, firstname TEXT, lastname TEXT, role TEXT,
            profileId TEXT, status TEXT, source TEXT, twoFAEnabled INTEGER, clientId INTEGER,
            jobTitle TEXT, jobLevel TEXT, department TEXT, modified TEXT,
            pwReset TEXT, pwResetExpiration TEXT, notifications INTEGER
        )');
        $this->connection->statement('CREATE TABLE zp_relationuserproject (userId INTEGER, projectId INTEGER, projectRole TEXT)');
        $this->connection->statement('CREATE TABLE zp_clients (id INTEGER PRIMARY KEY, name TEXT)');

        $this->connection->table('zp_user')->insert([
            $this->user(1, 'A'),            // the installer's admin after onboarding
            $this->user(2, 'a'),
            $this->user(3, 'i'),            // invited
            $this->user(4, ''),             // deactivated
            $this->user(5, 'a', 'api'),     // API key
        ]);
    }

    public function test_the_active_user_count_includes_users_stored_with_a_capital_a(): void
    {
        // The call the licence check makes: Users service getNumberOfUsers(activeOnly: true, includeApi: false).
        $this->assertSame(2, (int) $this->usersRepository()->getNumberOfUsers(true, true));
    }

    public function test_the_active_user_list_includes_users_stored_with_a_capital_a(): void
    {
        $ids = array_column($this->usersRepository()->getAll(true), 'id');
        sort($ids);

        $this->assertSame([1, 2], array_map(intval(...), $ids));
    }

    public function test_a_password_reset_link_works_for_a_user_stored_with_a_capital_a(): void
    {
        $this->connection->table('zp_user')->where('id', 1)->update([
            'pwReset' => 'reset-hash',
            'pwResetExpiration' => now()->addHour()->format('Y-m-d H:i:s'),
        ]);

        $auth = (new \ReflectionClass(AuthRepository::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(AuthRepository::class, 'db'))->setValue($auth, $this->connection);

        $this->assertTrue($auth->validateResetLink('reset-hash'));
    }

    public function test_a_project_open_to_everyone_offers_users_stored_with_a_capital_a(): void
    {
        $this->assertSame([1, 2], $this->usersWithAccess(['id' => 7, 'psettings' => 'all', 'clientId' => 0]));
    }

    public function test_a_project_open_to_its_client_offers_that_clients_users_stored_with_a_capital_a(): void
    {
        $this->connection->table('zp_user')->where('id', 2)->update(['clientId' => 9]);

        $this->assertSame([1], $this->usersWithAccess(['id' => 7, 'psettings' => 'clients', 'clientId' => 0]));
    }

    /**
     * @param  array<string, mixed>  $project
     * @return array<int, int>
     */
    private function usersWithAccess(array $project): array
    {
        $repo = (new \ReflectionClass(ProjectsWithProject::class))->newInstanceWithoutConstructor();
        $repo->project = $project;
        (new \ReflectionProperty(ProjectRepository::class, 'connection'))->setValue($repo, $this->connection);

        $ids = array_map(intval(...), array_column($repo->getUsersWithAccessToProject($project['id']), 'id'));
        sort($ids);

        return $ids;
    }

    private function usersRepository(): UsersRepository
    {
        $repo = (new \ReflectionClass(UsersRepository::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(UsersRepository::class, 'connection'))->setValue($repo, $this->connection);
        (new \ReflectionProperty(UsersRepository::class, 'dbHelper'))->setValue($repo, new DatabaseHelper($this->connection));

        return $repo;
    }

    /**
     * @return array<string, mixed>
     */
    private function user(int $id, string $status, ?string $source = null): array
    {
        return [
            'id' => $id, 'username' => "user$id@example.com", 'firstname' => "User $id", 'lastname' => '',
            'role' => '20', 'profileId' => '', 'status' => $status, 'source' => $source, 'twoFAEnabled' => 0,
            'clientId' => 0, 'jobTitle' => '', 'jobLevel' => '', 'department' => '', 'modified' => null,
            'pwReset' => null, 'pwResetExpiration' => null, 'notifications' => 1,
        ];
    }
}

/**
 * The Projects repository with getProject() answering from a fixed row, so the test needs no zp_projects table.
 */
class ProjectsWithProject extends ProjectRepository
{
    /** @var array<string, mixed> */
    public array $project = [];

    public function getProject($id): array|bool
    {
        return $this->project;
    }
}

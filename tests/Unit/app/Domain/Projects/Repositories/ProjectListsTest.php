<?php

namespace Unit\app\Domain\Projects\Repositories;

use Illuminate\Database\SQLiteConnection;
use Leantime\Core\Db\DatabaseHelper;
use Leantime\Domain\Projects\Repositories\Projects;
use Unit\TestCase;

/**
 * Who gets which projects in the project menu and the pages that list projects, and that reading them
 * doesn't pass through every member of every project. Runs on SQLite.
 */
final class ProjectListsTest extends TestCase
{
    private const MEMBER = 7;

    private const OWNER = 1;

    private const NOBODY = 8;

    private SQLiteConnection $connection;

    private Projects $repository;

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $pdo = $this->connection->getPdo();
        $pdo->exec('CREATE TABLE zp_projects (id INTEGER PRIMARY KEY, name TEXT, details TEXT, "clientId" INTEGER, state INTEGER, "hourBudget" TEXT, "dollarBudget" INTEGER, type TEXT, parent INTEGER, modified TEXT, start TEXT, "end" TEXT, psettings TEXT, active INTEGER)');
        $pdo->exec('CREATE TABLE zp_relationuserproject (id INTEGER PRIMARY KEY, "userId" INTEGER, "projectId" INTEGER)');
        $pdo->exec('CREATE TABLE zp_user (id INTEGER PRIMARY KEY, role TEXT, "clientId" INTEGER)');
        $pdo->exec('CREATE TABLE zp_clients (id INTEGER PRIMARY KEY, name TEXT)');
        $pdo->exec('CREATE TABLE zp_reactions (id INTEGER PRIMARY KEY, "userId" INTEGER, "moduleId" INTEGER, module TEXT, reaction TEXT)');

        $this->connection->table('zp_user')->insert([
            ['id' => self::MEMBER, 'role' => '20', 'clientId' => 3],
            ['id' => self::OWNER, 'role' => '50', 'clientId' => 9],
            ['id' => self::NOBODY, 'role' => '20', 'clientId' => 9],
        ]);
        $this->connection->table('zp_clients')->insert([['id' => 3, 'name' => 'Bakery'], ['id' => 9, 'name' => 'Studio']]);
        foreach ([
            [1, 'Assigned twice', 3, 0, 'restricted', null],
            [2, 'Open to all', 9, null, 'all', 1],
            [3, 'Open to the client', 3, 0, 'clients', null],
            [4, 'Of others', 9, 0, 'restricted', null],
            [5, 'Closed', 3, -1, 'restricted', null],
            [6, 'Removed', 3, 0, 'all', -1],
        ] as [$id, $name, $client, $state, $settings, $active]) {
            $this->connection->table('zp_projects')->insert(['id' => $id, 'name' => $name, 'clientId' => $client, 'state' => $state, 'psettings' => $settings, 'active' => $active, 'type' => 'project']);
            foreach (range(100, 120) as $colleague) {
                $this->connection->table('zp_relationuserproject')->insert(['userId' => $colleague, 'projectId' => $id]);
            }
        }
        foreach ([1, 1, 5] as $project) {
            $this->connection->table('zp_relationuserproject')->insert(['userId' => self::MEMBER, 'projectId' => $project]);
        }
        $this->connection->table('zp_reactions')->insert([
            ['userId' => self::MEMBER, 'moduleId' => 1, 'module' => 'project', 'reaction' => 'favorite'],
            ['userId' => 100, 'moduleId' => 3, 'module' => 'project', 'reaction' => 'favorite'],
        ]);

        $this->repository = (new \ReflectionClass(Projects::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Projects::class, 'connection'))->setValue($this->repository, $this->connection);
        (new \ReflectionProperty(Projects::class, 'dbHelper'))->setValue($this->repository, new DatabaseHelper($this->connection));
    }

    /**
     * @param  array<int, array<string, mixed>>  $projects
     * @return int[]
     */
    private function ids(array $projects): array
    {
        return array_map(fn (array $project): int => (int) $project['id'], $projects);
    }

    public function test_a_member_gets_their_own_shared_and_open_projects_once(): void
    {
        $this->assertSame([1], $this->ids($this->repository->getUserProjects(self::MEMBER, 'open')));
        $this->assertSame([1, 5], $this->ids($this->repository->getUserProjects(self::MEMBER)));
        $this->assertSame([1, 3], $this->ids($this->repository->getUserProjects(self::MEMBER, 'open', null, 'clients')));
        $this->assertSame([1, 3, 2], $this->ids($this->repository->getUserProjects(self::MEMBER, 'open', null, 'all')));
        $this->assertSame([1, 3, 2], $this->ids($this->repository->getProjectsUserHasAccessTo(self::MEMBER, 'open', 3)));
        $this->assertSame([1, 2], $this->ids($this->repository->getProjectsUserHasAccessTo(self::MEMBER, 'open', 9)), 'shared with another client');
    }

    public function test_an_owner_gets_every_project_and_someone_without_projects_only_open_ones(): void
    {
        $this->assertSame([], $this->repository->getUserProjects(self::OWNER));
        $this->assertSame([1, 5, 3, 4, 2], $this->ids($this->repository->getUserProjects(self::OWNER, 'all', null, 'all')));
        $this->assertSame([1, 5, 3, 4, 2], $this->ids($this->repository->getProjectsUserHasAccessTo(self::OWNER)));

        $this->assertSame([2], $this->ids($this->repository->getUserProjects(self::NOBODY, 'all', null, 'all')));
        $this->assertSame([2], $this->ids($this->repository->getProjectsUserHasAccessTo(self::NOBODY, 'all', 9)));
    }

    public function test_a_favorite_is_the_persons_own(): void
    {
        $favorites = array_column($this->repository->getProjectsUserHasAccessTo(self::MEMBER, 'open', 3), 'isFavorite', 'id');

        $this->assertEquals([1 => 1, 3 => 0, 2 => 0], $favorites);
    }

    public function test_a_list_joins_only_the_persons_own_memberships(): void
    {
        $this->connection->enableQueryLog();
        $this->repository->getUserProjects(self::MEMBER, 'open', null, 'all');
        $this->repository->getProjectsUserHasAccessTo(self::MEMBER, 'open', 3);

        $queries = $this->connection->getQueryLog();
        $this->assertCount(2, $queries);
        foreach ($queries as $query) {
            $this->assertStringContainsString('"relation" on "project"."id" = "relation"."projectId" and "relation"."userId" = ?', $query['query'], 'otherwise a project is read once per member');
        }
    }
}

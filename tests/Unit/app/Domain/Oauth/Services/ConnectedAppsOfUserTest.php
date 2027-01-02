<?php

namespace Unit\app\Domain\Oauth\Services;

use Codeception\Test\Feature\Stub;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\SQLiteConnection;
use Leantime\Core\Auth\OAuth\OAuthTokenStore;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Auth\RoleCeiling;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Domain\Oauth\Services\ConnectedApps;
use Leantime\Domain\Users\Permissions\UsersPermissions;
use Leantime\Domain\Users\Repositories\Users as UserRepository;
use Unit\TestCase;

/**
 * Whoever may edit users sees and disconnects the apps connected to an account at or below their
 * own role. The admin is user 1, Sam (editor) user 2, Ana (editor) user 3, the owner user 4.
 */
final class ConnectedAppsOfUserTest extends TestCase
{
    use Stub;

    private const CLAUDE = '0198f0a0-0000-7000-8000-000000000001';

    private const CHATGPT = '0198f0a0-0000-7000-8000-000000000002';

    private SQLiteConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        session(['userdata' => ['id' => 1, 'role' => 'admin']]);

        $this->connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        foreach ([
            'CREATE TABLE zp_oauth_clients (id TEXT, name TEXT, redirect_uris TEXT, revoked INTEGER)',
            'CREATE TABLE zp_oauth_auth_codes (id TEXT, user_id INTEGER, client_id TEXT, revoked INTEGER)',
            'CREATE TABLE zp_oauth_access_tokens (id TEXT, user_id INTEGER, client_id TEXT, revoked INTEGER, created_at TEXT, expires_at TEXT)',
            'CREATE TABLE zp_oauth_refresh_tokens (id TEXT, access_token_id TEXT, revoked INTEGER, expires_at TEXT)',
        ] as $table) {
            $this->connection->statement($table);
        }

        foreach ([self::CLAUDE => 'Claude', self::CHATGPT => 'ChatGPT'] as $id => $name) {
            $this->connection->table('zp_oauth_clients')->insert(['id' => $id, 'name' => $name, 'redirect_uris' => '["https://example.com/callback"]', 'revoked' => 0]);
        }
        $this->connects(2, self::CLAUDE);
        $this->connects(2, self::CHATGPT);
        $this->connects(3, self::CLAUDE);
        $this->connects(4, self::CLAUDE);
    }

    private function connects(int $userId, string $clientId): void
    {
        $token = $userId.'-'.$clientId;
        $this->connection->table('zp_oauth_access_tokens')->insert(['id' => $token, 'user_id' => $userId, 'client_id' => $clientId, 'revoked' => 0, 'created_at' => '2026-12-01 10:00:00', 'expires_at' => '2099-01-01 00:00:00']);
        $this->connection->table('zp_oauth_refresh_tokens')->insert(['id' => 'r'.$token, 'access_token_id' => $token, 'revoked' => 0, 'expires_at' => '2099-01-01 00:00:00']);
    }

    private function service(bool $mayEditUsers = true): ConnectedApps
    {
        $roles = [1 => '40', 2 => '20', 3 => '20', 4 => '50'];
        $service = new ConnectedApps(
            new OAuthTokenStore($this->make(DatabaseManager::class, ['connection' => fn (): SQLiteConnection => $this->connection])),
            $this->make(UserRepository::class, ['getUser' => fn ($id): array|false => isset($roles[$id]) ? ['id' => $id, 'role' => $roles[$id]] : false]),
            new RoleCeiling,
        );
        $service->setPermissionService($this->make(PermissionService::class, [
            'currentUserCan' => fn (string $permission): bool => $mayEditUsers && $permission === UsersPermissions::EDIT,
        ]));

        return $service;
    }

    public function test_an_admin_sees_the_apps_of_the_person_and_only_those(): void
    {
        $this->assertTrue($this->service()->canManageAppsOfUser(2));
        $this->assertSame(['ChatGPT', 'Claude'], array_column($this->service()->getConnectedAppsOfUser(2), 'name'));
        $this->assertSame(['Claude'], array_column($this->service()->getConnectedAppsOfUser(3), 'name'));
    }

    public function test_disconnecting_ends_that_app_for_that_person_only(): void
    {
        $service = $this->service();

        $this->assertTrue($service->disconnectAppOfUser(2, self::CLAUDE));

        $this->assertSame(['ChatGPT'], array_column($service->getConnectedAppsOfUser(2), 'name'));
        $this->assertSame(['Claude'], array_column($service->getConnectedAppsOfUser(3), 'name'), 'the same app stays connected for someone else');
        $this->assertSame(1, (int) $this->connection->table('zp_oauth_refresh_tokens')->where('id', 'r2-'.self::CLAUDE)->value('revoked'), 'it can\'t renew its access');
        $this->assertFalse($service->disconnectAppOfUser(2, ' '));
        $this->assertFalse($service->disconnectAppOfUser(3, self::CHATGPT), 'an app this person never connected');
    }

    /**
     * @return array<string, array{0: bool, 1: int}>
     */
    public static function refused(): array
    {
        return [
            'without the right to edit users' => [false, 2],
            'an account with a higher role' => [true, 4],
            'an account that does not exist' => [true, 99],
        ];
    }

    /**
     * @dataProvider refused
     */
    public function test_nothing_is_shown_or_disconnected(bool $mayEditUsers, int $userId): void
    {
        $service = $this->service($mayEditUsers);
        $this->assertFalse($service->canManageAppsOfUser($userId), 'the edit user page leaves the box out');

        foreach ([fn (): array => $service->getConnectedAppsOfUser($userId), fn (): bool => $service->disconnectAppOfUser($userId, self::CLAUDE)] as $call) {
            try {
                $call();
                $this->fail('refused');
            } catch (AuthorizationException) {
                $this->assertSame(0, $this->connection->table('zp_oauth_access_tokens')->where('revoked', 1)->count());
            }
        }
    }

    public function test_both_methods_ask_for_the_right_to_edit_users(): void
    {
        foreach (['getConnectedAppsOfUser', 'disconnectAppOfUser'] as $method) {
            $attributes = (new \ReflectionMethod(ConnectedApps::class, $method))->getAttributes(RequiresPermission::class);
            $this->assertSame(UsersPermissions::EDIT, $attributes[0]->getArguments()[0], $method);
        }
    }
}

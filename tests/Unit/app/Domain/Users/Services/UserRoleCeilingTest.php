<?php

namespace Unit\app\Domain\Users\Services;

use Illuminate\Support\Facades\RateLimiter;
use Leantime\Core\Auth\Permissions\DefaultRolePermissions;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Core\Language as LanguageCore;
use Leantime\Core\Support\Avatarcreator;
use Leantime\Core\UI\Theme as ThemeCore;
use Leantime\Domain\Auth\Services\Auth as AuthService;
use Leantime\Domain\Clients\Permissions\ClientsPermissions;
use Leantime\Domain\Clients\Repositories\Clients as ClientRepository;
use Leantime\Domain\Files\Services\Files;
use Leantime\Domain\Projects\Repositories\Projects as ProjectRepository;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Setting\Services\Setting as SettingService;
use Leantime\Domain\Users\Permissions\UsersPermissions;
use Leantime\Domain\Users\Repositories\Users as UserRepository;
use Leantime\Domain\Users\Services\Users as UserService;
use Unit\TestCase;

/**
 * Role ceiling on account management: holding users.create / users.edit lets a caller manage
 * accounts, but never hand out (or take over) a role above their own.
 */
final class UserRoleCeilingTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private const CALLER_ID = 6161;

    protected function setUp(): void
    {
        parent::setUp();
        RateLimiter::clear('invites:'.BASE_URL.':user:'.self::CALLER_ID);
        RateLimiter::clear('invites:'.BASE_URL.':tenant');
    }

    private function actAs(string $role, ?int $clientId = null): void
    {
        session(['userdata' => ['id' => self::CALLER_ID, 'role' => $role, 'clientId' => $clientId, 'name' => 'Caller', 'mail' => 'caller@example.com']]);
    }

    /**
     * A real Users service over a stubbed repository; the invitation email is stubbed out.
     *
     * @param  array<string, mixed>  $repoMethods
     * @param  array<int, string>|null  $grantedKeys  Exact capability grants, like a custom role; null = the role's built-in defaults.
     */
    private function makeService(array $repoMethods, ?array $grantedKeys = null): UserService
    {
        $service = $this->construct(UserService::class, [
            $this->make(UserRepository::class, $repoMethods),
            $this->make(LanguageCore::class),
            $this->make(ProjectRepository::class, ['deleteAllProjectRelations' => fn (): bool => true]),
            $this->make(ClientRepository::class),
            $this->make(AuthService::class),
            $this->make(Files::class),
            $this->make(Avatarcreator::class),
            $this->make(SettingService::class),
            $this->make(ThemeCore::class),
            $this->make(ProjectService::class),
        ], [
            'sendUserInvite' => fn (): bool => true,
        ]);

        // Capability checks answer from the caller's built-in defaults (clients.view is admin+, so a
        // manager stays in their own client); authorization itself is allowed so the ceiling is what's tested.
        $service->setPermissionService($this->make(PermissionService::class, [
            'currentUserCan' => fn (string $permissionKey): bool => in_array(
                $permissionKey,
                $grantedKeys ?? DefaultRolePermissions::grantsFor(
                    (string) session('userdata.role'),
                    [...(new UsersPermissions)->permissions(), ...(new ClientsPermissions)->permissions()]
                ),
                true
            ),
            'authorize' => fn (): null => null,
        ]));

        return $service;
    }

    public function test_manager_cannot_invite_an_owner(): void
    {
        $this->actAs('manager');
        $service = $this->makeService([
            'addUser' => function (): void {
                $this->fail('no account may be created');
            },
        ]);

        $this->expectException(AuthorizationException::class);

        $service->createUserInvite(['user' => 'boss@example.com', 'role' => 50]);
    }

    public function test_manager_cannot_add_an_owner(): void
    {
        $this->actAs('manager');
        $service = $this->makeService([
            'addUser' => function (): void {
                $this->fail('no account may be created');
            },
        ]);

        $this->expectException(AuthorizationException::class);

        $service->addUser(['username' => 'boss@example.com', 'role' => 50, 'password' => 'Known!Pass1', 'status' => 'a']);
    }

    public function test_manager_add_user_is_turned_into_an_invite_in_their_own_client(): void
    {
        $this->actAs('manager', clientId: 3);
        $stored = null;
        $service = $this->makeService([
            'addUser' => function (array $values) use (&$stored): string {
                $stored = $values;

                return '501';
            },
        ]);

        $result = $service->addUser([
            'username' => 'dev@example.com',
            'role' => 20,
            'password' => 'Known!Pass1',
            'status' => 'a',
            'clientId' => 99,
        ]);

        $this->assertSame(501, $result);
        $this->assertSame('i', $stored['status'], 'a manager cannot create an active account');
        $this->assertNotSame('Known!Pass1', $stored['password'], 'a manager cannot choose the password');
        $this->assertNotEmpty($stored['pwReset']);
        $this->assertSame(3, $stored['clientId'], 'a manager can only create users in their own client');
    }

    public function test_the_invite_client_follows_clients_view_not_the_role_rank(): void
    {
        $storedClientIds = [];
        $repoMethods = [
            'addUser' => function (array $values) use (&$storedClientIds): string {
                $storedClientIds[] = $values['clientId'];

                return '502';
            },
        ];
        $invite = ['user' => 'dev@example.com', 'role' => 20, 'status' => 'a', 'clientId' => 99];

        // A manager-ranked role that was given clients.view may invite into another client...
        $this->actAs('manager', clientId: 3);
        $this->makeService($repoMethods, grantedKeys: [ClientsPermissions::VIEW])->createUserInvite($invite);

        // ...and an admin-ranked role without it stays in its own client.
        $this->actAs('admin', clientId: 3);
        $this->makeService($repoMethods, grantedKeys: [])->createUserInvite($invite);

        $this->assertSame([99, 3], $storedClientIds);
    }

    public function test_admin_add_user_keeps_direct_creation(): void
    {
        $this->actAs('admin');
        $stored = null;
        $service = $this->makeService([
            'addUser' => function (array $values) use (&$stored): string {
                $stored = $values;

                return '77';
            },
        ]);

        $this->assertSame(77, $service->addUser(['username' => 'a@example.com', 'role' => 40, 'password' => 'Known!Pass1', 'status' => 'a']));
        $this->assertSame('a', $stored['status']);
    }

    public function test_admin_add_user_without_password_creates_an_invite(): void
    {
        $this->actAs('admin');
        $stored = null;
        $service = $this->makeService([
            'addUser' => function (array $values) use (&$stored): string {
                $stored = $values;

                return '78';
            },
        ]);

        $this->assertSame(78, $service->addUser(['username' => 'nopw@example.com', 'role' => 20]));
        $this->assertSame('i', $stored['status'], 'a user without a password is invited, not activated');
        $this->assertNotEmpty($stored['password'], 'a random temporary password is generated');
        $this->assertNotEmpty($stored['pwReset']);
    }

    public function test_add_user_without_username_is_a_validation_error(): void
    {
        $this->actAs('admin');
        $service = $this->makeService([
            'addUser' => function (): void {
                $this->fail('no account may be created without a username');
            },
        ]);

        $this->expectException(ValidationException::class);

        $service->addUser(['role' => 20, 'password' => 'Known!Pass1']);
    }

    public function test_invite_new_user_reports_a_role_above_the_inviter(): void
    {
        $this->actAs('manager');
        $service = $this->makeService([
            'usernameExist' => fn (): bool => false,
            'addUser' => function (): void {
                $this->fail('no account may be created');
            },
        ]);

        $this->assertSame('role_not_allowed', $service->inviteNewUser(['user' => 'boss@example.com', 'role' => '50'], null, true));
    }

    /**
     * inviteUser() is what the invite screen and the MCP tool call: the own-client rule and client
     * come from the session, never from the input, and a role can be given by name.
     */
    public function test_invite_user_takes_role_names_and_the_client_from_the_session(): void
    {
        $stored = [];
        $this->actAs('manager', clientId: 3);
        $service = $this->makeService([
            'usernameExist' => fn (): bool => false,
            'addUser' => function (array $values) use (&$stored): string {
                $stored[] = [$values['role'], $values['clientId']];

                return '503';
            },
        ]);

        $this->assertSame('success', $service->inviteUser(['user' => 'dev@example.com', 'role' => 'Editor', 'client' => 99]));
        $this->assertSame([[20, 3]], $stored, 'role name mapped to its key; a manager invites into their own client');

        $this->assertSame('role_not_allowed', $service->inviteUser(['user' => 'boss@example.com', 'role' => 'owner']));
        $this->assertSame('role_not_allowed', $service->inviteUser(['user' => 'who@example.com', 'role' => 'wizard']));
        $this->assertCount(1, $stored);
    }

    public function test_invite_user_checks_the_projects_before_anyone_is_created(): void
    {
        $this->actAs('admin', clientId: 3);
        $created = 0;
        $repoMethods = [
            'usernameExist' => fn (): bool => false,
            'addUser' => function () use (&$created): string {
                $created++;

                return '504';
            },
        ];

        // A project that doesn't exist (or can't be seen), 0, junk, or a fraction of a real id: nobody is invited.
        foreach ([[999], [0], ['abc'], [12.9], ['12.9'], ['12e0']] as $projects) {
            $service = $this->makeService($repoMethods);
            $this->setProjects($service, fn (int $id): array|bool => $id === 12 ? ['id' => 12] : false);
            $this->assertSame('invite_project_not_found', $service->inviteUser(['user' => 'sam@example.com', 'role' => 'editor', 'projects' => $projects]));
        }
        $this->assertSame(0, $created);

        // The screen's "no project" choice is still fine.
        $service = $this->makeService($repoMethods);
        $this->setProjects($service, fn (): bool => false);
        $this->assertSame('success', $service->inviteUser(['user' => 'sam@example.com', 'role' => 'editor', 'projects' => ['0']]));
    }

    public function test_assigning_projects_on_invite_needs_projects_edit(): void
    {
        $this->actAs('manager', clientId: 3);
        $service = $this->makeService([
            'usernameExist' => fn (): bool => false,
            'addUser' => fn (): never => $this->fail('no account may be created'),
        ], grantedKeys: [UsersPermissions::CREATE]);
        $service->setPermissionService($this->make(PermissionService::class, [
            'currentUserCan' => fn (string $key): bool => $key === UsersPermissions::CREATE,
            'authorize' => function (string $key): void {
                if ($key !== UsersPermissions::CREATE) {
                    throw new AuthorizationException;
                }
            },
        ]));
        $this->setProjects($service, fn (int $id): array => ['id' => $id]);

        $this->expectException(AuthorizationException::class);
        $service->inviteUser(['user' => 'sam@example.com', 'role' => 'editor', 'projects' => [12]]);
    }

    private function setProjects(UserService $service, \Closure $getProject): void
    {
        (new \ReflectionProperty(UserService::class, 'projectService'))->setValue($service, $this->make(ProjectService::class, [
            'getProject' => $getProject,
            'editUserProjectRelations' => fn (): bool => true,
            'deleteAllUserProjectRelations' => fn (): bool => true,
        ]));
    }

    public function test_admin_cannot_edit_an_owner_account(): void
    {
        $this->actAs('admin');
        $service = $this->makeService([
            'getUser' => fn (): array => ['id' => 1, 'role' => 50],
            'editUser' => function (): void {
                $this->fail('an owner account must not be modified by an admin');
            },
        ]);

        $this->expectException(AuthorizationException::class);

        $service->editUser(['user' => 'owner@example.com', 'password' => 'new', 'role' => 50], 1);
    }

    public function test_admin_cannot_promote_to_owner(): void
    {
        $this->actAs('admin');
        $service = $this->makeService([
            'getUser' => fn (): array => ['id' => self::CALLER_ID, 'role' => 40],
            'editUser' => function (): void {
                $this->fail('the promotion must not be stored');
            },
            'patchUser' => function (): void {
                $this->fail('the promotion must not be stored');
            },
        ]);

        try {
            $service->editUser(['role' => 50], self::CALLER_ID);
            $this->fail('editUser must reject the promotion');
        } catch (AuthorizationException) {
        }

        $this->expectException(AuthorizationException::class);
        $service->patchUser(self::CALLER_ID, ['role' => '50']);
    }

    public function test_admin_can_still_edit_users_at_or_below_their_role(): void
    {
        $this->actAs('admin');
        $edited = false;
        $service = $this->makeService([
            'getUser' => fn (): array => ['id' => 12, 'role' => 20],
            'editUser' => function () use (&$edited): bool {
                $edited = true;

                return true;
            },
        ]);

        $this->assertTrue($service->editUser(['firstname' => 'Ann', 'role' => 40], 12));
        $this->assertTrue($edited);
    }

    public function test_invites_require_users_create_even_when_called_from_another_service(): void
    {
        $this->actAs('editor');
        $service = $this->makeService([
            'addUser' => function (): void {
                $this->fail('no account may be created without users.create');
            },
        ]);
        $service->setPermissionService($this->make(PermissionService::class, [
            'currentUserCan' => fn (): bool => false,
            'authorize' => function (): never {
                throw new AuthorizationException;
            },
        ]));

        $this->expectException(AuthorizationException::class);

        $service->createUserInviteWithStatus(['user' => 'peer@example.com', 'role' => '20']);
    }

    /**
     * A staged LDAP row in the exact shape Ldap::getSingleUser() returns.
     *
     * @return array<string, mixed>
     */
    private function ldapRow(string $email, int $role): array
    {
        return [
            'user' => $email,
            'firstname' => 'First',
            'lastname' => 'Last',
            'role' => $role,
            'phone' => '',
            'jobTitle' => '',
            'jobLevel' => '',
            'department' => '',
        ];
    }

    public function test_ldap_import_cannot_grant_a_role_above_the_caller(): void
    {
        $this->actAs('admin');
        app()->instance(\Leantime\Domain\Ldap\Services\Ldap::class, $this->make(\Leantime\Domain\Ldap\Services\Ldap::class, [
            'upsertUsers' => function (): void {
                $this->fail('nothing may be imported');
            },
        ]));
        $service = $this->makeService(['getUserByEmail' => fn (): bool => false]);

        $staged = [
            $this->ldapRow('boss@example.com', 50),
        ];

        $this->expectException(AuthorizationException::class);

        $service->importSelectedLdapUsers($staged, ['boss@example.com']);
    }

    public function test_ldap_import_cannot_update_an_account_above_the_caller(): void
    {
        $this->actAs('admin');
        app()->instance(\Leantime\Domain\Ldap\Services\Ldap::class, $this->make(\Leantime\Domain\Ldap\Services\Ldap::class, [
            'upsertUsers' => function (): void {
                $this->fail('the owner account must not be modified');
            },
        ]));
        $service = $this->makeService(['getUserByEmail' => fn (): array => ['id' => 1, 'role' => 50]]);

        $staged = [
            $this->ldapRow('owner@example.com', 5),
        ];

        $this->expectException(AuthorizationException::class);

        $service->importSelectedLdapUsers($staged, ['owner@example.com']);
    }

    public function test_ldap_import_cannot_update_a_deactivated_account_above_the_caller(): void
    {
        $this->actAs('admin');
        app()->instance(\Leantime\Domain\Ldap\Services\Ldap::class, $this->make(\Leantime\Domain\Ldap\Services\Ldap::class, [
            'upsertUsers' => function (): void {
                $this->fail('the deactivated owner account must not be modified');
            },
        ]));
        // Like the real repository: the default lookup only finds active accounts.
        $service = $this->makeService([
            'getUserByEmail' => fn (string $email, string $status = 'a'): bool|array => $status === 'a' ? false : ['id' => 1, 'role' => 50, 'status' => ''],
        ]);

        $this->expectException(AuthorizationException::class);

        $service->importSelectedLdapUsers([
            $this->ldapRow('owner@example.com', 5),
        ], ['owner@example.com']);
    }

    public function test_ldap_import_within_the_ceiling_is_passed_on(): void
    {
        $this->actAs('admin');
        $imported = null;
        app()->instance(\Leantime\Domain\Ldap\Services\Ldap::class, $this->make(\Leantime\Domain\Ldap\Services\Ldap::class, [
            'upsertUsers' => function (array $users) use (&$imported): array {
                $imported = $users;

                return [];
            },
        ]));
        $service = $this->makeService(['getUserByEmail' => fn (): array => ['id' => 8, 'role' => 20]]);

        $service->importSelectedLdapUsers([
            $this->ldapRow('dev@example.com', 40),
        ], ['dev@example.com']);

        $this->assertSame('dev@example.com', $imported[0]['user'] ?? null);
    }

    public function test_api_source_cannot_be_set_through_user_creation(): void
    {
        foreach (['manager', 'owner'] as $role) {
            $this->actAs($role);
            RateLimiter::clear('invites:'.BASE_URL.':user:'.self::CALLER_ID);
            $stored = [];
            $service = $this->makeService([
                'addUser' => function (array $values) use (&$stored): string {
                    $stored[] = $values['source'] ?? '';

                    return '9';
                },
            ]);

            $service->createUserInvite(['user' => 'svc@example.com', 'role' => 20, 'source' => 'api']);
            $service->addUser(['username' => 'svc2@example.com', 'role' => 20, 'password' => 'x', 'source' => 'API']);

            $this->assertSame(['', ''], $stored, $role.' must not create an api-source account');
        }
    }

    public function test_only_admins_may_set_a_non_api_source(): void
    {
        $this->actAs('admin');
        $stored = null;
        $service = $this->makeService([
            'addUser' => function (array $values) use (&$stored): string {
                $stored = $values['source'];

                return '9';
            },
        ]);
        $service->addUser(['username' => 'csv@example.com', 'role' => 20, 'password' => 'x', 'source' => 'csvImport']);
        $this->assertSame('csvImport', $stored);

        $this->actAs('manager');
        RateLimiter::clear('invites:'.BASE_URL.':user:'.self::CALLER_ID);
        $service->addUser(['username' => 'csv2@example.com', 'role' => 20, 'password' => 'x', 'source' => 'ldap']);
        $this->assertSame('', $stored);
    }

    public function test_ldap_import_includes_the_first_selected_user(): void
    {
        $this->actAs('admin');
        $imported = null;
        app()->instance(\Leantime\Domain\Ldap\Services\Ldap::class, $this->make(\Leantime\Domain\Ldap\Services\Ldap::class, [
            'upsertUsers' => function (array $users) use (&$imported): array {
                $imported = $users;

                return ['second@example.com'];
            },
        ]));
        $service = $this->makeService(['getUserByEmail' => fn (): bool => false]);

        $notImported = $service->importSelectedLdapUsers([
            $this->ldapRow('first@example.com', 20),
            $this->ldapRow('second@example.com', 20),
            $this->ldapRow('unselected@example.com', 20),
        ], ['first@example.com', 'second@example.com']);

        $this->assertSame(['first@example.com', 'second@example.com'], array_column($imported, 'user'));
        $this->assertSame(['second@example.com'], $notImported, 'the page names who was left out');
    }

    public function test_admin_cannot_delete_an_owner_but_owner_can(): void
    {
        $this->actAs('admin');
        $deleted = [];
        $repo = [
            'getUser' => fn (): array => ['id' => 1, 'role' => 50],
            'deleteUser' => function ($id) use (&$deleted): bool {
                $deleted[] = $id;

                return true;
            },
        ];
        $service = $this->makeService($repo);

        try {
            $service->deleteUser(1);
            $this->fail('an admin must not delete an owner account');
        } catch (AuthorizationException) {
        }
        $this->assertSame([], $deleted);

        $this->actAs('owner');
        $service = $this->makeService($repo);
        $this->assertTrue($service->deleteUser(1));
        $this->assertSame([1], $deleted);
    }
}

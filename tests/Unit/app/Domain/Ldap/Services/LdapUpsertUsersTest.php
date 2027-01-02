<?php

namespace Unit\app\Domain\Ldap\Services;

use Leantime\Domain\Ldap\Services\Ldap;
use Leantime\Domain\Users\Repositories\Users as UserRepository;
use Unit\TestCase;

/**
 * The LDAP import updates users that already exist, whatever their status.
 *
 * It only looked for active accounts, so a user an admin deactivated looked new: the import
 * inserted it again, hit the unique username and stopped with a database error.
 */
final class LdapUpsertUsersTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    public function test_a_deactivated_user_is_updated_and_not_inserted_again(): void
    {
        $writes = [];
        $deactivatedRow = ['id' => 7, 'username' => 'ada@example.com', 'status' => ''];

        app()->instance(UserRepository::class, $this->make(UserRepository::class, [
            'getUserByEmail' => fn (string $email, string $status = 'a'): false|array => $status === 'a' ? false : $deactivatedRow,
            'patchUser' => function (int $id, array $params) use (&$writes): bool {
                $writes[] = ['patchUser', $id, $params];

                return true;
            },
            'addUser' => function () use (&$writes): string {
                $writes[] = ['addUser'];

                return '99';
            },
        ]));

        $ldap = (new \ReflectionClass(Ldap::class))->newInstanceWithoutConstructor();

        $this->assertSame([], $ldap->upsertUsers([[
            'firstname' => 'Ada',
            'lastname' => 'Lovelace',
            'phone' => '',
            'user' => 'ada@example.com',
            'role' => 20,
            'jobTitle' => '',
            'jobLevel' => '',
            'department' => '',
        ]]));

        // patchUser only carries the name and role: the account stays deactivated.
        $this->assertSame([['patchUser', 7, ['firstname' => 'Ada', 'lastname' => 'Lovelace', 'role' => 20]]], $writes);
    }

    public function test_a_person_who_cannot_be_added_is_named_and_the_rest_are_imported(): void
    {
        $tried = [];
        app()->instance(UserRepository::class, $this->make(UserRepository::class, [
            'getUserByEmail' => fn (): false => false,
            'addUser' => function (array $values) use (&$tried): false|string {
                $tried[] = $values['user'];

                return $values['user'] === 'andre@example.com' ? false : '99';
            },
        ]));
        $ldap = (new \ReflectionClass(Ldap::class))->newInstanceWithoutConstructor();
        $person = ['firstname' => 'A', 'lastname' => 'B', 'phone' => '', 'role' => 20, 'jobTitle' => '', 'jobLevel' => '', 'department' => ''];

        $this->assertSame(['andre@example.com'], $ldap->upsertUsers([
            ['user' => 'andre@example.com'] + $person,
            ['user' => 'jane@example.com'] + $person,
        ]));
        $this->assertSame(['andre@example.com', 'jane@example.com'], $tried);
    }
}

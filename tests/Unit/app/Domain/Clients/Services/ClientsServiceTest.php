<?php

namespace Unit\app\Domain\Clients\Services;

use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Core\Exceptions\EntityExistsException;
use Leantime\Core\Exceptions\MissingParameterException;
use Leantime\Domain\Clients\Repositories\Clients as ClientRepository;
use Leantime\Domain\Clients\Services\Clients as ClientService;
use Leantime\Domain\Comments\Services\Comments as CommentService;
use Leantime\Domain\Files\Services\Files as FileService;
use Leantime\Domain\Projects\Repositories\Projects as ProjectRepository;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Users\Repositories\Users as UserRepository;
use Unit\TestCase;

/**
 * Unit tests for the Clients service helpers extracted during the
 * thin-controller refactor (createClient, updateClient, removeUser,
 * getClientPageData).
 */
final class ClientsServiceTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /**
     * Builds a real Clients service, allowing each dependency to be
     * overridden with a stub so we can observe the persistence calls.
     */
    private function makeService(
        ?ClientRepository $clientRepo = null,
        ?UserRepository $userRepo = null,
        ?ProjectRepository $projectRepo = null,
        ?CommentService $commentService = null,
        ?FileService $fileService = null,
        ?ProjectService $projectService = null,
    ): ClientService {
        $service = new ClientService(
            $projectRepo ?? $this->make(ProjectRepository::class),
            $clientRepo ?? $this->make(ClientRepository::class),
            $commentService ?? $this->make(CommentService::class),
            $fileService ?? $this->make(FileService::class),
            $userRepo ?? $this->make(UserRepository::class),
            $projectService ?? $this->make(ProjectService::class),
        );
        $service->setPermissionService($this->make(PermissionService::class, ['authorize' => fn (): null => null, 'currentUserCan' => fn (): bool => true]));

        return $service;
    }

    public function test_create_client_returns_new_id_for_valid_unique_client(): void
    {
        $repo = $this->make(ClientRepository::class, [
            'clientNameExists' => fn (): bool => false,
            'addClient' => fn (): string => '42',
        ]);

        $id = $this->makeService(clientRepo: $repo)->createClient(['name' => 'Acme']);

        $this->assertSame(42, $id);
    }

    public function test_create_client_throws_when_name_missing(): void
    {
        $addCalls = 0;
        $repo = $this->make(ClientRepository::class, [
            'clientNameExists' => fn (): bool => false,
            'addClient' => function () use (&$addCalls): int {
                $addCalls++;

                return 1;
            },
        ]);

        $this->expectException(MissingParameterException::class);

        try {
            $this->makeService(clientRepo: $repo)->createClient(['name' => '']);
        } finally {
            $this->assertSame(0, $addCalls, 'An invalid client must never reach the repository');
        }
    }

    public function test_create_client_throws_when_client_already_exists(): void
    {
        $addCalls = 0;
        $repo = $this->make(ClientRepository::class, [
            'clientNameExists' => fn (): bool => true,
            'addClient' => function () use (&$addCalls): int {
                $addCalls++;

                return 1;
            },
        ]);

        $this->expectException(EntityExistsException::class);

        try {
            $this->makeService(clientRepo: $repo)->createClient(['name' => 'Acme']);
        } finally {
            $this->assertSame(0, $addCalls, 'A duplicate client must never be persisted');
        }
    }

    public function test_update_client_throws_when_name_missing(): void
    {
        $editCalls = 0;
        $repo = $this->make(ClientRepository::class, [
            'editClient' => function () use (&$editCalls): bool {
                $editCalls++;

                return true;
            },
        ]);

        $this->expectException(MissingParameterException::class);

        try {
            $this->makeService(clientRepo: $repo)->updateClient(['id' => 5, 'name' => '']);
        } finally {
            $this->assertSame(0, $editCalls, 'An invalid update must never reach the repository');
        }
    }

    public function test_update_client_persists_valid_values(): void
    {
        $captured = null;
        $repo = $this->make(ClientRepository::class, [
            'editClient' => function ($values, $id) use (&$captured): bool {
                $captured = ['values' => $values, 'id' => $id];

                return true;
            },
        ]);

        $result = $this->makeService(clientRepo: $repo)->updateClient(['id' => 5, 'name' => 'Acme']);

        $this->assertTrue($result);
        $this->assertSame(5, $captured['id']);
        $this->assertSame('Acme', $captured['values']['name']);
    }

    public function test_remove_user_returns_false_for_missing_ids(): void
    {
        $removeCalls = 0;
        $userRepo = $this->make(UserRepository::class, [
            'removeFromClient' => function () use (&$removeCalls): bool {
                $removeCalls++;

                return true;
            },
        ]);

        $service = $this->makeService(userRepo: $userRepo);

        $this->assertFalse($service->removeUser(0, 5));
        $this->assertFalse($service->removeUser(5, 0));
        $this->assertSame(0, $removeCalls, 'Guarded calls must not hit the repository');
    }

    public function test_remove_user_delegates_to_user_repository(): void
    {
        $removedUserId = null;
        $userRepo = $this->make(UserRepository::class, [
            'removeFromClient' => function ($userId) use (&$removedUserId): bool {
                $removedUserId = $userId;

                return true;
            },
        ]);

        $result = $this->makeService(userRepo: $userRepo)->removeUser(3, 7);

        $this->assertTrue($result);
        $this->assertSame(7, $removedUserId);
    }

    /**
     * A client's name is unique, ignoring case and spaces around it, and is saved trimmed. The
     * permission is checked in the method too, not only by the attribute.
     */
    public function test_create_client_trims_the_name_and_refuses_a_name_in_use(): void
    {
        $checked = [];
        $added = [];
        $repo = $this->make(ClientRepository::class, [
            'clientNameExists' => function (string $name) use (&$checked): bool {
                $checked[] = $name;

                return mb_strtolower($name) === 'harbor coffee';
            },
            'addClient' => function (array $values) use (&$added): string {
                $added[] = $values;

                return '7';
            },
        ]);
        $service = $this->makeService(clientRepo: $repo);

        $this->assertSame(7, $service->createClient(['name' => '  Acme  ', 'email' => 'hi@acme.test']));
        $this->assertSame('Acme', $added[0]['name']);
        $this->assertSame('hi@acme.test', $added[0]['email']);

        foreach ([['name' => 'HARBOR COFFEE '], ['name' => '   '], ['name' => ['Acme']]] as $values) {
            try {
                $service->createClient($values);
                $this->fail('Expected '.json_encode($values).' to be refused');
            } catch (EntityExistsException|MissingParameterException) {
            }
        }
        $this->assertCount(1, $added);
        $this->assertSame(['Acme', 'HARBOR COFFEE'], $checked);
    }

    public function test_the_older_create_method_has_the_same_checks(): void
    {
        $service = $this->makeService(clientRepo: $this->make(ClientRepository::class, [
            'clientNameExists' => fn (): bool => true,
            'addClient' => fn (): never => $this->fail('a name in use must not be added'),
        ]));

        $this->expectException(EntityExistsException::class);

        $service->create(['name' => 'harbor coffee ']);
    }

    public function test_create_client_checks_the_permission_itself(): void
    {
        $service = $this->makeService(clientRepo: $this->make(ClientRepository::class, [
            'addClient' => fn (): never => $this->fail('nothing may be added without permission'),
        ]));
        $service->setPermissionService($this->make(PermissionService::class, [
            'authorize' => fn (): never => throw new AuthorizationException,
        ]));

        $this->expectException(AuthorizationException::class);

        $service->createClient(['name' => 'Acme']);
    }

    /** @dataProvider websites */
    public function test_a_website_links_to_the_web_address(?string $typed, string $link): void
    {
        $this->assertSame($link, \Leantime\Domain\Clients\Services\Clients::websiteLink($typed));
    }

    /** @return array<int, array{string|null, string}> */
    public static function websites(): array
    {
        return [
            ['https://acme.com/about', 'https://acme.com/about'],
            ['HTTP://acme.com', 'HTTP://acme.com'],
            [' www.acme.com ', 'https://www.acme.com'],
            ['acme.com:8080/a?b#c', 'https://acme.com:8080/a?b#c'],
            ['müller.de', 'https://müller.de'],
            ['भारत.भारत', 'https://भारत.भारत'],
            ['', ''],
            [null, ''],
            ['none yet', ''],
            ['mailto:info@acme.com', ''],
            ['//acme.com', ''],
        ];
    }
}

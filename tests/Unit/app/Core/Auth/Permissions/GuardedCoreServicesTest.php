<?php

namespace Unit\app\Core\Auth\Permissions;

use Leantime\Core\Auth\Permissions\GuardedServices;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Domain\Projects\Services\Projects;
use Leantime\Domain\Tickets\Services\Tickets;
use Unit\TestCase;

/**
 * Real core services with core's real PermissionEnforcer: an outside call is checked against the
 * method's #[RequiresPermission] and the project it was given, the way JSON-RPC checked it.
 */
final class GuardedCoreServicesTest extends TestCase
{
    /** @var list<array{0: string, 1: int|null}> Permission and project of each check. */
    private array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();

        session(['userdata.id' => 7]);

        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('currentUserCan')->willReturnCallback(function (string $permission, ?int $projectId = null): bool {
            $this->asked[] = [$permission, $projectId];

            return false;
        });
        app()->instance(PermissionService::class, $permissions);
    }

    /**
     * A guarded instance without its dependencies: nothing may run past the check.
     *
     * @param  class-string  $class
     */
    private function guarded(string $class): object
    {
        return (new \ReflectionClass(GuardedServices::guardedClass($class)))->newInstanceWithoutConstructor();
    }

    public function test_get_project_is_checked_against_the_project_passed(): void
    {
        $projects = $this->guarded(Projects::class);

        $this->expectException(AuthorizationException::class);

        try {
            GuardedServices::scope(fn () => $projects->getProject(9));
        } finally {
            $this->assertSame([['projects.view', 9]], $this->asked);
        }
    }

    public function test_get_status_labels_is_checked_against_the_project_passed(): void
    {
        $tickets = $this->guarded(Tickets::class);

        $this->expectException(AuthorizationException::class);

        try {
            GuardedServices::scope(fn () => $tickets->getStatusLabels(12));
        } finally {
            $this->assertSame([['tickets.view', 12]], $this->asked);
        }
    }
}

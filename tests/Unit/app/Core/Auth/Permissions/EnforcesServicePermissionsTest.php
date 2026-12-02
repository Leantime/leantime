<?php

namespace Unit\app\Core\Auth\Permissions;

use Laravel\Mcp\Response;
use Leantime\Core\Auth\Permissions\EnforcesServicePermissions;
use Leantime\Core\Auth\Permissions\PermissionEnforcer;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Domain\Projects\Services\Projects;
use Unit\TestCase;

/**
 * permissionDenied() runs the same check JSON-RPC runs and turns a denial into a tool error.
 */
class EnforcesServicePermissionsTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private function tool(): object
    {
        return new class
        {
            use EnforcesServicePermissions;

            public function check(string $method, array $params = []): ?Response
            {
                return $this->permissionDenied(Projects::class, $method, $params);
            }
        };
    }

    public function test_allowed_returns_null_and_passes_the_call_through(): void
    {
        $seen = [];
        app()->instance(PermissionEnforcer::class, $this->make(PermissionEnforcer::class, [
            'enforce' => function ($class, $method, $params) use (&$seen) {
                $seen = [$class, $method, $params];
            },
        ]));

        $this->assertNull($this->tool()->check('getAll', ['projectId' => 4]));
        $this->assertSame([Projects::class, 'getAll', ['projectId' => 4]], $seen);
    }

    public function test_denied_returns_a_readable_error(): void
    {
        app()->instance(PermissionEnforcer::class, $this->make(PermissionEnforcer::class, [
            'enforce' => function () {
                throw new AuthorizationException;
            },
        ]));

        $response = $this->tool()->check('getAll');

        $this->assertNotNull($response);
        $this->assertTrue($response->isError());
        $this->assertStringContainsString("don't have permission", (string) $response->content());
    }
}

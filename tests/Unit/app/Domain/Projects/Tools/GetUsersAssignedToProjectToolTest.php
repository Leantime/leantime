<?php

namespace Unit\app\Domain\Projects\Tools;

use Laravel\Mcp\Request;
use Leantime\Core\Auth\Permissions\PermissionEnforcer;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Domain\Projects\Services\Projects;
use Leantime\Domain\Projects\Tools\GetUsersAssignedToProjectTool;
use Unit\TestCase;

/**
 * MCP tools call services directly (no RPC permission gate), so the tool must refuse a project
 * the caller cannot view instead of listing its members, emails and roles.
 */
class GetUsersAssignedToProjectToolTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    protected function setUp(): void
    {
        parent::setUp();

        // These tests are about the tool; the permission gate itself is stubbed open here.
        $this->allowServiceCalls(true);
    }

    /** Stubs the permission check every guarded service call runs first. */
    private function allowServiceCalls(bool $allowed): void
    {
        app()->instance(PermissionEnforcer::class, $this->make(PermissionEnforcer::class, [
            'enforce' => function () use ($allowed) {
                if (! $allowed) {
                    throw new AuthorizationException;
                }
            },
        ]));
    }

    public function test_refuses_a_project_the_caller_cannot_view(): void
    {
        $projects = $this->make(Projects::class, [
            'getProject' => fn () => false,
            'getUsersAssignedToProject' => function () {
                throw new \RuntimeException('must not list members of a foreign project');
            },
        ]);

        $result = (new GetUsersAssignedToProjectTool($projects))->handle(new Request(['projectId' => 77]));

        $this->assertTrue($result->isError());
    }

    public function test_lists_members_of_a_visible_project(): void
    {
        $projects = $this->make(Projects::class, [
            'getProject' => fn () => ['id' => 9],
            'getUsersAssignedToProject' => fn () => [['id' => 1, 'firstname' => 'A', 'lastname' => 'B', 'username' => 'a@b.c', 'role' => 'editor']],
        ]);

        $result = (new GetUsersAssignedToProjectTool($projects))->handle(new Request(['projectId' => 9]));

        $this->assertFalse($result->isError());
        $this->assertStringContainsString('a@b.c', (string) $result->content());
    }

    public function test_refuses_when_the_permission_check_fails(): void
    {
        $this->allowServiceCalls(false);
        $projects = $this->make(Projects::class, [
            'getProject' => fn () => ['id' => 9],
            'getUsersAssignedToProject' => function () {
                throw new \RuntimeException('must not list members without permission');
            },
        ]);

        $result = (new GetUsersAssignedToProjectTool($projects))->handle(new Request(['projectId' => 9]));

        $this->assertTrue($result->isError());
        $this->assertStringContainsString("don't have permission", (string) $result->content());
    }
}

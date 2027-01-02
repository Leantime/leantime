<?php

namespace Unit\app\Domain\Projects\Tools;

use Laravel\Mcp\Request;
use Leantime\Domain\Projects\Services\Projects;
use Leantime\Domain\Projects\Tools\GetUsersAssignedToProjectTool;
use Unit\TestCase;

/**
 * MCP tools call services directly (no RPC permission gate), so the tool must refuse a project
 * the caller cannot view instead of listing its members, emails and roles.
 */
final class GetUsersAssignedToProjectToolTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    public function test_refuses_a_project_the_caller_cannot_view(): void
    {
        $projects = $this->make(Projects::class, [
            'getProject' => fn (): bool => false,
            'getUsersAssignedToProject' => function (): never {
                throw new \RuntimeException('must not list members of a foreign project');
            },
        ]);

        $result = (new GetUsersAssignedToProjectTool($projects))->handle(new Request(['projectId' => 77]));

        $this->assertTrue($result->isError());
    }

    public function test_lists_members_of_a_visible_project(): void
    {
        $projects = $this->make(Projects::class, [
            'getProject' => fn (): array => ['id' => 9],
            'getUsersAssignedToProject' => fn (): array => [['id' => 1, 'firstname' => 'A', 'lastname' => 'B', 'username' => 'a@b.c', 'role' => 'editor']],
        ]);

        $result = (new GetUsersAssignedToProjectTool($projects))->handle(new Request(['projectId' => 9]));

        $this->assertFalse($result->isError());
        $this->assertStringContainsString('a@b.c', (string) $result->content());
    }
}

<?php

namespace Unit\app\Domain\Tickets\Tools;

use Laravel\Mcp\Request;
use Leantime\Core\Auth\Permissions\PermissionEnforcer;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Domain\Projects\Services\Projects;
use Leantime\Domain\Tickets\Services\Tickets;
use Leantime\Domain\Tickets\Tools\GetStatusLabelsTool;
use Unit\TestCase;

/**
 * The MCP tool must not expose the status configuration of a project the caller cannot view.
 */
class GetStatusLabelsToolTest extends TestCase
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
        $tickets = $this->make(Tickets::class, [
            'getStatusLabels' => function () {
                throw new \RuntimeException('must not read labels of a foreign project');
            },
        ]);
        $projects = $this->make(Projects::class, ['getProject' => fn () => false]);

        $result = (new GetStatusLabelsTool($tickets, $projects))->handle(new Request(['projectId' => 77]));

        $this->assertTrue($result->isError());
    }

    public function test_returns_labels_of_a_visible_project(): void
    {
        $tickets = $this->make(Tickets::class, [
            'getStatusLabels' => fn () => [3 => ['name' => 'New', 'statusType' => 'NEW', 'kanbanCol' => '1']],
        ]);
        $projects = $this->make(Projects::class, ['getProject' => fn () => ['id' => 9]]);

        $result = (new GetStatusLabelsTool($tickets, $projects))->handle(new Request(['projectId' => 9]));

        $this->assertFalse($result->isError());
        $this->assertStringContainsString('NEW', (string) $result->content());
    }

    public function test_refuses_when_the_permission_check_fails(): void
    {
        $this->allowServiceCalls(false);
        $tickets = $this->make(Tickets::class, [
            'getStatusLabels' => function () {
                throw new \RuntimeException('must not read labels without permission');
            },
        ]);
        $projects = $this->make(Projects::class, ['getProject' => fn () => ['id' => 9]]);

        $result = (new GetStatusLabelsTool($tickets, $projects))->handle(new Request(['projectId' => 9]));

        $this->assertTrue($result->isError());
        $this->assertStringContainsString("don't have permission", (string) $result->content());
    }
}

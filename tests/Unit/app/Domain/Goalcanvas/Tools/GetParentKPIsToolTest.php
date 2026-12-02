<?php

namespace Unit\app\Domain\Goalcanvas\Tools;

use Laravel\Mcp\Request;
use Leantime\Core\Auth\Permissions\PermissionEnforcer;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Domain\Goalcanvas\Services\Goalcanvas;
use Leantime\Domain\Goalcanvas\Tools\GetParentKPIsTool;
use Leantime\Domain\Projects\Services\Projects;
use Unit\TestCase;

/**
 * The MCP tool must not expose the KPIs of a project the caller cannot view.
 */
class GetParentKPIsToolTest extends TestCase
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
        $goalcanvas = $this->make(Goalcanvas::class, [
            'getParentKPIs' => function () {
                throw new \RuntimeException('must not read KPIs of a foreign project');
            },
        ]);
        $projects = $this->make(Projects::class, ['getProject' => fn () => false]);

        $result = (new GetParentKPIsTool($goalcanvas, $projects))->handle(new Request(['projectId' => 77]));

        $this->assertTrue($result->isError());
    }

    public function test_returns_kpis_of_a_visible_project(): void
    {
        $goalcanvas = $this->make(Goalcanvas::class, [
            'getParentKPIs' => fn () => [['id' => 3, 'description' => 'Revenue', 'project' => 'P', 'board' => 'B']],
        ]);
        $projects = $this->make(Projects::class, ['getProject' => fn () => ['id' => 9]]);

        $result = (new GetParentKPIsTool($goalcanvas, $projects))->handle(new Request(['projectId' => 9]));

        $this->assertFalse($result->isError());
        $this->assertStringContainsString('Revenue', (string) $result->content());
    }

    public function test_refuses_when_the_permission_check_fails(): void
    {
        $this->allowServiceCalls(false);
        $goalcanvas = $this->make(Goalcanvas::class, [
            'getParentKPIs' => function () {
                throw new \RuntimeException('must not read KPIs without permission');
            },
        ]);
        $projects = $this->make(Projects::class, ['getProject' => fn () => ['id' => 9]]);

        $result = (new GetParentKPIsTool($goalcanvas, $projects))->handle(new Request(['projectId' => 9]));

        $this->assertTrue($result->isError());
        $this->assertStringContainsString("don't have permission", (string) $result->content());
    }
}

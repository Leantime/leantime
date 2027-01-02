<?php

namespace Unit\app\Domain\Goalcanvas\Tools;

use Laravel\Mcp\Request;
use Leantime\Domain\Goalcanvas\Services\Goalcanvas;
use Leantime\Domain\Goalcanvas\Tools\GetParentKPIsTool;
use Leantime\Domain\Projects\Services\Projects;
use Unit\TestCase;

/**
 * The MCP tool must not expose the KPIs of a project the caller cannot view.
 */
final class GetParentKPIsToolTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    public function test_refuses_a_project_the_caller_cannot_view(): void
    {
        $goalcanvas = $this->make(Goalcanvas::class, [
            'getParentKPIs' => function (): never {
                throw new \RuntimeException('must not read KPIs of a foreign project');
            },
        ]);
        $projects = $this->make(Projects::class, ['getProject' => fn (): bool => false]);

        $result = (new GetParentKPIsTool($goalcanvas, $projects))->handle(new Request(['projectId' => 77]));

        $this->assertTrue($result->isError());
    }

    public function test_returns_kpis_of_a_visible_project(): void
    {
        $goalcanvas = $this->make(Goalcanvas::class, [
            'getParentKPIs' => fn (): array => [['id' => 3, 'description' => 'Revenue', 'project' => 'P', 'board' => 'B']],
        ]);
        $projects = $this->make(Projects::class, ['getProject' => fn (): array => ['id' => 9]]);

        $result = (new GetParentKPIsTool($goalcanvas, $projects))->handle(new Request(['projectId' => 9]));

        $this->assertFalse($result->isError());
        $this->assertStringContainsString('Revenue', (string) $result->content());
    }
}

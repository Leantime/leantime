<?php

namespace Unit\app\Core\Auth\Permissions;

use Leantime\Core\Auth\Permissions\PermissionEnforcer;
use Leantime\Core\Auth\Permissions\ToolPermissions;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Domain\Projects\Services\Projects;
use Leantime\Domain\Projects\Tools\GetFullProjectOverviewTool;
use Leantime\Domain\Tickets\Services\Tickets;
use Leantime\Domain\Tickets\Tools\GetStatusLabelsTool;
use Unit\TestCase;

/**
 * The MCP server runs the checks a tool declares with #[CallsService] before calling the tool,
 * through the same PermissionEnforcer JSON-RPC uses.
 */
class ToolPermissionsTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /** @var list<array{0: string, 1: string, 2: array<string, mixed>}> */
    private array $checked = [];

    private function enforcer(bool $allowed): void
    {
        $this->checked = [];
        app()->instance(PermissionEnforcer::class, $this->make(PermissionEnforcer::class, [
            'enforce' => function ($class, $method, $params) use ($allowed) {
                $this->checked[] = [is_object($class) ? $class::class : $class, $method, $params];

                if (! $allowed) {
                    throw new AuthorizationException;
                }
            },
        ]));
    }

    public function test_each_declared_method_is_checked_with_the_tool_arguments_under_its_parameter_names(): void
    {
        $this->enforcer(true);

        app(ToolPermissions::class)->authorize(GetStatusLabelsTool::class, ['projectId' => 9]);

        $this->assertSame([
            [Projects::class, 'getProject', ['projectId' => 9, 'id' => 9]],
            [Tickets::class, 'getStatusLabels', ['projectId' => 9]],
        ], $this->checked);
    }

    public function test_a_denied_method_stops_the_call(): void
    {
        $this->enforcer(false);

        $this->expectException(AuthorizationException::class);
        app(ToolPermissions::class)->authorize(GetStatusLabelsTool::class, ['projectId' => 9]);
    }

    public function test_checks_the_tool_makes_itself_are_skipped_before_the_call(): void
    {
        $this->enforcer(true);

        app(ToolPermissions::class)->authorize(GetFullProjectOverviewTool::class, ['projectId' => 4]);

        $this->assertNotContains('getAll', array_column($this->checked, 1));
        $this->assertContains('getProjectProgress', array_column($this->checked, 1));
    }

    public function test_a_tool_that_declares_nothing_needs_no_permission(): void
    {
        $this->enforcer(false);

        app(ToolPermissions::class)->authorize(new class {}, ['projectId' => 4]);

        $this->assertSame([], $this->checked);
    }

    public function test_allows_answers_true_or_false(): void
    {
        $this->enforcer(true);
        $this->assertTrue(app(ToolPermissions::class)->allows(Projects::class, 'getProject', ['id' => 3]));

        $this->enforcer(false);
        $this->assertFalse(app(ToolPermissions::class)->allows(Projects::class, 'getProject', ['id' => 3]));
    }
}

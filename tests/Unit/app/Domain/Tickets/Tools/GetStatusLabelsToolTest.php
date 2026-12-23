<?php

namespace Unit\app\Domain\Tickets\Tools;

use Laravel\Mcp\Request;
use Leantime\Domain\Projects\Services\Projects;
use Leantime\Domain\Tickets\Services\Tickets;
use Leantime\Domain\Tickets\Tools\GetStatusLabelsTool;
use Unit\TestCase;

/**
 * The MCP tool must not expose the status configuration of a project the caller cannot view.
 */
final class GetStatusLabelsToolTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    public function test_refuses_a_project_the_caller_cannot_view(): void
    {
        $tickets = $this->make(Tickets::class, [
            'getStatusLabels' => function (): never {
                throw new \RuntimeException('must not read labels of a foreign project');
            },
        ]);
        $projects = $this->make(Projects::class, ['getProject' => fn (): bool => false]);

        $result = (new GetStatusLabelsTool($tickets, $projects))->handle(new Request(['projectId' => 77]));

        $this->assertTrue($result->isError());
    }

    public function test_returns_labels_of_a_visible_project(): void
    {
        $tickets = $this->make(Tickets::class, [
            'getStatusLabels' => fn (): array => [3 => ['name' => 'New', 'statusType' => 'NEW', 'kanbanCol' => '1']],
        ]);
        $projects = $this->make(Projects::class, ['getProject' => fn (): array => ['id' => 9]]);

        $result = (new GetStatusLabelsTool($tickets, $projects))->handle(new Request(['projectId' => 9]));

        $this->assertFalse($result->isError());
        $this->assertStringContainsString('NEW', (string) $result->content());
    }

    public function test_a_board_column_is_reported_however_it_was_stored(): void
    {
        $tickets = $this->make(Tickets::class, [
            'getStatusLabels' => fn (): array => [
                3 => ['name' => 'New', 'statusType' => 'NEW', 'kanbanCol' => true],
                4 => ['name' => 'Doing', 'statusType' => 'INPROGRESS', 'kanbanCol' => 'on'],
                1 => ['name' => 'Waiting', 'statusType' => 'INPROGRESS', 'kanbanCol' => '1'],
                -1 => ['name' => 'Archived', 'statusType' => 'DONE', 'kanbanCol' => false],
            ],
        ]);
        $projects = $this->make(Projects::class, ['getProject' => fn (): array => ['id' => 9]]);

        $content = (string) (new GetStatusLabelsTool($tickets, $projects))->handle(new Request(['projectId' => 9]))->content();

        $this->assertSame(3, substr_count($content, 'yes'), 'true, the settings form\'s "on" and "1" are all board columns');
        $this->assertSame(1, substr_count($content, 'no'));
    }
}

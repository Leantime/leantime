<?php

namespace Unit\app\Domain\Tickets\Tools;

use Laravel\Mcp\Request;
use Leantime\Domain\Tickets\Services\Tickets;
use Leantime\Domain\Tickets\Tools\AddSubtaskTool;
use Leantime\Domain\Tickets\Tools\CreateSubtasksForTaskTool;
use Unit\TestCase;

/**
 * addSubtask and createSubtasksForTask wrap Tickets::addSubtask(): the parent decides the
 * project, effort becomes storypoints, and nothing is made up for fields left out.
 */
final class SubtaskToolsTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /** @var list<array{0: int, 1: array<string, mixed>}> */
    private array $calls = [];

    public function test_add_subtask_passes_the_parent_and_the_given_fields(): void
    {
        $text = (string) (new AddSubtaskTool($this->tickets(fn (): int => 81)))->handle(new Request([
            'parentTicket' => 5, 'headline' => 'Buy paint', 'effort' => 2, 'editorId' => 4,
        ]))->content();

        $this->assertSame([[5, ['headline' => 'Buy paint', 'editorId' => 4, 'storypoints' => 2, 'origin' => 'mcp']]], $this->calls);
        $this->assertStringContainsString('ID: 81', $text);
    }

    public function test_create_subtasks_adds_each_and_reports_a_missing_parent(): void
    {
        $text = (string) (new CreateSubtasksForTaskTool($this->tickets(fn ($parent, $values): bool|int => $values['headline'] === 'Second coat' ? false : 82)))->handle(new Request([
            'parentTaskId' => 5,
            'subtasks' => [['headline' => 'First coat'], ['headline' => 'Second coat']],
        ]))->content();

        $this->assertSame([[5, ['headline' => 'First coat', 'origin' => 'mcp']], [5, ['headline' => 'Second coat', 'origin' => 'mcp']]], $this->calls);
        $this->assertStringContainsString('Success: 1, Failed: 1', $text);
    }

    private function tickets(\Closure $result): Tickets
    {
        return $this->make(Tickets::class, [
            'addSubtask' => function (int $parent, array $values) use ($result) {
                $this->calls[] = [$parent, $values];

                return $result($parent, $values);
            },
        ]);
    }
}

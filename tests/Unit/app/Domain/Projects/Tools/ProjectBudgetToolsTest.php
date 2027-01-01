<?php

namespace Unit\app\Domain\Projects\Tools;

use Laravel\Mcp\Request;
use Leantime\Domain\Modulemanager\Services\Modulemanager;
use Leantime\Domain\Projects\Services\Projects;
use Leantime\Domain\Projects\Tools\AddProjectTool;
use Leantime\Domain\Projects\Tools\EditProjectTool;
use Unit\TestCase;

/**
 * addProject and editProject take the money budget, and editProject sends only the fields it is
 * given (Projects::editProject() keeps the stored value of every other field).
 */
final class ProjectBudgetToolsTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private const STORED = [
        'id' => 9, 'name' => 'Grant A', 'details' => '<p>Two-year grant</p>', 'clientId' => 3, 'state' => 0,
        'hourBudget' => 400, 'dollarBudget' => 50000, 'psettings' => 'restricted', 'avatar' => 'a.png', 'cover' => '',
        'type' => 'project', 'parent' => 12, 'modified' => '2026-12-01 10:00:00', 'start' => '2026-01-01 00:00:00', 'end' => '2027-12-31 00:00:00',
    ];

    private function modules(): Modulemanager
    {
        return $this->make(Modulemanager::class, ['isModuleAvailable' => fn (): bool => true]);
    }

    public function test_edit_sends_only_the_fields_given(): void
    {
        $saved = null;
        $projects = $this->make(Projects::class, [
            'getProject' => fn ($id): array|false => (int) $id === 9 ? self::STORED : false,
            'editProject' => function ($values, $id) use (&$saved): void {
                $saved = [$values, $id];
            },
        ]);

        $result = (new EditProjectTool($projects, $this->modules()))->handle(new Request(['id' => 9, 'dollarBudget' => 65000]));

        $this->assertFalse($result->isError());
        // Projects::editProject() fills in the rest from the stored project (ProjectsServiceTest).
        $this->assertSame([['dollarBudget' => 65000], 9], $saved);
    }

    public function test_edit_without_changes_saves_nothing(): void
    {
        $projects = $this->make(Projects::class, [
            'getProject' => fn (): array => self::STORED,
            'editProject' => fn (): never => $this->fail('nothing to save'),
        ]);

        $result = (new EditProjectTool($projects, $this->modules()))->handle(new Request(['id' => 9]));

        $this->assertSame('No changes provided for the project.', (string) $result->content());
    }

    public function test_add_sends_the_money_budget(): void
    {
        $sent = null;
        $projects = $this->make(Projects::class, [
            'addProject' => function ($values) use (&$sent): int {
                $sent = $values;

                return 21;
            },
        ]);

        (new AddProjectTool($projects, $this->modules()))->handle(new Request(['name' => 'Grant B', 'dollarBudget' => 25000]));

        $this->assertSame(25000, $sent['dollarBudget']);
    }
}

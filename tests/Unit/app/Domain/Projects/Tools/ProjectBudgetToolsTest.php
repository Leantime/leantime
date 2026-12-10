<?php

namespace Unit\app\Domain\Projects\Tools;

use Laravel\Mcp\Request;
use Leantime\Domain\Modulemanager\Services\Modulemanager;
use Leantime\Domain\Projects\Services\Projects;
use Leantime\Domain\Projects\Tools\AddProjectTool;
use Leantime\Domain\Projects\Tools\EditProjectTool;
use Unit\TestCase;

/**
 * addProject and editProject take the money budget, and editProject changes only the fields it
 * is given: Projects::editProject() saves every field at once, so the tool starts from the stored
 * project.
 */
class ProjectBudgetToolsTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private const STORED = [
        'id' => 9, 'name' => 'Grant A', 'details' => '<p>Two-year grant</p>', 'clientId' => 3, 'state' => 0,
        'hourBudget' => 400, 'dollarBudget' => 50000, 'psettings' => 'restricted', 'avatar' => 'a.png', 'cover' => '',
        'type' => 'project', 'parent' => 12, 'modified' => '2026-12-01 10:00:00', 'start' => '2026-01-01 00:00:00', 'end' => '2027-12-31 00:00:00',
    ];

    private function modules(): Modulemanager
    {
        return $this->make(Modulemanager::class, ['isModuleAvailable' => fn () => true]);
    }

    public function test_edit_changes_only_the_fields_given(): void
    {
        $saved = null;
        $projects = $this->make(Projects::class, [
            'getProject' => fn ($id) => (int) $id === 9 ? self::STORED : false,
            'editProject' => function ($values, $id) use (&$saved) {
                $saved = [$values, $id];
            },
        ]);

        $result = (new EditProjectTool($projects, $this->modules()))->handle(new Request(['id' => 9, 'dollarBudget' => 65000]));

        $this->assertFalse($result->isError());
        [$values, $id] = $saved;
        $this->assertSame(9, $id);
        $this->assertSame(65000, $values['dollarBudget']);
        foreach (['name', 'details', 'clientId', 'state', 'hourBudget', 'psettings', 'type', 'parent', 'start', 'end'] as $kept) {
            $this->assertSame(self::STORED[$kept], $values[$kept], "{$kept} is kept");
        }
        $this->assertArrayNotHasKey('avatar', $values, 'only the fields editProject saves are sent');
    }

    public function test_edit_without_changes_saves_nothing(): void
    {
        $projects = $this->make(Projects::class, [
            'getProject' => fn () => self::STORED,
            'editProject' => fn () => $this->fail('nothing to save'),
        ]);

        $result = (new EditProjectTool($projects, $this->modules()))->handle(new Request(['id' => 9]));

        $this->assertSame('No changes provided for the project.', (string) $result->content());
    }

    public function test_add_sends_the_money_budget(): void
    {
        $sent = null;
        $projects = $this->make(Projects::class, [
            'addProject' => function ($values) use (&$sent) {
                $sent = $values;

                return 21;
            },
        ]);

        (new AddProjectTool($projects, $this->modules()))->handle(new Request(['name' => 'Grant B', 'dollarBudget' => 25000]));

        $this->assertSame(25000, $sent['dollarBudget']);
    }
}

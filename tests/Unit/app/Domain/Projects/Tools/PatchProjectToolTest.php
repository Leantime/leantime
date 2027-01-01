<?php

namespace Unit\app\Domain\Projects\Tools;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Domain\Modulemanager\Services\Modulemanager;
use Leantime\Domain\Projects\Services\Projects;
use Leantime\Domain\Projects\Tools\PatchProjectTool;
use Unit\TestCase;

/**
 * patchProject changes the same fields as editProject. Any other field is refused by name and
 * nothing is saved.
 */
final class PatchProjectToolTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /** @var array{int, array<string, mixed>}|null What reached Projects::patch(). */
    private ?array $saved = null;

    private function runTool(mixed $params, bool $programs = true): Response
    {
        $projects = $this->make(Projects::class, [
            'getProject' => fn ($id): array|false => (int) $id === 9 ? ['id' => 9, 'name' => 'Grant A'] : false,
            'patch' => function ($id, $params): bool {
                if (($params['end'] ?? null) === 'someday') {
                    throw new ValidationException([], 'end is not a date. Use YYYY-MM-DD or ISO 8601.');
                }
                $this->saved = [$id, $params];

                return true;
            },
        ]);
        $modules = $this->make(Modulemanager::class, ['isModuleAvailable' => fn (): bool => $programs]);

        return (new PatchProjectTool($projects, $modules))->handle(new Request(['id' => 9, 'params' => $params]));
    }

    public function test_the_fields_edit_project_takes_are_saved(): void
    {
        $params = [
            'name' => 'Grant B', 'details' => 'Two years', 'clientId' => 3, 'start' => '2027-01-01', 'end' => '2027-12-31',
            'hourBudget' => 400, 'dollarBudget' => 50000, 'state' => 1, 'parent' => 12,
        ];

        $this->assertFalse($this->runTool($params)->isError());
        $this->assertSame([9, $params], $this->saved);
    }

    public function test_any_other_field_is_named_and_nothing_is_saved(): void
    {
        $cases = [
            'psettings' => ['psettings' => 'all'],
            'type' => ['name' => 'Grant B', 'type' => 'program'],
            'Name' => ['Name' => 'Grant B'],
            '0, 1' => ['name', 'Grant B'],
            '0, type' => [['name' => 'Grant B'], 'type' => 'program'],
            '0, 1, 2' => [['name' => 'Grant B'], ['state' => 1], ['type' => 'program']],
        ];

        foreach ($cases as $named => $params) {
            $result = $this->runTool($params);

            $this->assertTrue($result->isError(), $named);
            $this->assertStringContainsString("can't change: {$named}. It takes: name, details,", (string) $result->content());
            $this->assertNull($this->saved, $named);
        }
    }

    public function test_one_object_wrapped_in_a_list_is_still_read(): void
    {
        $this->assertFalse($this->runTool([['name' => 'Grant B']])->isError());
        $this->assertSame([9, ['name' => 'Grant B']], $this->saved);
    }

    public function test_a_date_that_cannot_be_read_is_refused_with_the_reason(): void
    {
        $result = $this->runTool(['end' => 'someday']);

        $this->assertTrue($result->isError());
        $this->assertStringContainsString('end is not a date. Use YYYY-MM-DD', (string) $result->content());
        $this->assertNull($this->saved);
    }

    public function test_nothing_to_change_saves_nothing(): void
    {
        $this->assertSame('No changes provided for the project.', (string) $this->runTool([])->content());
        $this->assertSame('No changes provided for the project.', (string) $this->runTool(['parent' => 12], programs: false)->content());
        $this->assertNull($this->saved);
    }
}

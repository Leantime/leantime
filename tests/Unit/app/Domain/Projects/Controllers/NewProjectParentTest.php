<?php

namespace Unit\app\Domain\Projects\Controllers;

use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Language;
use Leantime\Core\UI\Template;
use Leantime\Domain\Clients\Services\Clients;
use Leantime\Domain\Projects\Controllers\NewProject;
use Leantime\Domain\Projects\Services\Projects;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * Where a project made with the New project form goes: the choice in the form counts, also when
 * it is "not part of a program or strategy".
 */
final class NewProjectParentTest extends TestCase
{
    protected function tearDown(): void
    {
        $_GET = [];
        $_POST = [];
        parent::tearDown();
    }

    /**
     * @dataProvider choices
     *
     * @param  array<string, string|null>  $sent
     * @param  array<int, int>  $offered  the programs and strategies the person is on the team of
     */
    public function test_the_choice_in_the_form_counts(array $sent, string $expected, array $offered = [3, 4]): void
    {
        session(['userdata.id' => 5, 'currentProject' => 8]);
        $_GET = ['parent' => '3'];
        // No name: the form comes back with the values it would have saved.
        $_POST = ['name' => '', 'clientId' => '1', 'projectState' => '', 'globalProjectUserAccess' => 'restricted'] + $sent;

        $projects = $this->createMock(Projects::class);
        $projects->method('getProject')->willReturnCallback(fn (int $id): array => ['id' => $id, 'type' => 'strategy']);
        $projects->method('getProjectHierarchyAssignedToUser')->willReturn(['allAssignedProjects' => array_map(fn (int $id): array => ['id' => $id], $offered)]);

        $shown = [];
        $tpl = $this->createMock(Template::class);
        $tpl->method('assign')->willReturnCallback(function (string $name, mixed $value) use (&$shown): void {
            $shown[$name] = $value;
        });
        $tpl->method('display')->willReturn(new Response);

        $controller = (new \ReflectionClass(NewProject::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(NewProject::class, 'tpl'))->setValue($controller, $tpl);
        (new \ReflectionProperty(NewProject::class, 'language'))->setValue($controller, $this->createMock(Language::class));
        $controller->init($this->createMock(Clients::class), $projects, $this->createMock(PermissionService::class));
        $controller->post([]);

        $this->assertSame($expected, $shown['project']['parent']);
    }

    /**
     * @return array<string, array{0: array<string, string|null>, 1: string, 2?: array<int, int>}>
     */
    public static function choices(): array
    {
        return [
            'another strategy' => [['parent' => '4'], '4'],
            'none' => [['parent' => ''], ''],
            'none, turned into null on the way in' => [['parent' => null], ''],
            'a form without the field' => [[], '3'],
            'none, but the one they came from was not in the list' => [['parent' => ''], '3', [4]],
            'another one, while the one they came from was not in the list' => [['parent' => '4'], '4', [4]],
        ];
    }
}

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
        $this->assertSame($expected, $this->savedParent($sent, ['parent' => '3'], $offered, 'strategy'));
    }

    /**
     * Sends the form and returns the program or strategy the project would be saved in.
     *
     * @param  array<string, string|null>  $sent
     * @param  array<string, string>  $address
     * @param  array<int, int>  $offered
     */
    private function savedParent(array $sent, array $address, array $offered, string $type): string
    {
        return $this->shownFor('post', $sent, $address, $offered, $type)['project']['parent'];
    }

    /**
     * What the page gets to show after opening ("get") or sending ("post") the form.
     *
     * @param  array<string, string|null>  $sent
     * @param  array<string, string>  $address
     * @param  array<int, int>  $offered
     * @return array<string, mixed>
     */
    private function shownFor(string $method, array $sent, array $address, array $offered, string $type): array
    {
        session(['userdata.id' => 5, 'currentProject' => 8]);
        $_GET = $address;
        // No name: the form comes back with the values it would have saved.
        $_POST = ['name' => '', 'clientId' => '1', 'projectState' => '', 'globalProjectUserAccess' => 'restricted'] + $sent;

        $projects = $this->createMock(Projects::class);
        $projects->method('getProject')->willReturnCallback(fn (int $id): array => ['id' => $id, 'type' => $type]);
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
        $controller->{$method}([]);

        return $shown;
    }

    public function test_a_form_opened_without_a_program_in_the_address_remembers_the_current_one(): void
    {
        $this->assertSame('8', $this->shownFor('get', [], [], [3, 4], 'program')['cameFrom']);
        $this->assertSame('', $this->shownFor('get', [], [], [3, 4], 'project')['cameFrom']);
        $this->assertSame('3', $this->shownFor('get', [], ['parent' => '3'], [3, 4], 'program')['cameFrom']);
    }

    /**
     * The current project (8) can change in another tab while the form is open. What counts is where the
     * form was opened.
     *
     * @dataProvider formsWithoutAnAddress
     *
     * @param  array<int, int>  $offered
     */
    public function test_an_empty_choice_counts_where_the_form_was_opened(string $cameFrom, string $expected, array $offered): void
    {
        $this->assertSame($expected, $this->savedParent(['parent' => '', 'cameFrom' => $cameFrom], [], $offered, 'program'));
    }

    /** Without programs and strategies the form has no such field. */
    public function test_a_form_without_the_field_goes_where_it_was_opened(): void
    {
        $this->assertSame('9', $this->savedParent(['cameFrom' => '9'], [], [], 'program'));
        $this->assertSame('', $this->savedParent(['cameFrom' => ''], [], [], 'program'));
        $this->assertSame('', $this->savedParent(['cameFrom' => null], [], [], 'program'));
        $this->assertSame('8', $this->savedParent([], [], [], 'program'), 'Sent by something else than the form.');
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: array<int, int>}>
     */
    public static function formsWithoutAnAddress(): array
    {
        return [
            'in a program that was not in the list' => ['9', '9', [3, 4]],
            'in a program that was in the list' => ['9', '', [3, 9]],
            'outside any program, and the current project is one by now' => ['', '', [3, 4]],
        ];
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

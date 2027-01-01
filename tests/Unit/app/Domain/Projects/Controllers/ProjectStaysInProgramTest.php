<?php

namespace Unit\app\Domain\Projects\Controllers;

use Leantime\Core\Language;
use Leantime\Core\UI\Template;
use Leantime\Domain\Clients\Services\Clients;
use Leantime\Domain\Projects\Controllers\ShowProject;
use Leantime\Domain\Projects\Services\Projects;
use Leantime\Domain\Tickets\Services\Tickets;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * Saving a project's settings: the field for what the project is part of comes from a plugin. Without
 * the field, the project must stay where it is.
 */
final class ProjectStaysInProgramTest extends TestCase
{
    protected function tearDown(): void
    {
        $_POST = [];
        parent::tearDown();
    }

    /**
     * @dataProvider choices
     *
     * @param  array<string, ?string>  $field
     */
    public function test_the_parent_is_saved_as_chosen_or_kept(array $field, int|string $saved): void
    {
        if (! defined('CURRENT_URL')) {
            define('CURRENT_URL', 'http://localhost/projects/showProject/8');
        }
        session(['userdata.id' => 5, 'userdata.role' => 'owner', 'userdata.name' => 'Ada', 'currentProject' => 8]);
        $_POST = $field + [
            'save' => 'Save', 'name' => 'Book fair', 'details' => '', 'clientId' => '1', 'projectState' => '0',
            'hourBudget' => '0', 'dollarBudget' => '0', 'globalProjectUserAccess' => 'restricted', 'type' => 'project',
        ];

        $projects = $this->createMock(Projects::class);
        $projects->method('getProject')->willReturn(['id' => 8, 'type' => 'project', 'parent' => 2, 'hourBudget' => 0, 'dollarBudget' => 0]);
        $projects->method('isUserAssignedToProject')->willReturn(true);
        $projects->expects($this->once())->method('editProjectAndNotify')
            ->with($this->callback(fn (array $values): bool => $values['parent'] === $saved));

        $tpl = $this->createMock(Template::class);
        $tpl->method('display')->willReturn(new Response);

        $controller = (new \ReflectionClass(ShowProject::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(ShowProject::class, 'tpl'))->setValue($controller, $tpl);
        (new \ReflectionProperty(ShowProject::class, 'language'))->setValue($controller, $this->createMock(Language::class));
        $controller->init($projects, $this->createMock(Tickets::class), $this->createMock(Clients::class));
        $controller->post(['id' => '8']);
    }

    /** @return array<string, array{array<string, ?string>, int|string}> */
    public static function choices(): array
    {
        return [
            'the page has no such field' => [[], 2],
            'taken out on purpose' => [['parent' => null], ''],
            'another program' => [['parent' => '7'], '7'],
        ];
    }
}

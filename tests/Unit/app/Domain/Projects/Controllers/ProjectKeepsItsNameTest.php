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
 * Saving a project's settings without a title: the project keeps the name it has, and the page comes
 * back with the other changes still in it.
 */
final class ProjectKeepsItsNameTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $assigned = [];

    protected function tearDown(): void
    {
        $_POST = [];
        parent::tearDown();
    }

    /**
     * @dataProvider emptyTitles
     *
     * @param  array<string, ?string>  $title
     */
    public function test_an_empty_title_is_refused(array $title): void
    {
        $projects = $this->projects();
        $projects->expects($this->never())->method('editProjectAndNotify');

        $tpl = $this->template();
        $tpl->expects($this->once())->method('setNotification')->with('notification.no_project_name', 'error');

        $this->save($title, $projects, $tpl);

        $this->assertSame('Book fair', $this->assigned['project']['name']);
        $this->assertSame('New text', $this->assigned['project']['details']);
    }

    /** @return array<string, array{array<string, ?string>}> */
    public static function emptyTitles(): array
    {
        return [
            'emptied, as it arrives from the form' => [['name' => null]],
            'an empty text' => [['name' => '']],
            'only spaces' => [['name' => '   ']],
            'the field is missing' => [[]],
        ];
    }

    public function test_the_stored_title_comes_back_when_the_budget_cannot_be_read_either(): void
    {
        $projects = $this->projects();
        $projects->expects($this->never())->method('editProjectAndNotify');

        $this->save(['name' => null, 'hourBudget' => 'about 500'], $projects, $this->template());

        $this->assertSame('Book fair', $this->assigned['project']['name']);
        $this->assertSame('about 500', $this->assigned['project']['hourBudget']);
    }

    public function test_a_title_is_saved_without_the_spaces_around_it(): void
    {
        $projects = $this->projects();
        $projects->expects($this->once())->method('editProjectAndNotify')
            ->with($this->callback(fn (array $values): bool => $values['name'] === 'Spring fair'));

        $this->save(['name' => ' Spring fair '], $projects, $this->template());
    }

    private function projects(): Projects&\PHPUnit\Framework\MockObject\MockObject
    {
        $projects = $this->createMock(Projects::class);
        $projects->method('getProject')->willReturn([
            'id' => 8, 'name' => 'Book fair', 'details' => 'Old text', 'type' => 'project', 'parent' => 2,
            'hourBudget' => 0, 'dollarBudget' => 0,
        ]);
        $projects->method('isUserAssignedToProject')->willReturn(true);

        return $projects;
    }

    private function template(): Template&\PHPUnit\Framework\MockObject\MockObject
    {
        $tpl = $this->createMock(Template::class);
        $tpl->method('display')->willReturn(new Response);
        $tpl->method('assign')->willReturnCallback(function (string $name, mixed $value): void {
            $this->assigned[$name] = $value;
        });

        return $tpl;
    }

    /** @param  array<string, ?string>  $title */
    private function save(array $title, Projects $projects, Template $tpl): void
    {
        if (! defined('CURRENT_URL')) {
            define('CURRENT_URL', 'http://localhost/projects/showProject/8');
        }
        session(['userdata.id' => 5, 'userdata.role' => 'owner', 'userdata.name' => 'Ada', 'currentProject' => 8]);
        $_POST = $title + [
            'save' => 'Save', 'details' => 'New text', 'clientId' => '1', 'projectState' => '0',
            'hourBudget' => '0', 'dollarBudget' => '0', 'globalProjectUserAccess' => 'restricted', 'type' => 'project',
        ];

        $language = $this->createMock(Language::class);
        $language->method('__')->willReturnArgument(0);

        $controller = (new \ReflectionClass(ShowProject::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(ShowProject::class, 'tpl'))->setValue($controller, $tpl);
        (new \ReflectionProperty(ShowProject::class, 'language'))->setValue($controller, $language);
        $controller->init($projects, $this->createMock(Tickets::class), $this->createMock(Clients::class));
        $controller->post(['id' => '8']);
    }
}

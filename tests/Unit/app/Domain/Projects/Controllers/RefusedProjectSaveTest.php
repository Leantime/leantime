<?php

namespace Unit\app\Domain\Projects\Controllers;

use Leantime\Core\Exceptions\ValidationException;
use Leantime\Core\Language;
use Leantime\Core\UI\Template;
use Leantime\Domain\Clients\Services\Clients;
use Leantime\Domain\Projects\Controllers\ShowProject;
use Leantime\Domain\Projects\Services\Projects;
use Leantime\Domain\Tickets\Services\Tickets;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * Project settings the service refuses: the page says why and comes back with what was typed.
 */
final class RefusedProjectSaveTest extends TestCase
{
    protected function tearDown(): void
    {
        $_POST = [];
        parent::tearDown();
    }

    public function test_the_page_comes_back_with_the_reason_and_what_was_typed(): void
    {
        if (! defined('CURRENT_URL')) {
            define('CURRENT_URL', 'http://localhost/projects/showProject/8');
        }
        session(['userdata.id' => 5, 'userdata.role' => 'owner', 'userdata.name' => 'Ada', 'currentProject' => 8]);
        $_POST = [
            'save' => 'Save', 'name' => 'Spring fair', 'details' => 'New text', 'clientId' => '99', 'projectState' => '0',
            'hourBudget' => '0', 'dollarBudget' => '0', 'globalProjectUserAccess' => 'restricted', 'type' => 'project',
        ];

        $projects = $this->createMock(Projects::class);
        $projects->method('getProject')->willReturn(['id' => 8, 'name' => 'Book fair', 'details' => 'Old text', 'type' => 'project', 'parent' => 2, 'hourBudget' => 0, 'dollarBudget' => 0]);
        $projects->method('editProjectAndNotify')->willThrowException(new ValidationException([], 'No client has the id 99'));

        $assigned = [];
        $tpl = $this->createMock(Template::class);
        $tpl->method('display')->willReturn(new Response);
        $tpl->method('assign')->willReturnCallback(function (string $name, mixed $value) use (&$assigned): void {
            $assigned[$name] = $value;
        });
        $tpl->expects($this->once())->method('setNotification')->with('No client has the id 99', 'error');

        $controller = (new \ReflectionClass(ShowProject::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(ShowProject::class, 'tpl'))->setValue($controller, $tpl);
        (new \ReflectionProperty(ShowProject::class, 'language'))->setValue($controller, $this->createMock(Language::class));
        $controller->init($projects, $this->createMock(Tickets::class), $this->createMock(Clients::class));
        $controller->post(['id' => '8']);

        $this->assertSame(['Spring fair', 'New text'], [$assigned['project']['name'], $assigned['project']['details']]);
    }
}

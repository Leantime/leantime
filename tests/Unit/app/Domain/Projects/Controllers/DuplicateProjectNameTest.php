<?php

namespace Unit\app\Domain\Projects\Controllers;

use Leantime\Core\Exceptions\ValidationException;
use Leantime\Core\Language;
use Leantime\Core\UI\Template;
use Leantime\Domain\Clients\Services\Clients;
use Leantime\Domain\Projects\Controllers\DuplicateProject;
use Leantime\Domain\Projects\Services\Projects;
use Unit\TestCase;

/**
 * Copying a project with an emptied name says what is missing instead of showing an error page.
 */
final class DuplicateProjectNameTest extends TestCase
{
    public function test_an_empty_name_is_told_in_the_window(): void
    {
        $projects = $this->createMock(Projects::class);
        $projects->expects($this->once())->method('duplicateProject')->with(8, 1, '')
            ->willThrowException(new ValidationException([], 'Project name was not specified'));

        $tpl = $this->createMock(Template::class);
        $tpl->expects($this->once())->method('setNotification')->with('Project name was not specified', 'error');

        $controller = (new \ReflectionClass(DuplicateProject::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(DuplicateProject::class, 'tpl'))->setValue($controller, $tpl);
        (new \ReflectionProperty(DuplicateProject::class, 'language'))->setValue($controller, $this->createMock(Language::class));
        $controller->init($projects, $this->createMock(Clients::class));

        $response = $controller->post(['id' => '8', 'clientId' => '1', 'projectName' => null, 'startDate' => null]);

        $this->assertStringEndsWith('/projects/duplicateProject/8', (string) $response->headers->get('Location'));
    }
}

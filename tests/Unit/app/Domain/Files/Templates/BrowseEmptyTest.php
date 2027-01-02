<?php

declare(strict_types=1);

namespace Unit\app\Domain\Files\Templates;

use Codeception\Test\Feature\Stub;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Plugins\Plugins;
use Leantime\Core\UI\Template;
use Unit\TestCase;

/**
 * The Files page of a project: it says so when there are no files, and the Browse button has its
 * place before the uploader has loaded.
 */
final class BrowseEmptyTest extends TestCase
{
    use Stub;

    protected function setUp(): void
    {
        parent::setUp();

        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }

        // The view factory and can() ask the database, which unit tests do not have.
        $plugins = $this->createMock(Plugins::class);
        $plugins->method('getEnabledPluginPaths')->willReturn([]);
        app()->instance(Plugins::class, $plugins);

        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('currentUserCan')->willReturn(true);
        app()->instance(PermissionService::class, $permissions);

        session(['currentProject' => 1, 'currentProjectName' => 'Summer book fair', 'userdata.id' => 1]);
        view()->share('tpl', $this->make(Template::class, ['displayNotification' => '']));
    }

    public function test_a_project_without_files_says_so(): void
    {
        $this->assertStringContainsString('id="noFilesYet"', $this->page([]));
    }

    public function test_a_project_with_files_does_not(): void
    {
        $file = ['id' => 3, 'moduleId' => 1, 'module' => 'project', 'encName' => 'abc', 'extension' => 'txt', 'realName' => 'flyer', 'userId' => 1];

        $this->assertStringNotContainsString('id="noFilesYet"', $this->page([$file]));
    }

    public function test_the_browse_button_has_its_place_before_the_uploader_loads(): void
    {
        $this->assertMatchesRegularExpression('/class="file-upload-input"[^>]*>\s*<div class="uppy-FileInput-container">/', $this->page([]));
    }

    /**
     * @param  list<array<string, mixed>>  $files
     */
    private function page(array $files): string
    {
        return view('files::browse', ['layout' => 'global::layouts.blank', 'files' => $files, 'imgExtensions' => ['png']])->render();
    }
}

<?php

namespace Unit\app\Domain\Goalcanvas\Templates;

use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Plugins\Plugins;
use Unit\TestCase;

/**
 * The goal board window turns Save on once the title has two characters. After a new board is saved the same
 * window is loaded once more only to close itself; its title field is gone by then, so the check must not run.
 */
final class BigRockDialogRenderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }

        // The view factory discovers plugin composer paths and can() checks the permission
        // engine; both hit the database, which unit tests do not have.
        $plugins = $this->createMock(Plugins::class);
        $plugins->method('getEnabledPluginPaths')->willReturn([]);
        app()->instance(Plugins::class, $plugins);

        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('currentUserCan')->willReturn(true);
        app()->instance(PermissionService::class, $permissions);
    }

    protected function tearDown(): void
    {
        unset($_GET['closeModal']);

        parent::tearDown();
    }

    private function script(): string
    {
        $html = view('goalcanvas::bigRockDialog', ['bigRock' => ['id' => 5, 'title' => 'Launch']])->render();

        return substr($html, (int) strpos($html, '<script'));
    }

    public function test_after_saving_a_new_board_the_window_only_closes(): void
    {
        $_GET['closeModal'] = '1';

        $script = $this->script();

        $this->assertStringContainsString('jQuery.nmTop().close()', $script);
        $this->assertStringNotContainsString('wikiTitle', $script);
    }

    public function test_save_follows_every_change_of_the_title(): void
    {
        $script = $this->script();

        // `input` also fires for pasted, dictated and deleted text; `keypress` does not.
        $this->assertStringContainsString('title.on("input"', $script);
        $this->assertStringNotContainsString('keypress', $script);
        $this->assertStringNotContainsString('nmTop().close()', $script);
    }
}

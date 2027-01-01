<?php

declare(strict_types=1);

namespace Unit\app\Domain\Logicmodelcanvas\Templates;

use Illuminate\Contracts\Auth\Access\Gate;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Plugins\Plugins;
use Leantime\Core\UI\Template;
use Leantime\Domain\Comments\Repositories\Comments as CommentRepository;
use Unit\TestCase;

/**
 * The window of a Logic Model item tells the plugin hook which board the item is on. The session
 * only knows the board opened last, which can be another one when boards are open in several tabs.
 */
final class ItemWindowBoardTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    public function test_the_plugin_hook_gets_the_board_of_the_item(): void
    {
        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }

        // Finding plugin views and checking rights both read the database.
        $plugins = $this->createMock(Plugins::class);
        $plugins->method('getEnabledPluginPaths')->willReturn([]);
        app()->instance(Plugins::class, $plugins);
        $gate = $this->createStub(Gate::class);
        $gate->method('check')->willReturn(true);
        $gate->method('allows')->willReturn(true);
        app()->instance(Gate::class, $gate);
        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('currentUserCan')->willReturn(true);
        app()->instance(PermissionService::class, $permissions);
        app()->instance(CommentRepository::class, $this->createMock(CommentRepository::class));

        session(['currentProject' => 1, 'userdata.id' => 1, 'currentLOGICMODELCanvas' => 9]);

        $data = [
            'canvasItem' => ['id' => 7, 'canvasId' => 3, 'box' => 'lm_outputs', 'description' => 'Books given out'],
            'canvasTypes' => ['lm_outputs' => ['icon' => 'fa-box', 'title' => 'box']],
            'statusLabels' => [],
            'relatesLabels' => [],
            'dataLabels' => [
                1 => ['active' => true, 'title' => 'one', 'field' => 'conclusion'],
                2 => ['active' => false, 'title' => 'two', 'field' => 'data'],
                3 => ['active' => false, 'title' => 'three', 'field' => 'assumptions'],
            ],
            'currentCanvas' => 9,
            'comments' => [],
        ];

        $sent = [];
        $tpl = $this->make(Template::class, [
            'displayNotification' => '',
            'dispatchTplEvent' => function (string $name, mixed $payload = []) use (&$sent): void {
                $sent[$name] = $payload;
            },
            'dispatchTplFilter' => fn ($name, $payload) => $payload,
            '__' => fn ($key) => $key,
            'get' => fn ($key): int|array|null => $data[$key] ?? null,
        ]);
        view()->share('tpl', $tpl);

        view('logicmodelcanvas::canvasDialog', ['layout' => 'global::layouts.blank'] + $data)->render();

        $this->assertSame(3, $sent['canvas.dialog.afterDetails']['canvasId']);
    }
}

<?php

namespace Tests\Unit\app\Core\UI\SideApps;

use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\UI\SideApps\SideApp;
use Leantime\Core\UI\SideApps\SideAppRegistry;

/**
 * The right-hand rail's app registry: rail order, replacing an app, and which apps a user sees.
 */
class SideAppRegistryTest extends \Unit\TestCase
{
    private function app(string $id, int $order = 100, ?string $permission = null): SideApp
    {
        return new SideApp(id: $id, title: $id, icon: 'fa fa-star', endpoint: $id.'/sideApp/get', order: $order, permission: $permission);
    }

    public function test_apps_come_back_in_rail_order_and_keep_registration_order_within_the_same_order(): void
    {
        $registry = new SideAppRegistry;
        $registry->register($this->app('notes', 50));
        $registry->register($this->app('timer'));
        $registry->register($this->app('assistant'));
        $registry->register($this->app('calendar', 10));

        $ids = array_map(fn (SideApp $app): string => $app->id, $registry->all());

        $this->assertSame(['calendar', 'notes', 'timer', 'assistant'], $ids);
    }

    public function test_registering_an_id_again_in_any_letter_case_replaces_the_app(): void
    {
        $registry = new SideAppRegistry;
        $registry->register($this->app('Notes'));
        $registry->register(new SideApp(id: 'notes', title: 'Replaced', icon: 'fa fa-star', endpoint: 'notes/other/get'));

        $this->assertCount(1, $registry->all());
        $this->assertSame('Replaced', $registry->all()[0]->title);
    }

    public function test_a_user_sees_apps_without_a_permission_and_apps_whose_permission_they_hold(): void
    {
        $registry = new SideAppRegistry;
        $registry->register($this->app('calendar', 10, 'calendar.view'));
        $registry->register($this->app('timer', 20));
        $registry->register($this->app('reports', 30, 'reports.view'));

        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('currentUserCan')->willReturnCallback(fn (string $permission): bool => $permission === 'calendar.view');

        $ids = array_map(fn (SideApp $app): string => $app->id, $registry->visibleToCurrentUser($permissions));

        $this->assertSame(['calendar', 'timer'], $ids);
    }

    public function test_an_app_can_decide_for_itself_whether_it_shows(): void
    {
        $isSetUp = false;
        $registry = new SideAppRegistry;
        $registry->register(new SideApp(id: 'assistant', title: 'Assistant', icon: '/images/assistant.png', endpoint: 'assistant/sideApp/get', visibleWhen: function () use (&$isSetUp): bool {
            return $isSetUp;
        }));
        $permissions = $this->createMock(PermissionService::class);

        $this->assertCount(0, $registry->visibleToCurrentUser($permissions));

        $isSetUp = true;
        $this->assertCount(1, $registry->visibleToCurrentUser($permissions));
    }

    public function test_an_id_that_could_break_out_of_markup_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->app('notes" onclick="x');
    }

    public function test_the_id_saved_for_a_closed_panel_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->app('Closed');
    }
}

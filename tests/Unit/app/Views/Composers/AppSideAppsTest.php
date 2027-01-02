<?php

namespace Unit\app\Views\Composers;

use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Configuration\DefaultConfig;
use Leantime\Core\Configuration\Environment;
use Leantime\Core\Http\TrustedAppUrl;
use Leantime\Core\UI\SideApps\SideApp;
use Leantime\Core\UI\SideApps\SideAppRegistry;
use Leantime\Core\UI\Theme;
use Leantime\Core\UI\UiState;
use Leantime\Domain\Menu\Repositories\Menu;
use Leantime\Domain\Plugins\Services\Registration;
use Leantime\Views\Composers\App;
use Unit\TestCase;

/**
 * What the layout gets for the app rail: the apps a person may see, the one they left open and its width.
 */
class AppSideAppsTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /**
     * @param  array<string, string>  $saved
     * @return array<string, mixed>
     */
    private function viewData(array $saved, bool $signedIn = true, bool $isOn = true): array
    {
        session()->forget('userdata');
        if ($signedIn) {
            session(['userdata' => ['id' => 1, 'role' => 'editor']]);
        }

        $registry = new SideAppRegistry;
        $registry->register(new SideApp(id: 'Notes', title: 'Notes', icon: 'fa fa-note', endpoint: 'notes/sideApp/get'));
        $registry->register(new SideApp(id: 'secret', title: 'Secret', icon: 'fa fa-key', endpoint: 'secret/sideApp/get', permission: 'secret.view'));

        $composer = (new \ReflectionClass(App::class))->newInstanceWithoutConstructor();
        $composer->init(
            $this->make(Menu::class, ['getSubmenuState' => 'open', 'getSectionMenuType' => 'project']),
            $this->make(Theme::class, ['getBackgroundImage' => '']),
            $this->make(TrustedAppUrl::class, ['adminWarning' => null]),
            $registry,
            $this->make(PermissionService::class, ['currentUserCan' => false]),
            $this->make(UiState::class, ['get' => fn (string $name, ?string $default = null) => $saved[$name] ?? $default]),
            $this->make(Environment::class, ['get' => fn (string $key, mixed $default = null) => $key === 'sideApps' ? $isOn : $default]),
        );

        return $composer->with();
    }

    public function test_the_app_left_open_opens_again(): void
    {
        $this->assertSame('Notes', $this->viewData(['sideApps.open' => 'notes'])['openSideApp']->id);
        $this->assertNull($this->viewData(['sideApps.open' => 'closed'])['openSideApp']);
    }

    public function test_an_app_the_person_may_not_see_is_neither_listed_nor_open(): void
    {
        $data = $this->viewData(['sideApps.open' => 'secret']);

        $this->assertSame(['Notes'], array_map(fn (SideApp $app): string => $app->id, $data['sideApps']));
        $this->assertNull($data['openSideApp']);
    }

    public function test_there_is_no_rail_when_signed_out(): void
    {
        $this->assertSame([], $this->viewData([], signedIn: false)['sideApps']);
    }

    public function test_there_is_no_rail_and_no_open_app_while_it_is_switched_off(): void
    {
        $data = $this->viewData(['sideApps.open' => 'notes'], isOn: false);

        $this->assertSame([], $data['sideApps']);
        $this->assertNull($data['openSideApp']);
        $this->assertFalse((new DefaultConfig)->sideApps, 'Off unless someone turns it on.');
    }

    public function test_a_saved_width_stays_within_the_limits(): void
    {
        $this->assertSame(360, $this->viewData([])['sideAppWidth']);
        $this->assertSame(500, $this->viewData(['sideApps.width' => '500'])['sideAppWidth']);
        $this->assertSame(280, $this->viewData(['sideApps.width' => '20'])['sideAppWidth']);
        $this->assertSame(720, $this->viewData(['sideApps.width' => '9000'])['sideAppWidth']);
    }

    public function test_a_plugin_registers_an_app_under_its_own_id(): void
    {
        $registry = new SideAppRegistry;
        app()->instance(SideAppRegistry::class, $registry);

        (new Registration('MyPlugin'))->registerSideApp(['title' => 'My app', 'endpoint' => 'myPlugin/sideApp/get', 'order' => 5]);

        [$app] = $registry->all();
        $this->assertSame(['MyPlugin', 'My app', 'myPlugin/sideApp/get', 5], [$app->id, $app->title, $app->endpoint, $app->order]);
    }
}

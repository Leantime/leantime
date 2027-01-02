<?php

namespace Leantime\Views\Composers;

use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Support\Facades\Log;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Configuration\Environment;
use Leantime\Core\Controller\Frontcontroller as FrontcontrollerCore;
use Leantime\Core\Events\DispatchesEvents;
use Leantime\Core\Http\TrustedAppUrl;
use Leantime\Core\UI\Composer;
use Leantime\Core\UI\SideApps\SideApp;
use Leantime\Core\UI\SideApps\SideAppRegistry;
use Leantime\Core\UI\Theme;
use Leantime\Core\UI\UiState;
use Leantime\Domain\Menu\Repositories\Menu;

class App extends Composer
{
    use DispatchesEvents;

    public static array $views = [
        'global::layouts.app',
    ];

    private Menu $menuRepo;

    private Theme $themeCore;

    private TrustedAppUrl $trustedAppUrl;

    private SideAppRegistry $sideApps;

    private PermissionService $permissions;

    private UiState $uiState;

    private Environment $config;

    /** Panel width in px when the user never resized it, and the range a saved width is kept in. */
    private const SIDE_APP_DEFAULT_WIDTH = 360;

    public const SIDE_APP_MIN_WIDTH = 280;

    public const SIDE_APP_MAX_WIDTH = 720;

    public function init(
        Menu $menuRepo,
        Theme $themeCore,
        TrustedAppUrl $trustedAppUrl,
        SideAppRegistry $sideApps,
        PermissionService $permissions,
        UiState $uiState,
        Environment $config,
    ): void {
        $this->menuRepo = $menuRepo;
        $this->themeCore = $themeCore;
        $this->trustedAppUrl = $trustedAppUrl;
        $this->sideApps = $sideApps;
        $this->permissions = $permissions;
        $this->uiState = $uiState;
        $this->config = $config;
    }

    /**
     * @throws BindingResolutionException
     */
    public function with(): array
    {
        // These needs to live in the main app since the menu open or closed changes the entire html layout
        if (session()->exists('userdata')) {
            session(['menuState' => $this->menuRepo->getSubmenuState('mainMenu') ?: 'open']);
        }

        $menuType = $this->menuRepo->getSectionMenuType(FrontcontrollerCore::getCurrentRoute(), 'project');

        $announcement = null;
        $announcement = self::dispatch_filter('appAnnouncement', $announcement);

        $sideApps = $this->visibleSideApps();

        return [
            'sideApps' => $sideApps,
            'openSideApp' => $this->openSideApp($sideApps),
            'sideAppWidth' => $this->sideAppWidth(),
            'module' => strtolower(FrontcontrollerCore::getModuleName()),
            'section' => $menuType,
            'appAnnouncement' => $announcement,
            'appUrlWarning' => $this->appUrlWarning(),
            'themeBgUrl' => $this->themeCore->getBackgroundImage(),
        ];
    }

    /**
     * The rail apps the signed-in user may see. Empty when signed out and while LEAN_SIDE_APPS is off
     * (no rail is rendered then).
     *
     * @return array<int, SideApp>
     */
    private function visibleSideApps(): array
    {
        if (! session()->exists('userdata') || ! $this->config->get('sideApps', false)) {
            return [];
        }

        return $this->sideApps->visibleToCurrentUser($this->permissions);
    }

    /**
     * The app the user left open, so the panel renders open without a jump after page load.
     *
     * @param  array<int, SideApp>  $sideApps  The apps the user may see.
     */
    private function openSideApp(array $sideApps): ?SideApp
    {
        $openId = strtolower((string) $this->uiState->get('sideApps.open', ''));

        foreach ($sideApps as $sideApp) {
            if (strtolower($sideApp->id) === $openId) {
                return $sideApp;
            }
        }

        return null;
    }

    /**
     * The panel width the user dragged it to, in px.
     */
    private function sideAppWidth(): int
    {
        $savedWidth = (int) $this->uiState->get('sideApps.width', (string) self::SIDE_APP_DEFAULT_WIDTH);

        return max(self::SIDE_APP_MIN_WIDTH, min(self::SIDE_APP_MAX_WIDTH, $savedWidth));
    }

    /**
     * Warning for owners/admins when email links have no trusted app URL, or when the recorded
     * URL differs from the host they are using right now. Null when nothing needs saying.
     */
    private function appUrlWarning(): ?string
    {
        if (! session()->exists('userdata')) {
            return null;
        }

        try {
            $warning = $this->trustedAppUrl->adminWarning(session('userdata.role'), request());

            if ($warning === TrustedAppUrl::WARNING_MISSING) {
                return __('text.app_url_missing_warning');
            }

            if ($warning === TrustedAppUrl::WARNING_MISMATCH) {
                return sprintf(
                    __('text.app_url_mismatch_warning'),
                    $this->trustedAppUrl->get(),
                    TrustedAppUrl::urlFromRequest(request())
                );
            }
        } catch (\Throwable $e) {
            Log::warning('Could not check the application URL: '.$e->getMessage());
        }

        return null;
    }
}

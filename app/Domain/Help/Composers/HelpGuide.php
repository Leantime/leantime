<?php

namespace Leantime\Domain\Help\Composers;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Leantime\Core\Controller\Composer;
use Leantime\Core\Controller\Frontcontroller as FrontcontrollerCore;
use Leantime\Domain\Auth\Services\Auth;
use Leantime\Domain\Help\Services\Helper;
use Leantime\Domain\Help\Services\HelpGuide as HelpGuideService;
use Leantime\Domain\Help\Services\OnboardingProgress;

/**
 * The help guide in the bottom-right corner of every app page (see the HelpGuide service).
 */
class HelpGuide extends Composer
{
    private HelpGuideService $guide;

    private Helper $helper;

    private Auth $authService;

    public static array $views = [
        'help::partials.helpGuide',
    ];

    public function init(HelpGuideService $guide, Helper $helper, Auth $authService): void
    {
        $this->guide = $guide;
        $this->helper = $helper;
        $this->authService = $authService;
    }

    public function with(): array
    {
        $userId = (int) $this->authService->getUserId();

        // Like the first-login pop-up: nothing in the test environment, nothing when signed out.
        if (! HelpGuideService::enabled() || $userId <= 0 || app()->environment('testing')) {
            return ['guide' => null];
        }

        // On every page, so a problem in it (or in a plugin's part of it) only leaves the guide out.
        try {
            $route = (string) FrontcontrollerCore::getCurrentRoute();

            // New here: the first login isn't finished and the account is new, also for a teammate
            // invited long after the owner started.
            $firstLogin = $this->helper->isFirstLogin($userId)
                && app(OnboardingProgress::class)->isNewUser($userId, CarbonImmutable::now('UTC'));

            $guide = $this->guide->forPage($userId, $route, $firstLogin);
            // Plugin tabs are rendered here, so one that fails is caught too.
            foreach ($guide['sections']['tabs'] as $i => $tab) {
                $guide['sections']['tabs'][$i]['html'] = view()->exists($tab['view']) ? view($tab['view'])->render() : '';
            }

            return ['guide' => $guide];
        } catch (\Throwable $e) {
            Log::error('Help guide: left out of the page: '.$e->getMessage());

            return ['guide' => null];
        }
    }
}

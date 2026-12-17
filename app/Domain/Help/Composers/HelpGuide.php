<?php

namespace Leantime\Domain\Help\Composers;

use Leantime\Core\Controller\Composer;
use Leantime\Core\Controller\Frontcontroller as FrontcontrollerCore;
use Leantime\Domain\Auth\Services\Auth;
use Leantime\Domain\Help\Services\Helper;
use Leantime\Domain\Help\Services\HelpGuide as HelpGuideService;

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
        if ($userId <= 0 || app()->environment('testing')) {
            return ['guide' => null];
        }

        $route = (string) FrontcontrollerCore::getCurrentRoute();

        return [
            'guide' => $this->guide->forPage($userId, $route, $this->helper->isFirstLoginPending($userId)),
        ];
    }
}

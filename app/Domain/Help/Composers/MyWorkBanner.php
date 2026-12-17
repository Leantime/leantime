<?php

namespace Leantime\Domain\Help\Composers;

use Leantime\Core\Controller\Composer;
use Leantime\Domain\Auth\Services\Auth;
use Leantime\Domain\Help\Services\MyWorkBanner as MyWorkBannerService;

/**
 * Decides whether My Work shows the intro banner. Read-only: the page counts the visit with
 * JSON-RPC once it has loaded.
 */
class MyWorkBanner extends Composer
{
    private MyWorkBannerService $bannerService;

    private Auth $authService;

    public static array $views = [
        'help::partials.myWorkBanner',
    ];

    public function init(MyWorkBannerService $bannerService, Auth $authService): void
    {
        $this->bannerService = $bannerService;
        $this->authService = $authService;
    }

    public function with(): array
    {
        return [
            'showMyWorkBanner' => $this->bannerService->shouldShowFor((int) $this->authService->getUserId()),
        ];
    }
}

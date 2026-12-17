<?php

namespace Leantime\Domain\Help\Composers;

use Leantime\Core\Controller\Composer;
use Leantime\Domain\Auth\Services\Auth;
use Leantime\Domain\Help\Services\Helper;

/**
 * Opens the first-login pop-up on page load until the user finishes it.
 *
 * Per-page helper pop-ups are gone: My Work shows a short banner instead (see the MyWorkBanner
 * composer) and the menu tour is opt-in.
 */
class Helpermodal extends Composer
{
    private Helper $helperService;

    private Auth $authService;

    public static array $views = [
        'help::helpermodal',
    ];

    public function init(
        Helper $helperService,
        Auth $authService
    ): void {
        $this->helperService = $helperService;
        $this->authService = $authService;
    }

    public function with(): array
    {
        // Don't show modals in test environment
        if (app()->environment('testing')) {
            return ['isFirstLogin' => false];
        }

        return [
            'isFirstLogin' => $this->helperService->isFirstLoginPending((int) $this->authService->getUserId()),
        ];
    }
}

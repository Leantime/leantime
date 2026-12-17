<?php

namespace Leantime\Domain\Help\Composers;

use Leantime\Core\Controller\Composer;
use Leantime\Domain\Help\Services\OnboardingProgress;

/**
 * Data for the onboarding progress line on My Work (help::partials.onboardingLine).
 */
class OnboardingLine extends Composer
{
    public static array $views = [
        'help::partials.onboardingLine',
    ];

    private OnboardingProgress $progress;

    public function init(OnboardingProgress $progress): void
    {
        $this->progress = $progress;
    }

    protected function with(): array
    {
        $userId = session('userdata.id');

        return [
            'onboardingLine' => is_numeric($userId) ? $this->progress->forUser((int) $userId) : null,
        ];
    }
}

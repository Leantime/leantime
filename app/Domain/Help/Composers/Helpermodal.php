<?php

namespace Leantime\Domain\Help\Composers;

use Leantime\Core\Controller\Composer;

/**
 * The first-login pop-up. It no longer opens by itself: the help guide took its place (HelpGuide).
 */
class Helpermodal extends Composer
{
    public static array $views = [
        'help::helpermodal',
    ];

    public function with(): array
    {
        return ['isFirstLogin' => false];
    }
}

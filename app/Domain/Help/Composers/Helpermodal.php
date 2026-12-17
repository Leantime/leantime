<?php

namespace Leantime\Domain\Help\Composers;

use Leantime\Core\Controller\Composer;

/**
 * The first-login pop-up no longer opens by itself: on a new account's first visit to My Work
 * the help guide opens on its checklist and an arrow points at the + in My ToDos instead (see the
 * HelpGuide service). Closing the arrow or adding a to-do finishes the first login. The pop-up's
 * route (/help/firstLogin) still works.
 *
 * Per-page helper pop-ups are gone too: the help guide in the corner holds page help, and its
 * tours only start from "Show me around".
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

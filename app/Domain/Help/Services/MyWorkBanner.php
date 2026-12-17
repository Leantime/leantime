<?php

namespace Leantime\Domain\Help\Services;

use Leantime\Core\UI\UiState;

/**
 * The short intro banner at the top of My Work.
 *
 * It replaces the per-page helper pop-ups. It shows on the user's first few visits to My Work,
 * never on the page load that opens the first-login pop-up, and never again once the user closes
 * it ("×") or finishes the menu tour. Its link starts the menu tour, which is opt-in only.
 *
 * Both values are per user and persistent (Core UiState, zp_settings
 * "usersetting.{userId}.ui.{name}"). They always belong to the signed-in user, so the JSON-RPC
 * methods below can only change the caller's own banner.
 */
class MyWorkBanner
{
    /** How many visits to My Work show the banner. */
    public const MAX_VISITS = 3;

    /** UiState name: how many visits to My Work showed the banner so far. */
    public const VISITS_STATE = 'help-mywork-banner-visits';

    /** UiState name: "1" once the user closed the banner or finished the menu tour. */
    public const HIDDEN_STATE = 'help-mywork-banner-hidden';

    public function __construct(
        private UiState $uiState,
        private Helper $helper
    ) {}

    /**
     * The rule, without storage: show while the user has seen it fewer than MAX_VISITS times,
     * has not hidden it, and is not looking at the first-login pop-up.
     *
     * @param  int  $visits  Visits that already showed the banner.
     * @param  bool  $hidden  The user closed it or finished the tour.
     * @param  bool  $firstLoginPending  The first-login pop-up opens on this page load.
     */
    public static function shouldShow(int $visits, bool $hidden, bool $firstLoginPending): bool
    {
        return ! $firstLoginPending
            && ! $hidden
            && $visits < self::MAX_VISITS;
    }

    /**
     * Whether My Work shows the banner to this user on this page load. Read-only: the visit is
     * counted by recordVisit() once the page has loaded.
     *
     * @param  int  $userId  The signed-in user.
     */
    public function shouldShowFor(int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }

        return self::shouldShow(
            $this->visits(),
            $this->isHidden(),
            $this->helper->isFirstLoginPending($userId)
        );
    }

    /**
     * Visits to My Work that showed the banner so far.
     */
    public function visits(): int
    {
        $stored = $this->uiState->get(self::VISITS_STATE, '0');

        return is_numeric($stored) ? max(0, (int) $stored) : 0;
    }

    /**
     * Whether the user closed the banner or finished the menu tour.
     */
    public function isHidden(): bool
    {
        return $this->uiState->get(self::HIDDEN_STATE, '0') === '1';
    }

    /**
     * Counts one visit to My Work that showed the banner. Called by the page once per full page
     * load (not on in-place refreshes). Stops counting at MAX_VISITS.
     *
     * @return int The new number of visits.
     *
     * @api
     */
    public function recordVisit(): int
    {
        $visits = min(self::MAX_VISITS, $this->visits() + 1);
        $this->uiState->set(self::VISITS_STATE, (string) $visits);

        return $visits;
    }

    /**
     * Hides the banner for good: the user pressed "×" or finished the menu tour.
     *
     * @api
     */
    public function hide(): bool
    {
        $this->uiState->set(self::HIDDEN_STATE, '1');

        return true;
    }
}

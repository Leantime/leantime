<?php

namespace Leantime\Core\Auth;

use Illuminate\Contracts\Session\Session;
use Leantime\Domain\Setting\Repositories\Setting as SettingRepository;

/**
 * Signs people out of the web app after a time without activity, when the company switched it on.
 *
 * The session remembers when the person was last active. Only opening a page and the heartbeat
 * that idleTimeout.js sends after real input (mouse, keyboard, touch) count as activity: background
 * requests such as polling widgets are checked, but never keep a session alive.
 * {@see \Leantime\Core\Middleware\AuthenticateSession} enforces it, so it also holds when the
 * browser doesn't run the script. API keys and access tokens have no web session and aren't affected.
 */
class IdleTimeout
{
    /** Company setting: minutes without activity, 0 or missing for off. */
    public const SETTING = 'companysettings.idleTimeoutMinutes';

    /** Session key: unix time of the last activity. */
    public const SESSION_KEY = 'lastActivityAt';

    /** The choices in minutes, besides 0 (off). */
    public const OPTIONS = [10, 15, 20, 30, 60, 120, 240, 480];

    public function __construct(
        private readonly SettingRepository $settingsRepo,
    ) {}

    /**
     * Minutes without activity after which a session ends, or 0 when switched off.
     */
    public function minutes(): int
    {
        $minutes = (int) $this->settingsRepo->getSetting(self::SETTING);

        return in_array($minutes, self::OPTIONS, true) ? $minutes : 0;
    }

    /**
     * Whether the session has been without activity for too long. A session that has no activity
     * time yet (new, or older than the setting) starts counting now.
     */
    public function hasExpired(Session $session): bool
    {
        $minutes = $this->minutes();

        if ($minutes === 0) {
            // Otherwise a later switch-on would judge sessions by an outdated time.
            if ($session->has(self::SESSION_KEY)) {
                $session->forget(self::SESSION_KEY);
            }

            return false;
        }

        if (! $session->has(self::SESSION_KEY)) {
            $this->recordActivity($session);

            return false;
        }

        return time() - (int) $session->get(self::SESSION_KEY) >= $minutes * 60;
    }

    /**
     * Seconds since the last activity, 0 when none is recorded.
     */
    public function idleSeconds(Session $session): int
    {
        return $session->has(self::SESSION_KEY) ? max(0, time() - (int) $session->get(self::SESSION_KEY)) : 0;
    }

    /**
     * Start the idle time over. Does nothing when the timeout is switched off.
     */
    public function recordActivity(Session $session): void
    {
        if ($this->minutes() > 0) {
            $session->put(self::SESSION_KEY, time());
        }
    }
}

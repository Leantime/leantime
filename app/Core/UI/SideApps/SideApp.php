<?php

namespace Leantime\Core\UI\SideApps;

/**
 * A small app that opens in the panel on the right edge of the screen (calendar, notes, a timer,
 * an assistant …). Its icon sits on the rail next to the page content on every screen.
 *
 * An app is an ordinary htmx fragment: {@see $endpoint} renders its body. The panel is rebuilt on
 * every full page load, so an app has to restore itself from the server (or localStorage) each
 * time it is rendered; it can't keep state in memory across pages.
 */
final class SideApp
{
    /**
     * @param  string  $id  Unique id (letters, digits, dash, underscore). "closed" is reserved.
     * @param  string  $title  Language key (or plain text) for the tooltip and the panel header.
     * @param  string  $icon  Font Awesome classes for the rail button, or the path of an image (starts with "/").
     * @param  string  $endpoint  Route after /hx/ that renders the app body, e.g. "calendar/sideApp/get".
     * @param  int  $order  Position on the rail, lowest first.
     * @param  string|null  $permission  `domain.action` permission needed to see the app. Null = every signed-in user.
     * @param  array<int, string>  $refreshOn  Client events that re-fetch the body while it is open:
     *                                         EmitsClientEvent class names or raw event names.
     * @param  string|null  $href  Path of the app's full page, shown as "open" link in the panel header.
     * @param  \Closure(): bool|null  $visibleWhen  Asked on every page load, for apps that depend on more than a
     *                                              permission (e.g. an assistant that needs a model set up first).
     */
    public function __construct(
        public readonly string $id,
        public readonly string $title,
        public readonly string $icon,
        public readonly string $endpoint,
        public readonly int $order = 100,
        public readonly ?string $permission = null,
        public readonly array $refreshOn = [],
        public readonly ?string $href = null,
        public readonly ?\Closure $visibleWhen = null,
    ) {
        if (preg_match('/^[A-Za-z0-9_-]+$/', $id) !== 1) {
            throw new \InvalidArgumentException('A side app id may only contain letters, digits, dashes and underscores: '.$id);
        }

        // Saved in place of an app's id while the panel is closed (sideApps.js).
        if (strtolower($id) === 'closed') {
            throw new \InvalidArgumentException('"closed" is reserved and can\'t be used as a side app id.');
        }
    }

    /**
     * Whether the icon is an image (a path) instead of Font Awesome classes.
     */
    public function hasImageIcon(): bool
    {
        return str_starts_with($this->icon, '/');
    }
}

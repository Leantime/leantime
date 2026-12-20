<?php

namespace Leantime\Core\UI;

use Illuminate\Contracts\Support\Htmlable;

/**
 * The browser tab title of the current page: "<page name> · <project name> · <site name>".
 *
 * The page name comes from the first layout.page-header on the page: its `title` prop, else the
 * parent crumb (or subject) of the subjectSwitcher in its switcher slot, else its heading text.
 * Once a header named the page, later headers (a dialog, a widget) do not replace it. A page
 * without a visible header uses a `visuallyHidden` page header. The header section
 * (sections.header) builds the full title after the page content rendered.
 *
 * The page name is kept as plain text; build() does not decode or strip it again.
 */
class PageTitle
{
    public const SEPARATOR = ' · ';

    public const DEFAULT_SITE_NAME = 'Leantime';

    private string $name = '';

    /** A page header named the page. */
    private bool $claimed = false;

    /**
     * Set the page name (plain text), replacing any name before.
     */
    public function set(?string $name): void
    {
        $this->name = self::squish($name);
        $this->claimed = $this->name !== '';
    }

    /**
     * Offered by a subjectSwitcher: plain text, or an Htmlable holding markup. It only sticks
     * while no page header has named the page; its header's explicit `title` still wins.
     */
    public function offer(mixed $name): void
    {
        if ($this->claimed || $this->name !== '') {
            return;
        }

        $this->name = $name instanceof Htmlable ? self::clean($name->toHtml()) : self::squish((string) $name);
    }

    /**
     * Claimed by a page header: its explicit plain-text `title`, else the name its switcher
     * offered, else its heading (HTML). The first header that names the page keeps it.
     */
    public function claim(?string $headingHtml, ?string $title = null): void
    {
        if ($this->claimed) {
            return;
        }

        if (self::squish($title) !== '') {
            $this->name = self::squish($title);
        } elseif ($this->name === '') {
            $this->name = self::clean($headingHtml);
        }

        $this->claimed = $this->name !== '';
    }

    /**
     * The page name as plain text ('' when none was set).
     */
    public function name(): string
    {
        return $this->name;
    }

    /**
     * Turn heading HTML (markup and entities) into one line of plain text.
     */
    public static function clean(?string $html): string
    {
        return self::squish(html_entity_decode(strip_tags((string) $html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * Collapse whitespace in plain text to single spaces.
     */
    public static function squish(?string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) $text));
    }

    /**
     * Build the full title from the plain-text page name. Project and site names come from
     * storage and may hold entities, which are decoded once. The project is left out when it is
     * empty or the page name already says it ("Project: Spring menu launch"); an empty site
     * name falls back to "Leantime".
     */
    public static function build(?string $pageName, ?string $projectName, ?string $siteName): string
    {
        $page = self::squish($pageName);
        $project = self::squish(html_entity_decode((string) $projectName, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $site = self::squish(html_entity_decode((string) $siteName, ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        $parts = [];

        if ($page !== '') {
            $parts[] = $page;
        }

        if ($project !== '' && mb_stripos($page, $project) === false) {
            $parts[] = $project;
        }

        $parts[] = $site !== '' ? $site : self::DEFAULT_SITE_NAME;

        return implode(self::SEPARATOR, $parts);
    }
}

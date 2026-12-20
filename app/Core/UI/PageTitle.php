<?php

namespace Leantime\Core\UI;

/**
 * The browser tab title of the current page: "<page name> · <project name> · <site name>".
 *
 * The page name comes from the page header (layout.page-header, or the subjectSwitcher inside
 * it): the first one offered on a page wins, so a header inside a dialog or a widget rendered
 * later does not replace it. A page without a visible header uses a layout.page-header with
 * class="sr-only", which keeps its <h1> for screen readers. The header section
 * (sections.header) builds the full title after the page content rendered.
 */
class PageTitle
{
    public const SEPARATOR = ' · ';

    public const DEFAULT_SITE_NAME = 'Leantime';

    private string $name = '';

    /**
     * Set the page name, replacing any name offered before.
     */
    public function set(?string $name): void
    {
        $this->name = self::clean($name);
    }

    /**
     * Offer a page name. Used by page headers: it only sticks when no name is set yet.
     */
    public function offer(?string $name): void
    {
        if ($this->name === '') {
            $this->set($name);
        }
    }

    /**
     * The page name ('' when none was set).
     */
    public function name(): string
    {
        return $this->name;
    }

    /**
     * Turn a heading (which may hold markup and entities) into one line of plain text.
     */
    public static function clean(?string $text): string
    {
        return self::plain(strip_tags((string) $text));
    }

    /**
     * One line of plain text from a name that is text already (a project or site name): decode
     * entities and collapse whitespace, but keep characters such as "<".
     */
    public static function plain(?string $text): string
    {
        $text = html_entity_decode((string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * Build the full title. The project is left out when it is empty or the page name already
     * says it ("Project: Spring menu launch"); an empty site name falls back to "Leantime".
     */
    public static function build(?string $pageName, ?string $projectName, ?string $siteName): string
    {
        $page = self::clean($pageName);
        $project = self::plain($projectName);
        $site = self::plain($siteName);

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

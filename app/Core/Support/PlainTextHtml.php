<?php

declare(strict_types=1);

namespace Leantime\Core\Support;

/**
 * Turns plain text from an AI assistant or another API client into the HTML Leantime stores for
 * descriptions and comments, so line breaks survive.
 *
 * Leantime shows descriptions and comments as HTML, where a plain line break collapses into a
 * space: "Agenda\n- budget\n- hiring" would show as one run-on line. Text that already contains
 * HTML tags is returned unchanged.
 */
final class PlainTextHtml
{
    /**
     * HTML for $text: blank lines start a new paragraph, single line breaks become <br>, and
     * consecutive lines starting with "- ", "* " or "• " become a bulleted list.
     *
     * @param  string  $text  Plain text, or HTML (returned as is).
     * @return string The HTML. Special characters in plain text are escaped.
     */
    public static function fromText(string $text): string
    {
        if (trim($text) === '' || self::isHtml($text)) {
            return $text;
        }

        $text = str_replace(["\r\n", "\r"], "\n", trim($text));
        $html = [];

        foreach (preg_split("/\n[ \t]*\n+/", $text) ?: [] as $block) {
            $lines = [];
            $items = [];

            foreach (explode("\n", $block) as $line) {
                if (preg_match('/^\s*(?:[-*•])\s+(.*)$/u', $line, $match) === 1) {
                    $items[] = '<li>'.self::escape(trim($match[1])).'</li>';

                    continue;
                }

                if ($items !== []) {
                    self::flush($html, $lines, $items);
                }

                $lines[] = self::escape(rtrim($line));
            }

            self::flush($html, $lines, $items);
        }

        return implode('', $html);
    }

    /** Whether $text already contains HTML tags. */
    public static function isHtml(string $text): bool
    {
        return preg_match('/<\/?[a-z][a-z0-9]*(\s[^>]*)?\/?>/i', $text) === 1;
    }

    /**
     * Flushes the pending lines as a paragraph, then the pending items as a list.
     *
     * @param  list<string>  $html  The output so far.
     * @param  list<string>  $lines  Pending paragraph lines (emptied).
     * @param  list<string>  $items  Pending list items (emptied).
     */
    private static function flush(array &$html, array &$lines, array &$items): void
    {
        $lines = array_values(array_filter($lines, fn ($line) => $line !== ''));

        if ($lines !== []) {
            $html[] = '<p>'.implode('<br>', $lines).'</p>';
        }

        if ($items !== []) {
            $html[] = '<ul>'.implode('', $items).'</ul>';
        }

        $lines = [];
        $items = [];
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}

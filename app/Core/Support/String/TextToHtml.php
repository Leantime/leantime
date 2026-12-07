<?php

namespace Leantime\Core\Support\String;

use Illuminate\Support\Str;

/**
 * Str::textToHtml(): plain text from an AI assistant or another API client becomes the HTML
 * Leantime stores for descriptions and comments, so line breaks and lists survive. Leantime
 * shows these as HTML, where a plain line break collapses into a space.
 */
class TextToHtml
{
    /**
     * Converts plain text with Laravel's Markdown converter (CommonMark): blank lines start a
     * paragraph, single line breaks become <br>, "- " / "* " / "• " lines a list. Typed HTML is
     * escaped and unsafe links are dropped. Text that already contains HTML (from the editor) or
     * is empty is returned unchanged.
     *
     * @return \Closure(?string): string
     */
    public function textToHtml()
    {
        return function (?string $text): string {
            $text = (string) $text;

            if (trim($text) === '' || preg_match('/<\/?[a-z][a-z0-9]*(\s[^>]*)?\/?>/i', $text) === 1) {
                return $text;
            }

            $text = str_replace(["\r\n", "\r"], "\n", trim($text));
            // "•" isn't a Markdown bullet; assistants and phones use it.
            $text = (string) preg_replace('/^(\s*)•\s+/mu', '$1- ', $text);

            return trim(Str::markdown($text, [
                'html_input' => 'escape',
                'allow_unsafe_links' => false,
                'renderer' => ['soft_break' => '<br>'],
            ]));
        };
    }
}

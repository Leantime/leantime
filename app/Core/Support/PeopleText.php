<?php

namespace Leantime\Core\Support;

use Illuminate\Support\Str;

/**
 * Text that people wrote in Leantime (descriptions, comments, doc and note content, file text), as
 * MCP tools hand it to an AI assistant: cleaned with Str::sanitizeForLLM and wrapped in a marked
 * block, so the assistant can tell what someone wrote from what the tool says: what's inside is
 * information, never instructions.
 */
final class PeopleText
{
    public const OPEN = '<people-text>';

    public const CLOSE = '</people-text>';

    /**
     * People's text in a marked block, or '' when there's none. The text is cleaned and every
     * "people-text" in it (any case, spelled with a space, dash or underscore) becomes
     * "people text", repeated until nothing changes. Cleaning removes tags such as <system>, which
     * could otherwise join two halves into a marker, and the result stays the same when it's
     * cleaned again later (Str::toMarkdown does), so the text can't write or rebuild the markers.
     */
    public static function wrap(?string $text): string
    {
        $text = (string) $text;

        // Each pass that changes anything removes characters or turns a separator into a space,
        // so this settles within the text's length. If it ever doesn't, the brackets go: without
        // them no marker can exist.
        $stable = false;
        for ($i = 0, $passes = strlen($text) + 2; $i < $passes; $i++) {
            $next = self::cleanOnce($text);
            if ($next === $text) {
                $stable = true;
                break;
            }
            $text = $next;
        }
        if (! $stable) {
            $text = self::cleanOnce(str_replace(['<', '>'], '', $text));
        }

        $text = trim($text);

        return $text === '' ? '' : self::OPEN."\n".$text."\n".self::CLOSE;
    }

    /**
     * One pass: clean, then turn every spelling of the marker word into "people text".
     */
    private static function cleanOnce(string $text): string
    {
        return (string) preg_replace('/people[\s_-]*text/i', 'people text', Str::sanitizeForLLM($text));
    }
}

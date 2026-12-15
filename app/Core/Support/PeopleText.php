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
     * People's text in a marked block, or '' when there's none. Every "people-text" in the text,
     * in any case or spelling with a space, dash or underscore, becomes "people text" first, so the
     * text can't write or rebuild the block's markers; then it's cleaned.
     */
    public static function wrap(?string $text): string
    {
        $text = (string) preg_replace('/people[\s_-]*text/i', 'people text', (string) $text);
        $text = trim(Str::sanitizeForLLM($text));

        return $text === '' ? '' : self::OPEN."\n".$text."\n".self::CLOSE;
    }
}

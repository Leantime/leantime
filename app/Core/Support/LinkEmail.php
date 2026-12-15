<?php

namespace Leantime\Core\Support;

/**
 * An email whose job is one link: a label above the greeting, a short intro, one large filled
 * button, then fine print: the link written out in small text for mail apps that strip buttons,
 * and optional closing lines (who it was sent to, what to do if you didn't ask for it) below a
 * faint line. The action always outweighs the fine print. Used by the account emails (invite,
 * password reset, the Cloud sign-up email).
 *
 * Its colors follow the summary emails, and the button is a table cell with bgcolor so mail apps
 * in dark mode keep it. It's written into the shared email frame ({@see \Leantime\Core\Mailer}),
 * which keeps the workspace logo.
 *
 * Every value is escaped here. HTML stays on single lines: the mailer turns newlines into line
 * breaks. The plain-text part carries the same words and the link.
 */
class LinkEmail
{
    private const TEXT = '#202124';

    private const META = '#5f6368';

    private const BLUE = '#006d9f';

    private const RULE = '#e3e5e8';

    /**
     * @param  string  $label  Small heading above the greeting ("Your Leantime account").
     * @param  string  $greeting  The greeting line ("Hi,"), plain text.
     * @param  string  $intro  What happened and what to do, plain text.
     * @param  string  $button  The button's words.
     * @param  string  $link  Where the button and the written-out link lead.
     * @param  string  $copyLink  The line above the written-out link.
     * @param  array<int, string>  $closing  Plain-text lines after the link, in order.
     * @param  string  $preview  The line inbox lists show next to the subject. Hidden in the email
     *                           itself; without it they show the label and greeting.
     * @return array{headline: string, html: string, text: string}
     */
    public static function build(string $label, string $greeting, string $intro, string $button, string $link, string $copyLink, array $closing = [], string $preview = ''): array
    {
        $headline = ($preview !== '' ? self::previewLine($preview) : '')
            .'<span style="display: block; margin-bottom: 2px; font-size: 13px; font-weight: bold; color: '.self::BLUE.';">'.self::escape($label).'</span>'
            .self::escape(trim($greeting));

        // The action leads: the intro and a large filled button. Everything after it is fine
        // print (small, grey, below a faint line), so it never outweighs the one thing to do.
        $html = '<p style="margin: 2px 0 18px; font-size: 17px; line-height: 1.5; color: '.self::TEXT.';">'.self::escape($intro).'</p>'
            .'<table role="presentation" cellpadding="0" cellspacing="0" style="border-collapse: separate; margin: 0 0 18px;"><tr>'
            .'<td bgcolor="'.self::BLUE.'" style="background-color: '.self::BLUE.'; border-radius: 6px;">'
            .'<a href="'.self::escape($link).'" style="display: inline-block; padding: 13px 24px; border-radius: 6px; color: #ffffff; text-decoration: none; font-weight: bold; font-size: 17px; line-height: 1.3;">'.self::escape($button).'</a>'
            .'</td></tr></table>'
            .'<p style="margin: 0 0 22px; font-size: 13px; line-height: 1.5; color: '.self::META.';">'
            .self::escape($copyLink).'<br />'
            .'<a href="'.self::escape($link).'" style="color: '.self::META.'; word-break: break-all;">'.self::escape($link).'</a></p>';
        if ($closing !== []) {
            $html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="width: 100%; border-collapse: collapse; border-top: 1px solid '.self::RULE.';"><tr><td style="padding-top: 12px;">';
            foreach ($closing as $line) {
                $html .= '<p style="margin: 0 0 6px; font-size: 13px; line-height: 1.5; color: '.self::META.';">'.self::escape($line).'</p>';
            }
            $html .= '</td></tr></table>';
        }

        $text = implode("\n", array_merge(
            [$label, trim($greeting), '', $intro, '', $button.': '.$link],
            $closing === [] ? [] : array_merge([''], $closing),
        ));

        return ['headline' => $headline, 'html' => $html, 'text' => $text];
    }

    /**
     * The workspace's own name from the company settings ("Corner Café"), or '' when it has
     * none. Callers then use wording without a name (the link still shows the address). The
     * settings form stores the name escaped (htmlspecialchars + addslashes), so it is decoded
     * here; the builder escapes it again.
     *
     * "Leantime" counts as no name: it's the default an untouched settings form saves, and it
     * names the product, not the workspace ("your team at Leantime").
     *
     * @param  mixed  $storedName  companysettings.sitename as stored, or false/null when unset.
     */
    public static function workspaceName(mixed $storedName): string
    {
        $name = is_string($storedName) ? trim(stripslashes(html_entity_decode($storedName, ENT_QUOTES | ENT_HTML5, 'UTF-8'))) : '';

        return strcasecmp($name, 'Leantime') === 0 ? '' : $name;
    }

    /**
     * The inbox preview: hidden text at the very top, padded with zero-width spaces so mail apps
     * don't pull the next words into the preview.
     */
    private static function previewLine(string $preview): string
    {
        return '<span style="display: none; max-height: 0; overflow: hidden; mso-hide: all; font-size: 1px; line-height: 1px; color: #ffffff; opacity: 0;">'
            .self::escape($preview).str_repeat('&#8203;&nbsp;', 40).'</span>';
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

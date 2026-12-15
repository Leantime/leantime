<?php

namespace Leantime\Core\Support;

/**
 * An email whose job is one link: a label above the greeting, a short intro, one filled button,
 * the link written out in a grey panel for mail apps that strip buttons, and optional closing
 * lines (who it was sent to, what to do if you didn't ask for it). Used by the account emails
 * (invite, password reset).
 *
 * Its look follows the summary emails: dark text, a filled button and a grey, outlined panel,
 * built from tables with bgcolor so mail apps in dark mode keep them. It's written into the shared
 * email frame ({@see \Leantime\Core\Mailer}), which keeps the workspace logo.
 *
 * Every value is escaped here. HTML stays on single lines: the mailer turns newlines into line
 * breaks. The plain-text part carries the same words and the link.
 */
class LinkEmail
{
    private const TEXT = '#202124';

    private const META = '#5f6368';

    private const BLUE = '#006d9f';

    private const PANEL = '#f1f3f4';

    private const OUTLINE = '#c4c7c5';

    /**
     * @param  string  $label  Small heading above the greeting ("Your Leantime account").
     * @param  string  $greeting  The greeting line ("Hi,"), plain text.
     * @param  string  $intro  What happened and what to do, plain text.
     * @param  string  $button  The button's words.
     * @param  string  $link  Where the button and the written-out link lead.
     * @param  string  $copyLink  The line above the written-out link.
     * @param  array<int, string>  $closing  Plain-text lines after the link, in order.
     * @return array{headline: string, html: string, text: string}
     */
    public static function build(string $label, string $greeting, string $intro, string $button, string $link, string $copyLink, array $closing = []): array
    {
        $headline = '<span style="display: block; margin-bottom: 2px; font-size: 13px; font-weight: bold; color: '.self::BLUE.';">'.self::escape($label).'</span>'
            .self::escape(trim($greeting));

        $html = '<p style="margin: 2px 0 16px; color: '.self::TEXT.';">'.self::escape($intro).'</p>'
            .'<table role="presentation" cellpadding="0" cellspacing="0" style="border-collapse: separate; margin: 4px 0 20px;"><tr>'
            .'<td bgcolor="'.self::BLUE.'" style="background-color: '.self::BLUE.'; border-radius: 6px;">'
            .'<a href="'.self::escape($link).'" style="display: inline-block; padding: 10px 18px; border-radius: 6px; color: #ffffff; text-decoration: none; font-weight: bold; font-size: 15px; line-height: 1.4;">'.self::escape($button).'</a>'
            .'</td></tr></table>'
            .'<table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="'.self::PANEL.'" style="width: 100%; border-collapse: separate; background-color: '.self::PANEL.'; border: 1px solid '.self::OUTLINE.'; border-radius: 8px; margin-bottom: 16px;">'
            .'<tr><td style="padding: 12px 16px; font-size: 14px; line-height: 1.5; color: '.self::META.';">'
            .self::escape($copyLink).'<br />'
            .'<a href="'.self::escape($link).'" style="color: '.self::BLUE.'; word-break: break-all;">'.self::escape($link).'</a>'
            .'</td></tr></table>';
        foreach ($closing as $line) {
            $html .= '<p style="margin: 0 0 8px; font-size: 14px; color: '.self::META.';">'.self::escape($line).'</p>';
        }

        $text = implode("\n", array_merge(
            [$label, trim($greeting), '', $intro, '', $button.': '.$link],
            $closing === [] ? [] : array_merge([''], $closing),
        ));

        return ['headline' => $headline, 'html' => $html, 'text' => $text];
    }

    /** The host of a link ("acme.leantime.io"), for naming the workspace without its path. */
    public static function host(string $link): string
    {
        return (string) (parse_url($link, PHP_URL_HOST) ?? '');
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

<?php

namespace Leantime\Core\Support;

/**
 * An email whose job is one link, in the same style as Leantime's other emails (the release and
 * onboarding emails): a title, the greeting, a short intro, a faint line, one button, an
 * optional sign-off, then short small notes: the link written out for mail apps that strip
 * buttons, and one closing line (what to do if you didn't ask for it). Used by the
 * account emails (invite, password reset, the Cloud sign-up email).
 *
 * The button is a table cell with bgcolor so mail apps in dark mode keep it. Both links carry
 * ses:no-track: they are one-time links, so Amazon SES (when it sends the mail with click
 * tracking on) leaves them as they are instead of sending them through its tracking address.
 * Other senders ignore the attribute. It's written into the shared email frame
 * ({@see \Leantime\Core\Mailer}), which keeps the workspace logo.
 *
 * Every value is escaped here. HTML stays on single lines: the mailer turns newlines into line
 * breaks. The plain-text part carries the same words and the link.
 */
class LinkEmail
{
    private const TITLE = '#004766';

    private const TEXT = '#212121';

    private const NOTE = '#4c4c4c';

    private const BLUE = '#006c9e';

    private const RULE = '#ededed';

    /**
     * @param  string  $label  The title above the greeting ("Reset your password").
     * @param  string  $greeting  The greeting line ("Hi,"), plain text.
     * @param  string|array<int, string>  $intro  What happened and what to do, plain text: one
     *                                            paragraph, or several in order.
     * @param  string  $button  The button's words.
     * @param  string  $link  Where the button and the written-out link lead.
     * @param  string  $copyLink  The line above the written-out link.
     * @param  array<int, string>  $closing  Plain-text sentences after the link. They share one small
     *                                       paragraph, so the notes stay short.
     * @param  string  $preview  The line inbox lists show next to the subject. Hidden in the email
     *                           itself; without it they show the title and greeting.
     * @param  array<int, string>  $signOff  Optional sign-off lines under the button: a name, then
     *                                       a role ("Gloria", "Co-founder, Leantime").
     * @return array{headline: string, html: string, text: string}
     */
    public static function build(string $label, string $greeting, string|array $intro, string $button, string $link, string $copyLink, array $closing = [], string $preview = '', array $signOff = []): array
    {
        $body = 'margin: 0 0 16px; font-size: 16px; line-height: 1.6; color: '.self::TEXT.'; text-align: left;';
        $note = 'margin: 0 0 8px; font-size: 15px; line-height: 1.6; color: '.self::NOTE.'; text-align: left;';

        $headline = ($preview !== '' ? self::previewLine($preview) : '')
            .'<h1 style="margin: 24px 0 0; font-size: 26px; line-height: 1.3; font-weight: 600; color: '.self::TITLE.'; text-align: left;">'.self::escape($label).'</h1>';

        // The intro, a faint line, then the one button with room above it.
        $paragraphs = array_values(array_filter(array_map('trim', (array) $intro), fn (string $p): bool => $p !== ''));
        // The greeting opens the body, not the headline: the frame puts a line break after the
        // headline, which belongs under the title rather than between "Hi," and the intro.
        $html = '<p style="'.$body.'">'.self::escape(trim($greeting)).'</p>';
        foreach ($paragraphs as $paragraph) {
            $html .= '<p style="'.$body.'">'.self::escape($paragraph).'</p>';
        }
        $html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="width: 100%; border-collapse: collapse;"><tr><td style="border-top: 1px solid '.self::RULE.'; padding-top: 28px; font-size: 1px; line-height: 1px;">&nbsp;</td></tr></table>'
            .'<table role="presentation" align="center" cellpadding="0" cellspacing="0" style="border-collapse: separate; margin: 0 auto;"><tr>'
            .'<td bgcolor="'.self::BLUE.'" style="background-color: '.self::BLUE.'; border-radius: 20px;">'
            .'<a ses:no-track href="'.self::escape($link).'" style="display: inline-block; padding: 11px 24px; border-radius: 20px; color: #ffffff; text-decoration: none; font-size: 13.5px; line-height: 17px; letter-spacing: 0.6px;">'.self::escape($button).'</a>'
            .'</td></tr></table>';

        $signOff = array_values($signOff);
        if ($signOff !== []) {
            $html .= '<p style="margin: 28px 0 0; font-size: 16px; line-height: 1.6; color: '.self::TEXT.'; text-align: left;">'.self::escape($signOff[0]).'</p>';
            foreach (array_slice($signOff, 1) as $line) {
                $html .= '<p style="margin: 0; font-size: 14px; line-height: 1.5; color: '.self::NOTE.'; text-align: left;">'.self::escape($line).'</p>';
            }
        }

        // Small notes, kept short: the link written out (grey, so it never competes with the
        // button), then the closing sentences in one paragraph.
        $html .= '<p style="'.$note.' margin-top: 28px;">'
            .self::escape($copyLink).'<br />'
            .'<a ses:no-track href="'.self::escape($link).'" style="color: '.self::NOTE.'; word-break: break-all;">'.self::escape($link).'</a></p>';
        $closing = array_values(array_filter(array_map('trim', $closing), fn (string $line): bool => $line !== ''));
        if ($closing !== []) {
            $html .= '<p style="'.$note.'">'.self::escape(implode(' ', $closing)).'</p>';
        }

        $text = implode("\n", array_merge(
            [$label, trim($greeting), ''],
            array_merge(...array_map(fn (string $p): array => [$p, ''], $paragraphs)),
            [$button.': '.$link],
            $signOff === [] ? [] : array_merge([''], $signOff),
            $closing === [] ? [] : ['', implode(' ', $closing)],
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

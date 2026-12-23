<?php

namespace Leantime\Core\Support;

use Leantime\Core\Mailer;

/**
 * An email whose job is one link (invite, password reset, the Cloud sign-up email), in its own
 * layout instead of the shared notification frame: a white card on a pale blue page, the
 * workspace logo and everything else on one left edge, a short line length, a title, the
 * greeting and intro, then the workspace as a "nameplate" (its name and address, large, on a
 * tinted plate), one solid button, optional lines after it and a sign-off. The small print sits
 * under the card in two short lines: the link written out for mail apps that strip buttons, what
 * to do if it wasn't you, and why the email came.
 *
 * Send it with Mailer::setHtml($email['html'], true): the HTML is the whole email. The logo is
 * Mailer::LOGO_SRC, which the mailer swaps for the workspace logo when it sends.
 *
 * The button is a table cell with bgcolor so mail apps in dark mode keep it. Both links carry
 * ses:no-track: they are one-time links, so Amazon SES (when it sends the mail with click
 * tracking on) leaves them as they are. Other senders ignore the attribute.
 *
 * Every value is escaped here. HTML stays on single lines. The plain-text part carries the same
 * words and the link.
 */
class LinkEmail
{
    /*
     * The account-email palette. Other emails that sit in the same frame (the morning and
     * weekly summaries) use these too, so every email from Leantime looks like one family.
     */
    public const PAGE = '#f2f6f8';

    public const TITLE = '#004766';

    public const TEXT = '#1f2a30';

    public const SOFT = '#4a5a63';

    public const NOTE = '#6b7680';

    public const BLUE = '#006c9e';

    public const PLATE = '#e8f3f7';

    public const FONT = "-apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif";

    /**
     * @param  string  $label  The title ("Reset your password").
     * @param  string  $greeting  The greeting line ("Hi,"), plain text.
     * @param  string|array<int, string>  $intro  What happened, plain text: one paragraph, or
     *                                            several in order. With a nameplate it leads into it.
     * @param  string  $button  The button's words.
     * @param  string  $link  Where the button and the written-out link lead.
     * @param  string  $copyLink  The words before the written-out link.
     * @param  array<int, string>  $closing  Small-print sentences under the card, after the link.
     * @param  string  $preview  The line inbox lists show next to the subject. Hidden in the email.
     * @param  array<int, string>  $signOff  Optional sign-off under the message: a name, then a
     *                                       role ("Gloria", "Co-founder, Leantime").
     * @param  string|null  $place  The nameplate: the workspace's name ('' for none), shown above
     *                              the link's address. Null shows no nameplate.
     * @param  string|array<int, string>  $after  Paragraphs after the button, plain text.
     * @param  string  $footer  The last small-print line: why the email came.
     * @param  string  $logo  Optional logo URL for the brand's own emails (the Cloud sign-up
     *                        email), shown 140px wide like the onboarding emails. Empty uses the
     *                        workspace logo (Mailer::LOGO_SRC).
     * @return array{headline: string, html: string, text: string}
     */
    public static function build(string $label, string $greeting, string|array $intro, string $button, string $link, string $copyLink, array $closing = [], string $preview = '', array $signOff = [], ?string $place = null, string|array $after = [], string $footer = '', string $logo = ''): array
    {
        $body = 'margin: 0 0 16px; font-size: 17px; line-height: 1.6; color: '.self::TEXT.';';
        $intro = self::paragraphs($intro);
        $after = self::paragraphs($after);
        $signOff = array_values($signOff);
        $closing = array_values(array_filter(array_map(trim(...), $closing), fn (string $line): bool => $line !== ''));
        $address = self::address($link);

        $card = self::logo($logo)
            .self::title($label)
            .'<p style="'.$body.'">'.self::escape(trim($greeting)).'</p>';
        foreach ($intro as $paragraph) {
            $card .= '<p style="'.$body.'">'.self::escape($paragraph).'</p>';
        }

        // The nameplate: the workspace's own place, set large like the sign on a door.
        if ($place !== null && $address !== '') {
            $card .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="width: 100%; border-collapse: separate; margin: 8px 0 28px;"><tr>'
                .'<td bgcolor="'.self::PLATE.'" style="background-color: '.self::PLATE.'; border-left: 4px solid '.self::BLUE.'; border-radius: 10px; padding: 16px 20px;">'
                .(trim($place) !== '' ? '<p style="margin: 0 0 2px; font-size: 15px; line-height: 1.4; color: '.self::SOFT.';">'.self::escape(trim($place)).'</p>' : '')
                // A narrow screen wraps the address only before a dot, never inside a word.
                .'<p style="margin: 0; font-size: 22px; line-height: 1.3; font-weight: 600; color: '.self::TITLE.';">'.str_replace('.', '<wbr>.', self::escape($address)).'</p>'
                .'</td></tr></table>';
        } else {
            $card .= '<div style="height: 12px; line-height: 12px; font-size: 1px;">&nbsp;</div>';
        }

        $card .= '<table role="presentation" cellpadding="0" cellspacing="0" style="border-collapse: separate; margin: 0 0 28px;"><tr>'
            .'<td bgcolor="'.self::BLUE.'" style="background-color: '.self::BLUE.'; border-radius: 10px;">'
            .'<a ses:no-track href="'.self::escape($link).'" style="display: inline-block; padding: 15px 28px; border-radius: 10px; font-size: 17px; line-height: 1.2; font-weight: 600; color: #ffffff; text-decoration: none;">'.self::escape($button).'</a>'
            .'</td></tr></table>';
        foreach ($after as $i => $paragraph) {
            // The card's own padding ends it, so the last line before it needs no gap.
            $gap = ($i === count($after) - 1 && $signOff === []) ? '0' : '0 0 28px';
            $card .= '<p style="margin: '.$gap.'; font-size: 17px; line-height: 1.6; color: '.self::TEXT.';">'.self::escape($paragraph).'</p>';
        }
        if ($signOff !== []) {
            $card .= '<p style="margin: 0; font-size: 17px; line-height: 1.4; color: '.self::TEXT.';">'.self::escape($signOff[0]).'</p>';
            foreach (array_slice($signOff, 1) as $line) {
                $card .= '<p style="margin: 0; font-size: 14px; line-height: 1.5; color: '.self::NOTE.';">'.self::escape($line).'</p>';
            }
        }

        // Small print under the card: the written-out link, then the closing sentences and the
        // footer on one line.
        $fine = array_filter([implode(' ', $closing), trim($footer)], fn (string $line): bool => $line !== '');
        $small = self::escape($copyLink).' <a ses:no-track href="'.self::escape($link).'" style="color: '.self::NOTE.'; word-break: break-all;">'.self::escape($link).'</a>'
            .($fine !== [] ? '<br />'.self::escape(implode(' ', $fine)) : '');

        $html = self::frame($card, $small, $preview);

        $text = implode("\n", array_merge(
            [$label, '', trim($greeting), ''],
            array_merge(...array_map(fn (string $p): array => [$p, ''], $intro)),
            $place !== null && $address !== '' ? array_merge(trim($place) !== '' ? [trim($place)] : [], [$address, '']) : [],
            [$button.': '.$link, ''],
            array_merge(...array_map(fn (string $p): array => [$p, ''], $after)),
            $signOff === [] ? [] : array_merge($signOff, ['']),
            $closing === [] ? [] : [implode(' ', $closing)],
            trim($footer) === '' ? [] : [trim($footer)],
        ));

        return ['headline' => '', 'html' => $html, 'text' => trim($text)];
    }

    /**
     * The logo at the top of the card: the brand logo 140px wide, or the workspace logo
     * (Mailer::LOGO_SRC) 36px tall, which shows the default Leantime logo 140px wide too.
     *
     * @param  string  $logo  A logo URL for the brand's own emails, or '' for the workspace logo.
     */
    public static function logo(string $logo = ''): string
    {
        return $logo !== ''
            ? '<img src="'.self::escape($logo).'" alt="Leantime" width="140" style="display: block; width: 140px; height: auto; margin: 0 0 32px; border: 0;">'
            : '<img src="'.Mailer::LOGO_SRC.'" alt="" style="display: block; height: 36px; width: auto; max-width: 200px; margin: 0 0 32px; border: 0;">';
    }

    /**
     * The card's title ("Reset your password", "Morning summary").
     */
    public static function title(string $label): string
    {
        return '<h1 style="margin: 0 0 20px; font-size: 30px; line-height: 1.2; font-weight: 700; letter-spacing: -0.3px; color: '.self::TITLE.';">'.self::escape($label).'</h1>';
    }

    /**
     * The whole email around a card: the pale page, the white card and the small print under
     * it. Send the result with Mailer::setHtml($html, true).
     *
     * @param  string  $card  The card's HTML, already escaped.
     * @param  string  $smallPrint  The small print's HTML, already escaped ('' for none).
     * @param  string  $preview  The line inbox lists show next to the subject ('' for none).
     */
    public static function frame(string $card, string $smallPrint, string $preview = ''): string
    {
        $font = 'font-family: '.self::FONT.';';

        return ($preview !== '' ? self::previewLine($preview) : '')
            .'<table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="'.self::PAGE.'" style="width: 100%; background-color: '.self::PAGE.';"><tr><td align="center" style="padding: 40px 12px;">'
            .'<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="width: 100%; max-width: 560px; border-collapse: separate; background-color: #ffffff; border-radius: 16px;"><tr>'
            .'<td style="padding: 36px 32px 32px; text-align: left; '.$font.' color: '.self::TEXT.';">'.$card.'</td>'
            .'</tr></table>'
            .($smallPrint !== ''
                ? '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="width: 100%; max-width: 560px;"><tr>'
                    .'<td style="padding: 20px 32px 0; text-align: left; '.$font.' font-size: 13px; line-height: 1.6; color: '.self::NOTE.';">'.$smallPrint.'</td>'
                    .'</tr></table>'
                : '')
            .'</td></tr></table>';
    }

    /**
     * Paragraphs from one string or a list, empty ones dropped.
     *
     * @param  string|array<int, string>  $paragraphs
     * @return array<int, string>
     */
    private static function paragraphs(string|array $paragraphs): array
    {
        return array_values(array_filter(array_map(trim(...), (array) $paragraphs), fn (string $p): bool => $p !== ''));
    }

    /**
     * The link's address as people read it: the host, with the port when it has one.
     */
    private static function address(string $link): string
    {
        $host = (string) parse_url($link, PHP_URL_HOST);
        $port = parse_url($link, PHP_URL_PORT);

        return $host === '' ? '' : $host.($port ? ':'.$port : '');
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
     * The inbox preview: text at the very top that mail apps show next to the subject, hidden in
     * the email itself. Hidden only with display:none (and Outlook's mso-hide): spam filters score
     * text made invisible with a tiny size or a colour matching the background, and runs of
     * invisible padding characters.
     */
    private static function previewLine(string $preview): string
    {
        return '<div style="display: none; max-height: 0; overflow: hidden; mso-hide: all;">'.self::escape($preview).'</div>';
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

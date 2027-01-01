<?php

namespace Leantime\Domain\Notifications\Services;

use Leantime\Core\Language as LanguageCore;
use Leantime\Core\Mailer as MailerCore;
use Leantime\Core\Support\LinkEmail;

/**
 * The blocks the morning and weekly summary emails are made of, written into the account-email
 * card ({@see LinkEmail::frame()}): a "First up today" block, panels with a heading and rows,
 * notes, a "done" line and a button. One instance builds one email's HTML and its plain-text
 * twin.
 *
 * Colors, type and corners come from the account emails ({@see LinkEmail}), so every email from
 * Leantime looks like one family. Colors are for a white card; mail apps in dark mode invert them.
 * A colored left edge only ever means priority (the web's priority-border colors), and comes with
 * the priority word, so color is never the only signal. Every text color here is at least 4.5:1
 * on the Today panel's tint.
 *
 * HTML stays on single lines: the mailer turns newlines into line breaks.
 */
class SummaryEmailBlocks
{
    private const TEXT = LinkEmail::TEXT;

    /** Details under a row. LinkEmail::NOTE is too light on the Today tint, so this is SOFT. */
    private const META = LinkEmail::SOFT;

    private const HEADING = LinkEmail::TITLE;

    private const BLUE = LinkEmail::BLUE;

    private const PANEL = LinkEmail::PLATE;

    private const RULE = '#d3e2e9';

    /**
     * The panel outline. Gmail's dark mode turns the white page and the grey panel into the same
     * dark grey, so the outline is what keeps each block visible there.
     */
    private const OUTLINE = '#c3d5dd';

    private const GREEN = '#0a7d5f';

    public const BADGE_TODAY = 'today';

    public const BADGE_TOMORROW = 'tomorrow';

    /** The priority word's color on the panel grey, by priority (1 Critical … 5 Lowest). */
    private const PRIORITY_TEXT = [1 => '#821219', 2 => '#a50e0e', 3 => '#8a5300', 4 => '#2e6b0c', 5 => LinkEmail::SOFT];

    /** The left edge, as the web's .priority-border-1..5. */
    private const PRIORITY_EDGE = [1 => '#821219', 2 => '#BB1B25', 3 => '#fdab3d', 4 => '#75BB1B', 5 => '#4c4c4c'];

    private string $html = '';

    /** @var array<int, string> */
    private array $text = [];

    private bool $inPanel = false;

    private int $rowsInPanel = 0;

    public function __construct(private LanguageCore $language) {}

    public function intro(string $line, ?string $second = null): void
    {
        $this->html .= '<p style="margin: 0 0 20px; font-size: 17px; line-height: 1.6; color: '.self::TEXT.';">'.$this->escape($line)
            .($second !== null ? '<span style="display: block; font-size: 15px; line-height: 1.5; color: '.self::META.';">'.$this->escape($second).'</span>' : '')
            .'</p>';
        $this->text[] = $line;
        if ($second !== null) {
            $this->text[] = $second;
        }
        $this->text[] = '';
    }

    /**
     * Today's first to-do, as the first and largest item in the open Today panel: its priority
     * (any level) as edge and word, and a button to the person's day.
     *
     * @param  array<string, mixed>  $item
     */
    public function firstUp(array $item, string $detail, string $buttonLabel, string $buttonUrl, string $context): void
    {
        $priority = $this->priority($item, 5);
        $link = MailerCore::notificationEmailUrl($item['url'], $context);
        $button = MailerCore::notificationEmailUrl($buttonUrl, 'reminders');
        $label = $this->language->__('reminders.email_first_up');

        $this->html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="width: 100%; border-collapse: collapse;"><tr>'
            .'<td valign="top" style="padding-top: 6px; padding-bottom: 12px; '.$this->edge($priority).'">'
            .'<p style="margin: 0 0 2px; font-size: 13px; font-weight: bold; line-height: 1.4; color: '.self::BLUE.';">'.$this->escape($label).'</p>'
            .'<p style="margin: 0; font-size: 20px; font-weight: bold; line-height: 1.3;"><a href="'.$this->escape($link).'" style="color: '.self::TEXT.'; text-decoration: none;">'.$this->escape($item['title']).'</a></p>'
            .'<p style="margin: 4px 0 0; font-size: 15px; line-height: 1.5; color: '.self::META.';">'.$this->detailHtml($priority, $detail).'</p>'
            .$this->spacer(14)
            .'<table role="presentation" cellpadding="0" cellspacing="0" style="border-collapse: separate;"><tr>'
            .'<td bgcolor="'.self::BLUE.'" style="background-color: '.self::BLUE.'; border-radius: 10px;">'
            .'<a href="'.$this->escape($button).'" style="display: inline-block; padding: 12px 22px; border-radius: 10px; color: #ffffff; text-decoration: none; font-weight: 600; font-size: 16px; line-height: 1.2;">'.$this->escape($buttonLabel).'</a>'
            .'</td></tr></table>'
            .'</td></tr></table>';

        $this->text[] = $label.': '.$item['title'].' ('.$this->detailText($priority, $detail).'): '.$link;
        $this->text[] = $buttonLabel.': '.$button;
        $this->rowsInPanel++;
    }

    /**
     * A panel with a heading. Today and Tomorrow get a day badge instead (filled for today,
     * outlined for tomorrow, as in the This week day column), with $aside ("Monday") next to it,
     * so the two panels never look alike.
     *
     * @param  self::BADGE_*|null  $badge
     */
    public function openPanel(string $heading, ?string $badge = null, ?string $aside = null): void
    {
        $this->closePanel();
        // Only Today is tinted; every other panel is a white outline, so today comes first.
        $this->html .= $this->panelStart($badge === self::BADGE_TODAY);
        if ($badge !== null) {
            // A spacer row, not a margin: Gmail drops margins on tables.
            $this->html .= '<table role="presentation" cellpadding="0" cellspacing="0" style="border-collapse: separate;"><tr>'
                .$this->badgeCell($heading, $badge === self::BADGE_TODAY, 14)
                .($aside !== null ? '<td style="padding-left: 10px; font-size: 15px; line-height: 1.4; color: '.self::META.';">'.$this->escape($aside).'</td>' : '')
                .'</tr></table>'
                .$this->spacer(12);
        } else {
            $this->html .= '<p style="margin: 0 0 4px; font-size: 18px; font-weight: bold; line-height: 1.4; color: '.self::HEADING.';">'.$this->escape($heading).'</p>';
        }
        $this->text[] = $heading.($aside !== null ? ' · '.$aside : '');
        $this->inPanel = true;
        $this->rowsInPanel = 0;
    }

    public function closePanel(): void
    {
        if (! $this->inPanel) {
            return;
        }
        $this->html .= $this->panelEnd();
        $this->text[] = '';
        $this->inPanel = false;
    }

    /**
     * One linked row in the open panel. With a $day the row gets a day column ("Wed", or a
     * "Tomorrow" pill). Only High and Critical show their priority here, so the list stays calm.
     *
     * @param  array<string, mixed>  $item
     * @param  string  $textDetail  The text part's detail, which has no day column of its own.
     */
    public function row(array $item, string $detail, string $context, ?string $day = null, bool $dayIsPill = false, ?string $textDetail = null): void
    {
        $priority = $this->priority($item, 2);
        $link = MailerCore::notificationEmailUrl($item['url'], $context);
        $rule = $this->rowsInPanel > 0 ? ' border-top: 1px solid '.self::RULE.';' : '';
        $edge = $this->edge($priority);

        $body = '<a href="'.$this->escape($link).'" style="color: '.self::TEXT.'; font-weight: bold; text-decoration: none; font-size: 16px; line-height: 1.4;">'.$this->escape($item['title']).'</a>'
            .($detail !== '' || $priority !== null ? '<br/><span style="font-size: 14px; line-height: 1.5; color: '.self::META.';">'.$this->detailHtml($priority, $detail).'</span>' : '');

        $dayCell = '';
        if ($day !== null) {
            // Tomorrow's badge is outlined, as on the Tomorrow panel; today's rows sit above.
            $dayHtml = $dayIsPill
                ? '<span style="display: inline-block; padding: 1px 8px; border-radius: 999px; border: 1px solid '.self::BLUE.'; color: '.self::BLUE.'; font-size: 12px; font-weight: bold; line-height: 1.5;">'.$this->escape($day).'</span>'
                : $this->escape($day);
            $dayCell = '<td width="84" valign="top" style="width: 84px; padding: 10px 6px 10px 0; font-size: 14px; font-weight: bold; line-height: 1.5; color: '.self::BLUE.';">'.$dayHtml.'</td>';
        }

        $this->html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="width: 100%; border-collapse: collapse;'.$rule.'"><tr>'
            .$dayCell
            .'<td valign="top" style="padding-top: 10px; padding-bottom: 10px; '.$edge.'">'.$body.'</td>'
            .'</tr></table>';

        $plain = $this->detailText($priority, $textDetail ?? $detail);
        $this->text[] = '- '.$item['title'].($plain !== '' ? ' ('.$plain.')' : '').': '.$link;
        $this->rowsInPanel++;
    }

    /** A soft line: "And 2 more", the routine count, a planned day. Inside a panel or below one. */
    public function note(string $line): void
    {
        $this->html .= '<p style="margin: 8px 0 0; font-size: 15px; line-height: 1.5; color: '.self::META.';">'.$this->escape($line).'</p>';
        $this->text[] = $line;
    }

    /** "You finished 6 to-dos last week." with a green check. */
    public function done(string $line): void
    {
        $this->html .= $this->spacer(4)
            .'<table role="presentation" cellpadding="0" cellspacing="0" style="border-collapse: collapse;"><tr>'
            .'<td valign="middle" style="padding: 0 10px 0 0;"><span aria-hidden="true" style="display: inline-block; width: 26px; height: 26px; line-height: 26px; border-radius: 13px; background: '.self::GREEN.'; color: #ffffff; text-align: center; font-weight: bold; font-size: 15px;">&#10003;</span></td>'
            .'<td valign="middle" style="font-size: 17px; line-height: 1.5; color: '.self::TEXT.';">'.$this->escape($line).'</td>'
            .'</tr></table>';
        $this->text[] = $line;
    }

    /** A plain link line, for a plugin section's own page. */
    public function link(string $label, string $url, string $context): void
    {
        $link = MailerCore::notificationEmailUrl($url, $context);
        $this->html .= '<p style="margin: 8px 0 0; font-size: 15px;"><a href="'.$this->escape($link).'" style="color: '.self::BLUE.'; font-weight: bold;">'.$this->escape($label).'</a></p>';
        $this->text[] = $label.': '.$link;
    }

    /** The closing button: outlined, so the "Open my day" button above stays the main one. */
    public function button(string $label, string $url): void
    {
        $this->closePanel();
        $link = MailerCore::notificationEmailUrl($url, 'reminders');
        $this->html .= $this->spacer(24)
            .'<table role="presentation" cellpadding="0" cellspacing="0" style="border-collapse: separate;"><tr>'
            .'<td bgcolor="#ffffff" style="background-color: #ffffff; border: 2px solid '.self::BLUE.'; border-radius: 10px;">'
            .'<a href="'.$this->escape($link).'" style="display: inline-block; padding: 13px 26px; border-radius: 10px; color: '.self::BLUE.'; text-decoration: none; font-weight: 600; font-size: 17px; line-height: 1.2;">'.$this->escape($label).'</a>'
            .'</td></tr></table>';
        $this->text[] = '';
        $this->text[] = $label.': '.$link;
    }

    public function html(): string
    {
        $this->closePanel();

        return $this->html;
    }

    /** @return array<int, string> */
    public function text(): array
    {
        return $this->text;
    }

    /** The item's priority when it is at or above $lowest (1 is highest), else null. */
    private function priority(array $item, int $lowest): ?int
    {
        $priority = $item['priority'] ?? null;

        return is_int($priority) && $priority >= 1 && $priority <= $lowest ? $priority : null;
    }

    private function priorityWord(int $priority): string
    {
        return $this->language->__('reminders.priority_'.$priority);
    }

    /**
     * A tinted (Today) or white, outlined block: a table with bgcolor, which mail apps keep more reliably than a
     * div's background. With a priority, its left edge takes the priority color.
     */
    private function panelStart(bool $filled): string
    {
        $background = $filled ? self::PANEL : '#ffffff';

        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="'.$background.'" style="width: 100%; border-collapse: separate; background-color: '.$background.'; border: 1px solid '.self::OUTLINE.'; border-radius: 10px;">'
            .'<tr><td style="padding: 16px 20px;">';
    }

    /**
     * A row's left edge: the priority color with its padding, or the same indent without a
     * border (a background-colored one would cut the row rule).
     */
    private function edge(?int $priority): string
    {
        return $priority !== null ? 'padding-left: 10px; border-left: 3px solid '.self::PRIORITY_EDGE[$priority].';' : 'padding-left: 13px;';
    }

    /** A day badge as a table cell: filled blue for today, outlined for tomorrow. */
    private function badgeCell(string $label, bool $filled, int $size): string
    {
        $style = $filled
            ? 'background-color: '.self::BLUE.'; color: #ffffff; border: 1px solid '.self::BLUE.';'
            : 'background-color: #ffffff; color: '.self::BLUE.'; border: 1px solid '.self::BLUE.';';

        return '<td'.($filled ? ' bgcolor="'.self::BLUE.'"' : '').' style="'.$style.' border-radius: 999px; padding: 2px 12px; font-size: '.$size.'px; font-weight: bold; line-height: 1.5;">'.$this->escape($label).'</td>';
    }

    /** Closes the panel, with the gap to what follows as a spacer. */
    private function panelEnd(): string
    {
        return '</td></tr></table>'.$this->spacer(16);
    }

    /**
     * A vertical gap as a spacer block. Gmail drops margins on tables, so gaps around tables
     * are spacers, never margins.
     */
    private function spacer(int $height): string
    {
        return '<div style="height: '.$height.'px; line-height: '.$height.'px; font-size: 1px;">&nbsp;</div>';
    }

    private function detailHtml(?int $priority, string $detail): string
    {
        $word = $priority !== null
            ? '<strong style="color: '.self::PRIORITY_TEXT[$priority].';">'.$this->escape($this->priorityWord($priority)).'</strong>'
            : '';

        return implode(' · ', array_filter([$word, $this->escape($detail)], fn (string $part): bool => $part !== ''));
    }

    private function detailText(?int $priority, string $detail): string
    {
        return implode(' · ', array_filter([$priority !== null ? $this->priorityWord($priority) : '', $detail], fn (string $part): bool => $part !== ''));
    }

    private function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

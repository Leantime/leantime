<?php

namespace Leantime\Domain\Notifications\Services;

use Leantime\Core\Language as LanguageCore;
use Leantime\Core\Mailer as MailerCore;

/**
 * The blocks the morning and weekly summary emails are made of, written into the shared email
 * frame ({@see MailerCore}): a "First up today" block, grey panels with a heading and rows, notes,
 * a "done" line and a button. One instance builds one email's HTML and its plain-text twin.
 *
 * Colors are for a white page; mail apps in dark mode invert them. A colored left edge only ever
 * means priority (the web's priority-border colors), and comes with the priority word, so color
 * is never the only signal. Every text color here is at least 4.5:1 on the panel grey.
 *
 * HTML stays on single lines: the mailer turns newlines into line breaks.
 */
class SummaryEmailBlocks
{
    private const TEXT = '#202124';

    private const META = '#5f6368';

    private const BLUE = '#006d9f';

    private const PANEL = '#f1f3f4';

    private const RULE = '#dadce0';

    /**
     * The panel outline. Gmail's dark mode turns the white page and the grey panel into the same
     * dark grey, so the outline is what keeps each block visible there.
     */
    private const OUTLINE = '#c4c7c5';

    private const GREEN = '#0a7d5f';

    public const BADGE_TODAY = 'today';

    public const BADGE_TOMORROW = 'tomorrow';

    /** The priority word's color on the panel grey, by priority (1 Critical … 5 Lowest). */
    private const PRIORITY_TEXT = [1 => '#821219', 2 => '#a50e0e', 3 => '#8a5300', 4 => '#2e6b0c', 5 => '#5f6368'];

    /** The left edge, as the web's .priority-border-1..5. */
    private const PRIORITY_EDGE = [1 => '#821219', 2 => '#BB1B25', 3 => '#fdab3d', 4 => '#75BB1B', 5 => '#4c4c4c'];

    private string $html = '';

    /** @var array<int, string> */
    private array $text = [];

    private bool $inPanel = false;

    private int $rowsInPanel = 0;

    public function __construct(private LanguageCore $language) {}

    /** "Morning summary" / "Weekly summary" above the greeting, so the email says what it is. */
    public function label(string $label): string
    {
        return '<span style="display: block; margin-bottom: 2px; font-size: 13px; font-weight: bold; color: '.self::BLUE.';">'.$this->escape($label).'</span>';
    }

    public function intro(string $line, ?string $second = null): void
    {
        $this->html .= '<p style="margin: 2px 0 16px; color: '.self::TEXT.';">'.$this->escape($line)
            .($second !== null ? '<span style="display: block; font-size: 14px; color: '.self::META.';">'.$this->escape($second).'</span>' : '')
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
            .'<p style="margin: 0; font-size: 18px; font-weight: bold; line-height: 1.35;"><a href="'.$this->escape($link).'" style="color: '.self::TEXT.'; text-decoration: none;">'.$this->escape($item['title']).'</a></p>'
            .'<p style="margin: 3px 0 0; font-size: 14px; line-height: 1.4; color: '.self::META.';">'.$this->detailHtml($priority, $detail).'</p>'
            .'<table role="presentation" cellpadding="0" cellspacing="0" style="border-collapse: separate; margin-top: 12px;"><tr>'
            .'<td bgcolor="'.self::BLUE.'" style="background-color: '.self::BLUE.'; border-radius: 6px;">'
            .'<a href="'.$this->escape($button).'" style="display: inline-block; padding: 8px 14px; border-radius: 6px; color: #ffffff; text-decoration: none; font-weight: bold; font-size: 14px; line-height: 1.4;">'.$this->escape($buttonLabel).'</a>'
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
        // Only Today is filled grey; every other panel is a white outline, so today comes first.
        $this->html .= $this->panelStart($badge === self::BADGE_TODAY);
        if ($badge !== null) {
            // A spacer row, not a margin: Gmail drops margins on tables.
            $this->html .= '<table role="presentation" cellpadding="0" cellspacing="0" style="border-collapse: separate;"><tr>'
                .$this->badgeCell($heading, $badge === self::BADGE_TODAY, 14)
                .($aside !== null ? '<td style="padding-left: 10px; font-size: 14px; line-height: 1.4; color: '.self::META.';">'.$this->escape($aside).'</td>' : '')
                .'</tr></table>'
                .'<div style="height: 12px; line-height: 12px; font-size: 1px;">&nbsp;</div>';
        } else {
            $this->html .= '<p style="margin: 0 0 4px; font-size: 17px; font-weight: bold; line-height: 1.4; color: '.self::TEXT.';">'.$this->escape($heading).'</p>';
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

        $body = '<a href="'.$this->escape($link).'" style="color: '.self::TEXT.'; font-weight: bold; text-decoration: none; font-size: 15px; line-height: 1.35;">'.$this->escape($item['title']).'</a>'
            .($detail !== '' || $priority !== null ? '<br/><span style="font-size: 14px; line-height: 1.4; color: '.self::META.';">'.$this->detailHtml($priority, $detail).'</span>' : '');

        $dayCell = '';
        if ($day !== null) {
            // Tomorrow's badge is outlined, as on the Tomorrow panel; today's rows sit above.
            $dayHtml = $dayIsPill
                ? '<span style="display: inline-block; padding: 1px 8px; border-radius: 999px; border: 1px solid '.self::BLUE.'; color: '.self::BLUE.'; font-size: 12px; font-weight: bold; line-height: 1.5;">'.$this->escape($day).'</span>'
                : $this->escape($day);
            $dayCell = '<td width="84" valign="top" style="width: 84px; padding: 9px 6px 9px 0; font-size: 14px; font-weight: bold; line-height: 1.5; color: '.self::BLUE.';">'.$dayHtml.'</td>';
        }

        $this->html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="width: 100%; border-collapse: collapse;'.$rule.'"><tr>'
            .$dayCell
            .'<td valign="top" style="padding-top: 9px; padding-bottom: 9px; '.$edge.'">'.$body.'</td>'
            .'</tr></table>';

        $plain = $this->detailText($priority, $textDetail ?? $detail);
        $this->text[] = '- '.$item['title'].($plain !== '' ? ' ('.$plain.')' : '').': '.$link;
        $this->rowsInPanel++;
    }

    /** A grey line: "And 2 more", the routine count, a planned day. Inside a panel or below one. */
    public function note(string $line): void
    {
        $this->html .= '<p style="margin: 8px 0 0; font-size: 14px; line-height: 1.4; color: '.self::META.';">'.$this->escape($line).'</p>';
        $this->text[] = $line;
    }

    /** "You finished 6 to-dos last week." with a green check. */
    public function done(string $line): void
    {
        $this->html .= '<table role="presentation" cellpadding="0" cellspacing="0" style="border-collapse: collapse; margin: 4px 0 2px;"><tr>'
            .'<td valign="middle" style="padding: 0 10px 0 0;"><span aria-hidden="true" style="display: inline-block; width: 26px; height: 26px; line-height: 26px; border-radius: 13px; background: '.self::GREEN.'; color: #ffffff; text-align: center; font-weight: bold; font-size: 15px;">&#10003;</span></td>'
            .'<td valign="middle" style="font-size: 15px; line-height: 1.4; color: '.self::TEXT.';">'.$this->escape($line).'</td>'
            .'</tr></table>';
        $this->text[] = $line;
    }

    /** A plain link line, for a plugin section's own page. */
    public function link(string $label, string $url, string $context): void
    {
        $link = MailerCore::notificationEmailUrl($url, $context);
        $this->html .= '<p style="margin: 8px 0 0; font-size: 14px;"><a href="'.$this->escape($link).'" style="color: '.self::BLUE.'; font-weight: bold;">'.$this->escape($label).'</a></p>';
        $this->text[] = $label.': '.$link;
    }

    /** The closing button: outlined, so the "Open my day" button above stays the main one. */
    public function button(string $label, string $url): void
    {
        $this->closePanel();
        $link = MailerCore::notificationEmailUrl($url, 'reminders');
        $this->html .= '<table role="presentation" cellpadding="0" cellspacing="0" style="border-collapse: separate; margin-top: 20px;"><tr>'
            .'<td bgcolor="#ffffff" style="background-color: #ffffff; border: 1px solid '.self::BLUE.'; border-radius: 6px;">'
            .'<a href="'.$this->escape($link).'" style="display: inline-block; padding: 9px 16px; border-radius: 6px; color: '.self::BLUE.'; text-decoration: none; font-weight: bold; font-size: 15px; line-height: 1.4;">'.$this->escape($label).'</a>'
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
     * A grey, outlined block: a table with bgcolor, which mail apps keep more reliably than a
     * div's background. With a priority, its left edge takes the priority color.
     */
    private function panelStart(bool $filled): string
    {
        $background = $filled ? self::PANEL : '#ffffff';

        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="'.$background.'" style="width: 100%; border-collapse: separate; background-color: '.$background.'; border: 1px solid '.self::OUTLINE.'; border-radius: 8px; margin-bottom: 16px;">'
            .'<tr><td style="padding: 14px 16px;">';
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

    private function panelEnd(): string
    {
        return '</td></tr></table>';
    }

    private function detailHtml(?int $priority, string $detail): string
    {
        $word = $priority !== null
            ? '<strong style="color: '.self::PRIORITY_TEXT[$priority].';">'.$this->escape($this->priorityWord($priority)).'</strong>'
            : '';

        return implode(' · ', array_filter([$word, $this->escape($detail)], fn (string $part) => $part !== ''));
    }

    private function detailText(?int $priority, string $detail): string
    {
        return implode(' · ', array_filter([$priority !== null ? $this->priorityWord($priority) : '', $detail], fn (string $part) => $part !== ''));
    }

    private function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

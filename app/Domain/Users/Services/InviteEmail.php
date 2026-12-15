<?php

namespace Leantime\Domain\Users\Services;

use Leantime\Core\Language as LanguageCore;

/**
 * The email that invites someone to set the password for their new Leantime account: a short
 * intro, one button, the link written out for mail apps that strip buttons, and who it was sent to.
 *
 * Its look follows the summary emails (dark text, a filled button, a grey panel), written into the
 * shared email frame, which keeps the workspace logo. It names the workspace's own address and
 * no hosted-only feature, so it reads the same on Leantime Cloud and on a self-hosted install.
 *
 * HTML stays on single lines: the mailer turns newlines into line breaks.
 */
class InviteEmail
{
    private const TEXT = '#202124';

    private const META = '#5f6368';

    private const BLUE = '#006d9f';

    private const PANEL = '#f1f3f4';

    private const OUTLINE = '#c4c7c5';

    public function __construct(private LanguageCore $language) {}

    /**
     * Builds the invite email.
     *
     * @param  string  $link  The set-your-password link.
     * @param  string  $inviter  Who set the account up, as shown to the recipient ("Jo (jo@example.com)").
     * @param  string  $recipient  The recipient's email address.
     * @return array{headline: string, html: string, text: string}
     */
    public function build(string $link, string $inviter, string $recipient): array
    {
        $host = (string) (parse_url($link, PHP_URL_HOST) ?? '');

        $label = $this->language->__('email_notifications.user_invite_label');
        // Every sentence gets the same three values (%1$s address, %2$s inviter, %3$s recipient),
        // so a translation can use any of them in any order.
        $values = [$host, $inviter, $recipient];
        $intro = vsprintf($this->language->__('email_notifications.user_invite_intro'), $values);
        $button = $this->language->__('email_notifications.user_invite_button');
        $copyLink = $this->language->__('email_notifications.user_invite_copy_link');
        $sentTo = vsprintf($this->language->__('email_notifications.user_invite_sent_to'), $values);

        $headline = '<span style="display: block; margin-bottom: 2px; font-size: 13px; font-weight: bold; color: '.self::BLUE.';">'.$this->escape($label).'</span>'
            .$this->language->__('email_notifications.hi');

        $html = '<p style="margin: 2px 0 16px; color: '.self::TEXT.';">'.$this->escape($intro).'</p>'
            .'<table role="presentation" cellpadding="0" cellspacing="0" style="border-collapse: separate; margin: 4px 0 20px;"><tr>'
            .'<td bgcolor="'.self::BLUE.'" style="background-color: '.self::BLUE.'; border-radius: 6px;">'
            .'<a href="'.$this->escape($link).'" style="display: inline-block; padding: 10px 18px; border-radius: 6px; color: #ffffff; text-decoration: none; font-weight: bold; font-size: 15px; line-height: 1.4;">'.$this->escape($button).'</a>'
            .'</td></tr></table>'
            .'<table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="'.self::PANEL.'" style="width: 100%; border-collapse: separate; background-color: '.self::PANEL.'; border: 1px solid '.self::OUTLINE.'; border-radius: 8px; margin-bottom: 16px;">'
            .'<tr><td style="padding: 12px 16px; font-size: 14px; line-height: 1.5; color: '.self::META.';">'
            .$this->escape($copyLink).'<br />'
            .'<a href="'.$this->escape($link).'" style="color: '.self::BLUE.'; word-break: break-all;">'.$this->escape($link).'</a>'
            .'</td></tr></table>'
            .'<p style="margin: 0; font-size: 14px; color: '.self::META.';">'.$this->escape($sentTo).'</p>';

        $text = implode("\n", [
            $label,
            trim($this->language->__('email_notifications.hi')),
            '',
            $intro,
            '',
            $button.': '.$link,
            '',
            $sentTo,
        ]);

        return ['headline' => $headline, 'html' => $html, 'text' => $text];
    }

    private function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

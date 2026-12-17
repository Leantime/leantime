<?php

namespace Leantime\Domain\Auth\Services;

use Leantime\Core\Language as LanguageCore;
use Leantime\Core\Support\LinkEmail;

/**
 * The password reset email: what was asked for and on which workspace, one button, the link
 * written out, what to do if you didn't ask, and who it was sent to ({@see LinkEmail} draws it).
 *
 * It names the workspace's own address and no hosted-only feature, so it reads the same on
 * Leantime Cloud and on a self-hosted install.
 */
class PasswordResetEmail
{
    public function __construct(private LanguageCore $language) {}

    /**
     * Builds the password reset email.
     *
     * @param  string  $link  The reset link.
     * @param  string  $recipient  The account's email address.
     * @param  mixed  $workspaceName  companysettings.sitename as stored; its address stands in without one.
     * @return array{headline: string, html: string, text: string}
     */
    public function build(string $link, string $recipient, mixed $workspaceName = null): array
    {
        // Every sentence gets the same two values (%1$s workspace, %2$s recipient), so a
        // translation can use either of them in any order.
        // Without a workspace name, the sentences that would name it have their own wording
        // (the link still shows the address).
        $name = LinkEmail::workspaceName($workspaceName);
        $values = [$name, $recipient];
        $key = fn (string $part): string => 'email_notifications.password_reset_'.$part.($name === '' ? '_unnamed' : '');

        return LinkEmail::build(
            label: $this->language->__('email_notifications.password_reset_label'),
            greeting: $this->language->__('email_notifications.link_email_hi'),
            intro: vsprintf($this->language->__($key('intro')), $values),
            button: $this->language->__('email_notifications.password_reset_button'),
            link: $link,
            copyLink: $this->language->__('email_notifications.password_reset_copy_link'),
            // One light line, then how long the link works (worth seeing, so under the button,
            // not in the small print).
            after: [
                vsprintf($this->language->__('email_notifications.password_reset_aside'), $values),
                vsprintf($this->language->__('email_notifications.password_reset_expires'), $values),
            ],
            closing: [vsprintf($this->language->__('email_notifications.password_reset_not_you'), $values)],
            preview: vsprintf($this->language->__($key('preview')), $values),
            // The nameplate shows which workspace the password is for.
            place: $name,
        );
    }
}

<?php

namespace Leantime\Domain\Users\Services;

use Leantime\Core\Language as LanguageCore;
use Leantime\Core\Support\LinkEmail;

/**
 * The email that invites someone to set the password for their new Leantime account: who set the
 * account up, the workspace as a nameplate (name and address), one button, then what Leantime is
 * ({@see LinkEmail} draws it).
 *
 * It names the workspace's own address and no hosted-only feature, so it reads the same on
 * Leantime Cloud and on a self-hosted install.
 */
class InviteEmail
{
    public function __construct(private LanguageCore $language) {}

    /**
     * Builds the invite email.
     *
     * @param  string  $link  The set-your-password link.
     * @param  string  $inviter  Who set the account up, as shown to the recipient ("Jo (jo@example.com)").
     * @param  string  $recipient  The recipient's email address.
     * @param  mixed  $workspaceName  companysettings.sitename as stored; its address stands in without one.
     * @return array{headline: string, html: string, text: string}
     */
    public function build(string $link, string $inviter, string $recipient, mixed $workspaceName = null): array
    {
        // Every sentence gets the same three values (%1$s workspace, %2$s inviter, %3$s recipient),
        // so a translation can use any of them in any order.
        // Without a workspace name, the sentences that would name it have their own wording
        // (the link still shows the address).
        $name = LinkEmail::workspaceName($workspaceName);
        $values = [$name, $inviter, $recipient];
        $key = fn (string $part): string => 'email_notifications.user_invite_'.$part.($name === '' ? '_unnamed' : '');

        return LinkEmail::build(
            label: $this->language->__('email_notifications.user_invite_label'),
            greeting: $this->language->__('email_notifications.hi'),
            intro: vsprintf($this->language->__($key('intro')), $values),
            button: $this->language->__('email_notifications.user_invite_button'),
            link: $link,
            copyLink: $this->language->__('email_notifications.user_invite_copy_link'),
            preview: vsprintf($this->language->__($key('preview')), $values),
            // The nameplate shows the workspace's name (if it has one) and its address.
            place: $name,
            // Someone a teammate invites may not know the product yet, so what Leantime is goes
            // in the message, not the small print. Then one light line, like the sign-up email.
            after: [
                vsprintf($this->language->__($key('about')), $values),
                vsprintf($this->language->__('email_notifications.user_invite_aside'), $values),
            ],
            footer: $this->language->__('email_notifications.user_invite_footer'),
        );
    }
}

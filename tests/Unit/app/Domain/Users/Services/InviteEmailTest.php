<?php

namespace Unit\app\Domain\Users\Services;

use Leantime\Core\Language as LanguageCore;
use Leantime\Domain\Users\Services\InviteEmail;
use Unit\TestCase;

/**
 * The invite email names the workspace address and who set the account up, has one button,
 * writes the link out in full and escapes everything it puts into the HTML.
 */
class InviteEmailTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private function build(string $inviter = 'Jo (jo@example.com)'): array
    {
        $strings = [
            'email_notifications.hi' => 'Hi, ',
            'email_notifications.user_invite_label' => 'Your Leantime account',
            'email_notifications.user_invite_intro' => 'Your account on %1$s is ready. %2$s set it up for you.',
            'email_notifications.user_invite_button' => 'Set your password',
            'email_notifications.user_invite_copy_link' => 'Copy this link:',
            'email_notifications.user_invite_sent_to' => 'This email was sent to %3$s.',
        ];

        $language = $this->make(LanguageCore::class, ['__' => fn (string $key) => $strings[$key] ?? $key]);

        return (new InviteEmail($language))->build('https://acme.example.com/auth/userInvite/abc', $inviter, 'new@example.com');
    }

    public function test_the_email_names_the_workspace_and_the_inviter(): void
    {
        $email = $this->build();

        $this->assertStringContainsString('Your account on acme.example.com is ready. Jo (jo@example.com) set it up for you.', $email['html']);
        $this->assertStringContainsString('This email was sent to new@example.com.', $email['html']);
    }

    public function test_the_link_is_a_button_and_written_out(): void
    {
        $email = $this->build();

        $this->assertSame(2, substr_count($email['html'], 'href="https://acme.example.com/auth/userInvite/abc"'));
        $this->assertStringContainsString('>https://acme.example.com/auth/userInvite/abc</a>', $email['html']);
        $this->assertStringContainsString('Set your password: https://acme.example.com/auth/userInvite/abc', $email['text']);
    }

    public function test_the_inviter_name_is_escaped(): void
    {
        $email = $this->build('<b>Jo</b>');

        $this->assertStringNotContainsString('<b>Jo</b>', $email['html']);
        $this->assertStringContainsString('&lt;b&gt;Jo&lt;/b&gt;', $email['html']);
    }
}

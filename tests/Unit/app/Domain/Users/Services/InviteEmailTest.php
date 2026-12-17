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

    private function build(string $inviter = 'Jo (jo@example.com)', mixed $workspaceName = null): array
    {
        $strings = [
            'email_notifications.hi' => 'Hi, ',
            'email_notifications.user_invite_label' => 'Your Leantime account',
            'email_notifications.user_invite_intro' => 'Your account on %1$s is ready. %2$s set it up for you.',
            'email_notifications.user_invite_button' => 'Set your password',
            'email_notifications.user_invite_copy_link' => 'Copy this link:',
            'email_notifications.user_invite_preview' => '%2$s set it up for you.',
            'email_notifications.user_invite_intro_unnamed' => 'Your Leantime account is ready. %2$s set it up for you.',
            'email_notifications.user_invite_preview_unnamed' => '%2$s set it up for you.',
        ];

        $language = $this->make(LanguageCore::class, ['__' => fn (string $key) => $strings[$key] ?? $key]);

        return (new InviteEmail($language))->build('https://acme.example.com/auth/userInvite/abc', $inviter, 'new@example.com', $workspaceName);
    }

    public function test_the_email_names_the_workspace_and_the_inviter(): void
    {
        $email = $this->build();

        $this->assertStringContainsString('Your Leantime account is ready. Jo (jo@example.com) set it up for you.', $email['html']);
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

    public function test_the_workspace_name_is_used_when_set(): void
    {
        $email = $this->build('Jo', 'Corner Caf&eacute;');

        $this->assertStringContainsString('Your account on Corner Café is ready.', $email['html']);
        $this->assertStringNotContainsString('acme.example.com is ready', $email['html']);
    }

    public function test_the_inbox_preview_is_hidden_and_comes_first(): void
    {
        $email = $this->build('Jo');

        $this->assertMatchesRegularExpression('/^<span style="display: none;[^"]*">Jo set it up for you\./', $email['headline']);
        $this->assertStringNotContainsString('set it up for you.&', $email['text']);
    }

    public function test_the_english_email_says_who_just_set_it_up_first(): void
    {
        $strings = parse_ini_file(APP_ROOT.'/app/Language/en-US.ini', false, INI_SCANNER_RAW);
        $language = $this->make(LanguageCore::class, ['__' => fn (string $key) => $strings[$key] ?? $key]);
        $email = (new InviteEmail($language))->build('https://acme.example.com/auth/userInvite/abc', 'Jo', 'new@example.com', 'Corner Caf&eacute;');

        $this->assertStringContainsString('Jo just set up your account for Corner Café. Set your password to sign in.', $email['html']);
        $this->assertMatchesRegularExpression('/^<span style="display: none;[^"]*">Jo just set up your Leantime account for Corner Café\./', $email['headline']);
        $this->assertStringContainsString('Leantime is the project management tool your team at Corner Café uses. It keeps projects, to-dos and your plan for the week in one calm place', $email['html']);
        $this->assertLessThan(strpos($email['html'], 'bgcolor='), strpos($email['html'], 'Leantime is the project management tool'), 'what Leantime is goes in the message, above the button');
        $this->assertStringNotContainsString('This email was sent to', $email['html'], 'mail apps already show the address');
    }

    public function test_the_default_name_leantime_counts_as_no_name(): void
    {
        $email = $this->build('Jo', 'Leantime');

        $this->assertStringContainsString('Your Leantime account is ready.', $email['html'], 'the wording without a name');
        $this->assertStringNotContainsString('on Leantime', $email['html']);
    }

    public function test_the_english_email_without_a_name_never_names_one(): void
    {
        $strings = parse_ini_file(APP_ROOT.'/app/Language/en-US.ini', false, INI_SCANNER_RAW);
        $language = $this->make(LanguageCore::class, ['__' => fn (string $key) => $strings[$key] ?? $key]);
        $email = (new InviteEmail($language))->build('https://acme.example.com/auth/userInvite/abc', 'Jo', 'new@example.com', false);

        $this->assertStringContainsString('Jo just set up your Leantime account. Set your password to sign in.', $email['html']);
        $this->assertStringContainsString('Leantime is the project management tool your team uses.', $email['html']);
        $this->assertStringNotContainsString('team at', $email['html']);
        $this->assertStringContainsString('>https://acme.example.com/auth/userInvite/abc</a>', $email['html'], 'the address still shows in the link');
    }

    public function test_the_one_time_link_is_never_tracked(): void
    {
        $email = $this->build();

        // Amazon SES leaves links marked ses:no-track out of its click tracking.
        $this->assertSame(2, substr_count($email['html'], '<a ses:no-track href="https://acme.example.com/auth/userInvite/abc"'));
        $this->assertStringNotContainsString('ses:no-track', $email['text']);
    }

    public function test_it_follows_the_email_style(): void
    {
        $email = $this->build();

        $this->assertMatchesRegularExpression('/<h1 style="[^"]*font-size: 26px;[^"]*color: #004766;[^"]*">Your Leantime account<\/h1>/', $email['headline']);
        $this->assertStringContainsString('font-size: 16px; line-height: 1.6; color: #212121;', $email['html']);
        $this->assertLessThan(strpos($email['html'], 'bgcolor='), strpos($email['html'], 'border-top: 1px solid #ededed'), 'a faint line comes before the button');
        $this->assertLessThan(strpos($email['html'], 'Copy this link:'), strpos($email['html'], 'bgcolor='), 'the written-out link comes after the button');
    }

    public function test_a_sign_off_goes_under_the_button_and_into_the_text(): void
    {
        $email = \Leantime\Core\Support\LinkEmail::build('Title', 'Hi there,', 'Intro.', 'Go', 'https://x.example.com/a', 'Copy:', ['Sent to a@example.com.'], '', ['Gloria', 'Co-founder, Leantime']);

        $this->assertLessThan(strpos($email['html'], '>Gloria</p>'), strpos($email['html'], 'bgcolor='));
        $this->assertLessThan(strpos($email['html'], 'Copy:'), strpos($email['html'], 'Co-founder, Leantime'));
        $this->assertStringContainsString("Go: https://x.example.com/a\n\nGloria\nCo-founder, Leantime\n\nSent to a@example.com.", $email['text']);
    }

    public function test_the_small_print_stays_short(): void
    {
        $email = \Leantime\Core\Support\LinkEmail::build('Title', 'Hi,', ['One.', 'Two.'], 'Go', 'https://x.example.com/a', 'Copy:', ['First note.', 'Second note.']);

        $this->assertStringContainsString('>First note. Second note.</p>', $email['html'], 'closing sentences share one paragraph');
        $this->assertSame(2, substr_count($email['html'], 'font-size: 15px;'), 'the link line and one note line');
        $this->assertStringContainsString("Title\nHi,\n\nOne.\n\nTwo.\n\nGo: https://x.example.com/a\n\nFirst note. Second note.", $email['text']);
    }
}

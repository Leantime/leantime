<?php

namespace Unit\app\Domain\Auth\Services;

use Leantime\Core\Language as LanguageCore;
use Leantime\Core\Mailer;
use Leantime\Domain\Auth\Services\PasswordResetEmail;
use Unit\TestCase;

/**
 * The password reset email says what happened, shows which workspace it's for on a nameplate,
 * has one button, writes the link out under the card, says what to do if you didn't ask, and
 * carries the same words in its plain-text part.
 */
class PasswordResetEmailTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private function build(string $recipient = 'jane@example.com', mixed $workspaceName = null): array
    {
        $strings = parse_ini_file(APP_ROOT.'/app/Language/en-US.ini', false, INI_SCANNER_RAW);
        $language = $this->make(LanguageCore::class, ['__' => fn (string $key) => $strings[$key] ?? $key]);

        return (new PasswordResetEmail($language))->build('https://acme.example.com/auth/resetPw/abc123', $recipient, $workspaceName);
    }

    public function test_the_email_says_what_happened_and_which_workspace(): void
    {
        $email = $this->build();

        $this->assertStringContainsString('>Reset your password</h1>', $email['html']);
        $this->assertStringContainsString('You (or someone with your email address) just asked to reset your password for this workspace:', $email['html']);
        $this->assertStringContainsString('>acme<wbr>.example<wbr>.com</p>', $email['html'], 'the nameplate shows the address, wrapping only before a dot');
        $this->assertStringContainsString('Didn&#039;t ask for this? You can ignore this email. Your password stays the same.', $email['html']);
        $this->assertStringNotContainsString("\n", $email['html']);
    }

    public function test_it_is_a_whole_email_with_the_workspace_logo(): void
    {
        $email = $this->build();

        $this->assertSame('', $email['headline'], 'sent without the notification frame');
        $this->assertStringContainsString('src="'.Mailer::LOGO_SRC.'"', $email['html']);
        $this->assertStringNotContainsString('You got this email because', $email['html'], 'the first sentence already says why');
    }

    public function test_the_button_and_the_written_out_link(): void
    {
        $email = $this->build();

        $this->assertSame(2, substr_count($email['html'], '<a ses:no-track href="https://acme.example.com/auth/resetPw/abc123"'));
        $this->assertStringContainsString('>Choose a new password</a>', $email['html']);
        $this->assertStringContainsString('bgcolor="#006c9e"', $email['html'], 'a filled button mail apps keep in dark mode');
    }

    public function test_the_plain_text_part_carries_the_words_and_the_link(): void
    {
        $email = $this->build();

        $this->assertStringStartsWith("Reset your password\n\nHi,\n\nYou (or someone with your email address) just asked to reset your password for this workspace:\n\nacme.example.com", $email['text']);
        $this->assertStringContainsString('Choose a new password: https://acme.example.com/auth/resetPw/abc123', $email['text']);
        $this->assertStringContainsString("Choose a new password: https://acme.example.com/auth/resetPw/abc123\n\nIt happens. That's why this button exists.\n\nThis link works for 1 hour.\n\nDidn't ask for this?", $email['text'], 'a light line, then how long it works, right after the button');
        $this->assertStringNotContainsString('<', $email['text']);
    }

    public function test_the_address_typed_on_the_form_never_reaches_the_email(): void
    {
        $email = $this->build('<b>jane</b>@example.com');

        $this->assertStringNotContainsString('jane', $email['html']);
        $this->assertStringNotContainsString('jane', $email['text']);
    }

    public function test_the_inbox_preview_is_hidden_and_comes_first(): void
    {
        $email = $this->build();

        $this->assertMatchesRegularExpression('/^<div style="display: none;[^"]*">You asked to reset your Leantime password\. This link works for 1 hour\./', $email['html']);
        $this->assertStringNotContainsString('You asked to reset', $email['text'], 'the preview is only for the inbox list');
    }

    public function test_the_workspace_name_goes_on_the_nameplate(): void
    {
        // Stored as the company settings form stores it: htmlspecialchars(addslashes(...)).
        $email = $this->build('jane@example.com', htmlspecialchars(addslashes("Sam's Café & Co")));

        $this->assertStringContainsString('>Sam&#039;s Café &amp; Co</p>', $email['html']);
        $this->assertStringContainsString("Sam's Café & Co\nacme.example.com", $email['text']);
    }
}

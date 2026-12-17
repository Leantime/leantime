<?php

namespace Unit\app\Domain\Auth\Services;

use Leantime\Core\Language as LanguageCore;
use Leantime\Domain\Auth\Services\PasswordResetEmail;
use Unit\TestCase;

/**
 * The password reset email names the workspace address, has one button, writes the link out in
 * full, says what to do if you didn't ask, and carries the same words in its plain-text part.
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

    public function test_the_email_names_the_workspace_and_says_what_to_do(): void
    {
        $email = $this->build();

        $this->assertStringContainsString('>Reset your password</h1>', $email['headline']);
        $this->assertStringContainsString('You (or someone with your email address) just asked to reset your Leantime password. If it was you, choose a new password.', $email['html']);
        $this->assertStringContainsString('Didn&#039;t ask for this? You can ignore this email. Your password stays the same.', $email['html']);
        $this->assertStringNotContainsString('This email was sent to', $email['html'], 'mail apps already show the address');
        $this->assertStringContainsString('This link works for 1 hour. Didn&#039;t ask for this?', $email['html'], 'one short note line');
        $this->assertStringNotContainsString("\n", $email['html'], 'the mailer turns newlines into breaks');
    }

    public function test_the_link_is_a_button_and_written_out(): void
    {
        $email = $this->build();

        $this->assertSame(2, substr_count($email['html'], 'href="https://acme.example.com/auth/resetPw/abc123"'));
        $this->assertStringContainsString('>Choose a new password</a>', $email['html']);
        $this->assertStringContainsString('>https://acme.example.com/auth/resetPw/abc123</a>', $email['html']);
        $this->assertStringContainsString('bgcolor="#006c9e"', $email['html'], 'a filled button mail apps keep in dark mode');
    }

    public function test_the_plain_text_part_carries_the_words_and_the_link(): void
    {
        $email = $this->build();

        $this->assertStringStartsWith("Reset your password\nHi,\n\nYou (or someone with your email address) just asked to reset your Leantime password", $email['text']);
        $this->assertStringContainsString('Choose a new password: https://acme.example.com/auth/resetPw/abc123', $email['text']);
        $this->assertStringContainsString("Didn't ask for this?", $email['text']);
        $this->assertStringNotContainsString('<', $email['text']);
    }

    public function test_the_address_typed_on_the_form_never_reaches_the_email(): void
    {
        $email = $this->build('<b>jane</b>@example.com');

        $this->assertStringNotContainsString('jane', $email['html']);
        $this->assertStringNotContainsString('jane', $email['text']);
    }

    public function test_it_says_how_long_the_link_works_and_previews_it_in_the_inbox(): void
    {
        $email = $this->build();

        $this->assertStringContainsString('This link works for 1 hour.', $email['html']);
        $this->assertStringContainsString('This link works for 1 hour.', $email['text']);
        $this->assertMatchesRegularExpression('/^<span style="display: none;[^"]*">You asked to reset your Leantime password\. This link works for 1 hour\./', $email['headline'], 'a hidden inbox preview comes first');
        $this->assertStringNotContainsString('You asked to reset', $email['text'], 'the preview is only for the inbox list');
    }

    public function test_the_workspace_name_is_used_when_set(): void
    {
        // Stored as the company settings form stores it: htmlspecialchars(addslashes(...)).
        $email = $this->build('jane@example.com', htmlspecialchars(addslashes("Sam's Café & Co")));

        $this->assertStringContainsString('your password for Sam&#039;s Café &amp; Co.', $email['html']);
        $this->assertStringContainsString("your password for Sam's Café & Co.", $email['text']);
    }
}

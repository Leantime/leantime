<?php

namespace Unit\app\Domain\Users\Services;

use Leantime\Core\Language as LanguageCore;
use Leantime\Core\Mailer;
use Leantime\Core\Support\LinkEmail;
use Leantime\Domain\Users\Services\InviteEmail;
use Unit\TestCase;

/**
 * The invite email says who set the account up, shows the workspace on a nameplate, has one
 * button, says what Leantime is, writes the link out under the card and escapes everything it
 * puts into the HTML.
 */
class InviteEmailTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private function build(string $inviter = 'Jo (jo@example.com)', mixed $workspaceName = null): array
    {
        $strings = parse_ini_file(APP_ROOT.'/app/Language/en-US.ini', false, INI_SCANNER_RAW);
        $language = $this->make(LanguageCore::class, ['__' => fn (string $key) => $strings[$key] ?? $key]);

        return (new InviteEmail($language))->build('https://acme.example.com/auth/userInvite/abc', $inviter, 'new@example.com', $workspaceName);
    }

    public function test_it_says_who_set_it_up_and_shows_the_workspace(): void
    {
        $email = $this->build('Jo', 'Corner Caf&eacute;');

        $this->assertStringContainsString('>Set up your Leantime account</h1>', $email['html']);
        $this->assertStringContainsString('Jo just set up your Leantime account. This is where your team works:', $email['html']);
        $this->assertStringContainsString('>Corner Café</p>', $email['html']);
        $this->assertStringContainsString('>acme<wbr>.example<wbr>.com</p>', $email['html']);
        $this->assertStringContainsString('Leantime is the project management tool your team at Corner Café uses.', $email['html']);
        $this->assertLessThan(strpos($email['html'], 'Leantime is the project management tool'), strpos($email['html'], 'bgcolor='), 'what Leantime is comes after the button');
        $this->assertLessThan(strpos($email['html'], 'The setup is already done. You just need a password.'), strpos($email['html'], 'Leantime is the project management tool'), 'then one light line');
    }

    public function test_without_a_name_the_nameplate_shows_only_the_address(): void
    {
        $email = $this->build('Jo', false);

        $this->assertStringContainsString('>acme<wbr>.example<wbr>.com</p>', $email['html']);
        $this->assertStringContainsString('Leantime is the project management tool your team uses.', $email['html']);
        $this->assertStringNotContainsString('team at', $email['html']);
    }

    public function test_the_default_name_leantime_counts_as_no_name(): void
    {
        $email = $this->build('Jo', 'Leantime');

        $this->assertStringNotContainsString('>Leantime</p>', $email['html']);
        $this->assertStringNotContainsString('team at Leantime', $email['html']);
    }

    public function test_the_link_is_a_button_and_written_out_and_never_tracked(): void
    {
        $email = $this->build();

        // Amazon SES leaves links marked ses:no-track out of its click tracking.
        $this->assertSame(2, substr_count($email['html'], '<a ses:no-track href="https://acme.example.com/auth/userInvite/abc"'));
        $this->assertStringContainsString('>https://acme.example.com/auth/userInvite/abc</a>', $email['html']);
        $this->assertStringContainsString('Set your password: https://acme.example.com/auth/userInvite/abc', $email['text']);
        $this->assertStringNotContainsString('ses:no-track', $email['text']);
    }

    public function test_it_is_a_whole_email_with_the_workspace_logo_and_why_it_came(): void
    {
        $email = $this->build();

        $this->assertSame('', $email['headline']);
        $this->assertStringContainsString('src="'.Mailer::LOGO_SRC.'"', $email['html']);
        $this->assertStringContainsString('You got this email because someone added you to Leantime.', $email['html']);
        $this->assertStringContainsString('You got this email because someone added you to Leantime.', $email['text']);
    }

    public function test_the_inviter_name_is_escaped(): void
    {
        $email = $this->build('<b>Jo</b>');

        $this->assertStringNotContainsString('<b>Jo</b>', $email['html']);
        $this->assertStringContainsString('&lt;b&gt;Jo&lt;/b&gt;', $email['html']);
    }

    public function test_the_inbox_preview_is_hidden_and_comes_first(): void
    {
        $email = $this->build('Jo', 'Corner Caf&eacute;');

        $this->assertMatchesRegularExpression('/^<div style="display: none;[^"]*">Jo just set up your Leantime account for Corner Café\./', $email['html']);
        $this->assertStringNotContainsString('for Corner Café. Set', $email['text']);
    }

    public function test_the_layout_keeps_one_left_edge_and_short_small_print(): void
    {
        $email = LinkEmail::build('Title', 'Hi,', ['One.', 'Two.'], 'Go', 'https://x.example.com/a', 'Open', ['First note.', 'Second note.'], footer: 'Why it came.');

        $this->assertStringNotContainsString('align="center" cellpadding', $email['html'], 'the button sits on the left edge');
        $this->assertStringContainsString('First note. Second note. Why it came.', $email['html'], 'the small print is one line after the link');
        $this->assertStringNotContainsString('<wbr>', $email['html'], 'no nameplate unless asked for');
        $this->assertSame("Title\n\nHi,\n\nOne.\n\nTwo.\n\nGo: https://x.example.com/a\n\nFirst note. Second note.\nWhy it came.", $email['text']);
    }

    public function test_a_sign_off_and_lines_after_the_button(): void
    {
        $email = LinkEmail::build('Title', 'Hi there,', 'Intro.', 'Go', 'https://x.example.com/a', 'Open', signOff: ['Gloria', 'Co-founder, Leantime'], place: 'Corner Café', after: 'Your to-do list is empty right now.');

        $html = $email['html'];
        $this->assertLessThan(strpos($html, '>Corner Café</p>'), strpos($html, '>Intro.</p>'));
        $this->assertLessThan(strpos($html, 'bgcolor="#006c9e"'), strpos($html, '>Corner Café</p>'));
        $this->assertLessThan(strpos($html, 'Your to-do list'), strpos($html, 'bgcolor="#006c9e"'));
        $this->assertLessThan(strpos($html, '>Gloria</p>'), strpos($html, 'Your to-do list'));
        $this->assertStringContainsString("Go: https://x.example.com/a\n\nYour to-do list is empty right now.\n\nGloria\nCo-founder, Leantime", $email['text']);
    }
}

<?php

namespace Unit\app\Core;

use Leantime\Core\Mailer;

/**
 * Every email gets a plain-text part built from its HTML, so strict mail filters don't
 * score it as HTML-only mail. Links keep their address in the plain text.
 */
final class MailerHtmlToTextTest extends \Unit\TestCase
{
    use \Codeception\Test\Feature\Stub;

    public function test_a_button_link_keeps_its_address(): void
    {
        $html = "Click below:<br /><br /><a href='https://acme.leantime.io/auth/userInvite/abc' style='color:#fff'>Set your password</a>";

        $this->assertSame(
            "Click below:\n\nSet your password: https://acme.leantime.io/auth/userInvite/abc",
            Mailer::htmlToText($html)
        );
    }

    public function test_a_link_that_shows_its_own_address_is_not_repeated(): void
    {
        $this->assertSame(
            'Go to https://acme.leantime.io now',
            Mailer::htmlToText('Go to <a href="https://acme.leantime.io">https://acme.leantime.io</a> now')
        );
    }

    public function test_mailto_links_show_the_address_only(): void
    {
        $this->assertSame('Write to a@b.co', Mailer::htmlToText('Write to <a href="mailto:a@b.co">a@b.co</a>'));
    }

    public function test_entities_are_decoded_and_tags_removed(): void
    {
        $this->assertSame(
            "Tom & Jerry's plan: https://x.io/a?b=1&c=2\n\nNext",
            Mailer::htmlToText("<p>Tom &amp; Jerry&#39;s <a href='https://x.io/a?b=1&amp;c=2'>plan</a></p><br /><div>Next</div>")
        );
    }

    public function test_a_broken_line_break_tag_still_breaks_the_line(): void
    {
        $this->assertSame("One\n\nTwo", Mailer::htmlToText('One<br /<br />Two'));
    }

    public function test_escaped_text_in_a_link_is_decoded_only_once(): void
    {
        $this->assertSame(
            'Review <token>: https://x.io/?name=&copy;',
            Mailer::htmlToText('<a href="https://x.io/?name=&amp;copy;">Review &lt;token&gt;</a>')
        );
    }

    public function test_letters_outside_ascii_are_never_split(): void
    {
        $text = Mailer::htmlToText('<p>Anna Dąbrowski mentioned you</p><p>Чтобы отписаться от таких уведомлений</p>');

        $this->assertSame("Anna Dąbrowski mentioned you\nЧтобы отписаться от таких уведомлений", $text);
        $this->assertTrue(mb_check_encoding($text, 'UTF-8'));
    }

    public function test_cells_side_by_side_stay_apart(): void
    {
        $this->assertSame(
            "Due  Friday\nProject  Website",
            Mailer::htmlToText('<table><tr><th>Due</th><td>Friday</td></tr><tr><td>Project</td><td>Website</td></tr></table>')
        );
    }

    public function test_styles_scripts_and_comments_are_left_out(): void
    {
        $this->assertSame(
            'Hello',
            Mailer::htmlToText('<head><title>T</title></head><style>p{color:red}</style><!--[if mso]><table><tr><td><![endif]--><p>Hello</p><script>x()</script>')
        );
    }

    public function test_without_the_frame_the_plain_text_has_only_the_message(): void
    {
        $sent = new class extends \PHPMailer\PHPMailer\PHPMailer
        {
            public function send()
            {
                return true;
            }
        };
        app()->instance(\Leantime\Core\Http\TrustedAppUrl::class, $this->make(\Leantime\Core\Http\TrustedAppUrl::class, ['forLinks' => fn (): string => 'https://pm.example.test']));

        $mailer = (new \ReflectionClass(Mailer::class))->newInstanceWithoutConstructor();
        $set = function (string $property, mixed $value) use ($mailer): void {
            $reflection = new \ReflectionProperty(Mailer::class, $property);
            $reflection->setValue($mailer, $value);
        };
        $set('mailAgent', $sent);
        $set('emailDomain', 'noreply@example.test');
        $set('language', $this->make(\Leantime\Core\Language::class, ['__' => fn (string $key): string => $key === 'email_notifications.hi' ? 'Hi, ' : 'unsubscribe from these']));
        $set('logo', 'https://example.test/logo.png');
        $set('companyColor', '#006c9e');
        $mailer->subject = 'Test email';
        $mailer->context = 'test';
        $mailer->setHtml('<p>This is a <strong>test</strong> email.</p>', true);

        $this->assertTrue($mailer->sendMail(['to@example.test'], 'Leantime'));
        $this->assertSame('This is a test email.', $sent->AltBody, 'no greeting or unsubscribe line the HTML part does not have');
    }

    public function test_an_email_says_which_language_it_is_in(): void
    {
        $this->assertSame('<div lang="de"><p>Hallo</p></div>', Mailer::withLanguage('<p>Hallo</p>', 'de'));
        $this->assertSame('<div lang="fr-CH"><p>Salut</p></div>', Mailer::withLanguage('<p>Salut</p>', 'fr-CH'));
        // No language.code in the file: the key comes back, which is not a language.
        $this->assertSame('<p>Hi</p>', Mailer::withLanguage('<p>Hi</p>', 'language.code'));
        $this->assertSame('Hallo', Mailer::htmlToText(Mailer::withLanguage('<p>Hallo</p>', 'de')));
    }
}

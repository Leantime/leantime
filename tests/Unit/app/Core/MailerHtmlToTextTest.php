<?php

namespace Unit\app\Core;

use Leantime\Core\Mailer;

/**
 * Every email gets a plain-text part built from its HTML, so strict mail filters don't
 * score it as HTML-only mail. Links keep their address in the plain text.
 */
class MailerHtmlToTextTest extends \Unit\TestCase
{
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
}

<?php

namespace Unit\app\Core\Support;

use Leantime\Core\Language as LanguageCore;
use Leantime\Core\Mailer;
use Leantime\Domain\Auth\Services\PasswordResetEmail;
use Leantime\Domain\Users\Services\InviteEmail;
use Unit\TestCase;

/**
 * Spam filters compare an email's plain-text part with its HTML. The account emails' plain-text
 * part carries every word the HTML shows, the full link, and nothing the HTML hides, and the
 * HTML hides nothing but the inbox preview (with display:none only: no tiny or invisible text).
 */
final class LinkEmailPlainTextTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /** @return array<string, array{html: string, text: string}> */
    private function emails(): array
    {
        $strings = parse_ini_file(APP_ROOT.'/app/Language/en-US.ini', false, INI_SCANNER_RAW);
        $language = $this->make(LanguageCore::class, ['__' => fn (string $key) => $strings[$key] ?? $key]);

        return [
            'invite' => (new InviteEmail($language))->build('https://acme.example.com/auth/userInvite/abc', 'Jo', 'new@example.com', 'Corner Caf&eacute;'),
            'reset' => (new PasswordResetEmail($language))->build('https://acme.example.com/auth/resetPw/abc123', 'jane@example.com', 'Corner Caf&eacute;'),
        ];
    }

    /** The words a reader sees, in order, without the hidden preview. */
    private static function words(string $text): array
    {
        preg_match_all("/[\\p{L}\\p{N}'’-]+/u", $text, $m);

        return array_map(fn (string $w): string => mb_strtolower($w), $m[0]);
    }

    public function test_the_plain_text_part_says_everything_the_html_shows(): void
    {
        foreach ($this->emails() as $name => $email) {
            $visible = preg_replace('/<div style="display: none;[^"]*">.*?<\/div>/s', '', $email['html']);
            $visible = Mailer::htmlToText(str_replace('<wbr>', '', $visible));
            // "Button not working? Open <link>" is for HTML only: plain text has no button, and
            // its link already follows the button's words.
            $visible = preg_replace('#^Button not working\? Open:? https://\S+\s*#m', '', $visible);

            $this->assertSame(self::words($visible), self::words($email['text']), $name.': the same words in the same order');
        }
    }

    public function test_the_full_link_is_in_the_plain_text_on_its_own(): void
    {
        foreach ($this->emails() as $name => $email) {
            $this->assertMatchesRegularExpression('#: https://acme\.example\.com/auth/\S+$#m', $email['text'], $name);
            $this->assertStringNotContainsString('&', $email['text'], $name.': no HTML entities');
        }
    }

    public function test_nothing_is_hidden_with_tricks_filters_score(): void
    {
        foreach ($this->emails() as $name => $email) {
            $this->assertStringNotContainsString('font-size: 1px; line-height: 1px; color: #ffffff', $email['html'], $name);
            $this->assertStringNotContainsString('&#8203;', $email['html'], $name.': no runs of invisible characters');
            $this->assertStringNotContainsString('opacity: 0', $email['html'], $name);
            $this->assertSame(1, substr_count($email['html'], 'display: none'), $name.': only the inbox preview is hidden');
        }
    }
}

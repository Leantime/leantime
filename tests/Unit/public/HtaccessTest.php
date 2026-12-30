<?php

namespace Unit\public;

use PHPUnit\Framework\Attributes\DataProvider;
use Unit\TestCase;

/**
 * A host can miss an Apache module. A rule that needs it answers every page with an error 500 then,
 * so the rules for zipped files and for the time browsers keep them stand inside <IfModule>.
 */
final class HtaccessTest extends TestCase
{
    public function test_rules_that_need_an_extra_module_are_only_read_when_it_is_there(): void
    {
        $rules = (string) file_get_contents(APP_ROOT.'/public/.htaccess');
        $this->assertStringContainsString('AddOutputFilterByType DEFLATE', $rules);
        $this->assertStringContainsString('Header set Cache-Control', $rules);

        do {
            $rules = (string) preg_replace('/<IfModule [^>]+>(?:(?!<IfModule).)*?<\/IfModule>/s', '', $rules, -1, $count);
        } while ($count > 0);

        $this->assertStringNotContainsString('AddOutputFilterByType', $rules);
        $this->assertStringNotContainsString('Header set', $rules);
        $this->assertStringContainsString('RewriteRule ^ index.php [L,QSA]', $rules);
    }

    /**
     * @dataProvider addresses
     */
    #[DataProvider('addresses')]
    public function test_only_scripts_and_styles_can_be_kept_for_a_week(string $path, bool $kept): void
    {
        $rules = (string) file_get_contents(APP_ROOT.'/public/.htaccess');
        $this->assertSame(1, preg_match('/^RewriteCond %\{QUERY_STRING\} \(\^\|&\)v=\R+RewriteRule (\S+) - \[E=LEANTIME_VERSIONED:1\]$/m', $rules, $rule), 'only addresses with a version');

        $this->assertSame($kept, preg_match('~'.$rule[1].'~', $path) === 1, $path);
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function addresses(): array
    {
        return [
            'script' => ['dist/js/compiled-app.3.19.1.min.js', true],
            'style' => ['dist/css/main.3.19.1.min.css', true],
            'theme style' => ['theme/default/css/light.css', true],
            'theme script' => ['theme/minimal/js/theme.js', true],
            'theme settings' => ['theme/default/theme.ini', false],
            'a page' => ['tickets/showKanban', false],
            'uploaded file' => ['userfiles/site.css', false],
        ];
    }
}

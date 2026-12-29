<?php

namespace Unit\public;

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
}

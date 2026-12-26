<?php

namespace Unit\app\Core\Support;

use Leantime\Core\Events\EventDispatcher;
use Leantime\Core\Support\HelpLinks;
use Unit\TestCase;

/**
 * Error messages ask for a help link by problem. A problem without a page gets nothing, so a
 * message never carries a dead link.
 */
final class HelpLinksTest extends TestCase
{
    public function test_a_page_gets_a_link_and_the_command_line_an_address(): void
    {
        $url = 'https://docs.leantime.io/installation/common-issues/#install-incomplete';

        $this->assertStringContainsString('href="'.$url.'"', HelpLinks::forMessage('install-incomplete'));
        $this->assertSame('Help with this problem: '.$url, HelpLinks::forMessage('install-incomplete', asText: true));
        $this->assertSame('https://docs.leantime.io/installation/common-issues/#install-has-data', HelpLinks::url('install-has-data'));
    }

    public function test_a_problem_without_a_page_gets_nothing(): void
    {
        $this->assertSame('', HelpLinks::forMessage('no-such-problem'));
        $this->assertSame('', HelpLinks::forMessage(''));
    }

    public function test_the_plugin_messages_have_their_pages(): void
    {
        foreach ([
            'marketplace-unreachable' => '#marketplace-unreachable',
            'plugin-wont-enable' => '#plugin-wont-enable',
            'plugin-files-missing' => '#plugin-disappears-after-container-restart',
        ] as $problem => $section) {
            $this->assertSame('https://docs.leantime.io/installation/plugin-installation/'.$section, HelpLinks::url($problem));
        }
    }

    /**
     * The names the installer, the updater, the plugin pages and the commands ask with.
     */
    public function test_messages_get_their_link_through_the_filter(): void
    {
        include APP_ROOT.'/app/Domain/Help/register.php';

        foreach (['leantime.domain.install.template', 'leantime.domain.auth.controllers.resetpw.post', 'leantime.domain.plugins.templates.myapps', 'leantime.command'] as $context) {
            $this->assertStringContainsString(
                '#email-not-sent',
                EventDispatcher::dispatch_filter('problemHelp', '', ['problem' => 'email', 'format' => 'text'], $context),
                $context
            );
        }
    }
}

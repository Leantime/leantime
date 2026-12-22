<?php

namespace Unit\app\Domain\Plugins\Templates;

use Codeception\Test\Feature\Stub;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Plugins\Plugins;
use Leantime\Core\UI\Template;
use Unit\TestCase;

/**
 * Why a plugin could not be turned on, on the plugin page: the reason with one help link at most.
 */
class PluginProblemRenderTest extends TestCase
{
    use Stub;

    protected function setUp(): void
    {
        parent::setUp();

        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }

        // The view factory discovers plugin composer paths and can() checks the permission
        // engine; both hit the database, which unit tests do not have.
        $plugins = $this->createMock(Plugins::class);
        $plugins->method('getEnabledPluginPaths')->willReturn([]);
        app()->instance(Plugins::class, $plugins);

        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('currentUserCan')->willReturn(true);
        app()->instance(PermissionService::class, $permissions);
    }

    /** @return array<int, string> The addresses of the links in the message. */
    private function links(?string $helpUrl, bool $filterHasPages): array
    {
        view()->share('tpl', $this->make(Template::class, [
            'dispatchTplEvent' => null,
            'displayNotification' => '',
            'dispatchTplFilter' => fn (string $hook, mixed $payload, array $params = []) => $hook === 'problemHelp' && $filterHasPages
                ? '<p><a href="#'.$params['problem'].'">Help</a></p>'
                : $payload,
        ]));

        $html = view('plugins::myapps', [
            'layout' => 'global::layouts.blank', 'newPlugins' => [], 'installedPlugins' => [], 'unreadablePlugins' => [], 'autoUpdate' => false,
            'pluginProblem' => ['plugin' => 'Notes', 'message' => 'Reason <b>here</b>', 'help' => 'plugin-wont-enable', 'helpUrl' => $helpUrl],
        ])->render();

        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html);
        $xpath = new \DOMXPath($dom);

        $this->assertStringContainsString('Reason <b>here</b>', $xpath->query('//*[contains(@class, "lt-alert-text")]')->item(0)->textContent, 'the message is text, not HTML');

        return array_map(fn (\DOMElement $link) => $link->getAttribute('href'), iterator_to_array($xpath->query('//*[contains(@class, "lt-alert-text")]//a')));
    }

    public function test_the_help_link_comes_from_the_filter(): void
    {
        $this->assertSame(['#plugin-wont-enable'], $this->links(helpUrl: null, filterHasPages: true));
        $this->assertSame([], $this->links(helpUrl: null, filterHasPages: false), 'no link without a page');
    }

    public function test_the_marketplaces_own_help_page_takes_its_place(): void
    {
        $this->assertSame(['https://docs.leantime.io/x'], $this->links(helpUrl: 'https://docs.leantime.io/x', filterHasPages: true));
    }
}

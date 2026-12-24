<?php

namespace Unit\app\Domain\Plugins;

use Codeception\Test\Feature\Stub;
use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\UI\Template;
use Leantime\Domain\Plugins\Hxcontrollers\Details;
use Leantime\Domain\Plugins\Repositories\Plugins as PluginRepository;
use Leantime\Domain\Plugins\Services\Plugins;
use Unit\TestCase;

/**
 * The page for plugins has one name, "Plugins", in the menu, the title and the messages that point
 * to it, in every language.
 */
final class PluginsPageNameTest extends TestCase
{
    use Stub;

    public function test_every_language_uses_its_own_word_for_plugins(): void
    {
        foreach (array_diff(glob(APP_ROOT.'/app/Language/*.ini'), [APP_ROOT.'/app/Language/languagelist.ini']) as $file) {
            $strings = parse_ini_file($file, false, INI_SCANNER_RAW);
            $language = basename($file, '.ini');

            // A language without the title falls back to the English "Plugins".
            $title = $strings['headlines.plugins'] ?? 'Plugins';

            $this->assertNotEmpty($strings['links.plugin_store'] ?? '', $language);
            $this->assertNotEmpty($strings['links.manage_plugins'] ?? '', $language);
            if (isset($strings['menu.leantime_apps'])) {
                $this->assertSame($title, trim(strip_tags($strings['menu.leantime_apps'])), $language);
                $this->assertSame($title, $strings['menu.leantime_apps_tooltip'], $language);
            }

            // The message links to the "Manage" tab by its name.
            $this->assertStringContainsString("<a href='%s'>".$strings['links.manage_plugins'].'</a>', $strings['marketplace.installed'], $language);
        }
    }

    public function test_the_installed_message_links_to_the_plugins_page_of_this_installation(): void
    {
        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }

        $assigned = [];
        $controller = (new \ReflectionClass(Details::class))->newInstanceWithoutConstructor();
        $controller->tpl = $this->make(Template::class, ['assign' => function ($name, $value) use (&$assigned): void {
            $assigned[$name] = $value;
        }]);
        (new \ReflectionProperty($controller, 'incomingRequest'))->setValue($controller, IncomingRequest::create('/hx/plugins/details/install', 'POST', [
            'plugin' => ['identifier' => 'acme_notes', 'version' => '1.0.0', 'license' => 'typed-key'],
        ]));
        $controller->init($this->make(Plugins::class, [
            'pluginRepository' => $this->makeEmpty(PluginRepository::class, ['getAllPlugins' => []]),
            'installMarketplacePlugin' => null,
            'marketplaceUrl' => 'https://store.example',
            'isEnabled' => false,
        ]));

        $controller->install();

        $this->assertStringContainsString("href='".BASE_URL."/plugins/myapps'", $assigned['formNotification']);
    }
}

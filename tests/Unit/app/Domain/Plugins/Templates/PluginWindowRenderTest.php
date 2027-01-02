<?php

namespace Unit\app\Domain\Plugins\Templates;

use Codeception\Test\Feature\Stub;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Configuration\AppSettings;
use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\Plugins\Plugins as CorePlugins;
use Leantime\Core\UI\Template;
use Leantime\Domain\Plugins\Controllers\Details;
use Leantime\Domain\Plugins\Exceptions\MarketplaceUnreachableException;
use Leantime\Domain\Plugins\Models\MarketplacePlugin;
use Leantime\Domain\Plugins\Services\Plugins;
use Leantime\Domain\Users\Services\Users;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * The window about one plugin: what it shows for each kind of answer from the marketplace, and that
 * nothing the marketplace sends becomes markup or script.
 */
final class PluginWindowRenderTest extends TestCase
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
        $plugins = $this->createMock(CorePlugins::class);
        $plugins->method('getEnabledPluginPaths')->willReturn([]);
        app()->instance(CorePlugins::class, $plugins);

        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('currentUserCan')->willReturn(true);
        app()->instance(PermissionService::class, $permissions);
    }

    private function picture(string $name, array $values = []): array
    {
        return $values + ['caption' => 'About '.$name, 'alt' => 'Shows '.$name, 'first' => false, 'sizes' => [
            ['url' => "https://store.example/$name-300.webp", 'width' => 300, 'height' => 188],
            ['url' => "https://store.example/$name-1024.webp", 'width' => 1024, 'height' => 640],
        ]];
    }

    private function plugin(array $values = []): MarketplacePlugin
    {
        $plugin = new MarketplacePlugin;
        foreach ($values + [
            'identifier' => 'acme_notes', 'name' => 'Notes', 'excerpt' => 'Keep notes. And more.', 'description' => '<p>All about it.</p>',
            'marketplaceUrl' => 'https://store.example/product/notes/', 'marketplaceId' => '12', 'imageUrl' => 'https://store.example/icon.png',
            'compatibility' => [['version_number' => '1.5.2', 'changelog' => 'Faster & better']],
            'pricingTiers' => [['price' => '29', 'tier' => 'tier3', 'renews' => ['interval' => 1, 'period' => 'year']], ['price' => '59', 'tier' => 'tier10', 'renews' => ['interval' => 1, 'period' => 'year']]],
            'gallery' => [$this->picture('one'), $this->picture('two', ['first' => true]), $this->picture('three')],
        ] as $property => $value) {
            $plugin->{$property} = $value;
        }

        return $plugin;
    }

    /** @param  array<string, mixed>  $service  Answers of the plugin service. */
    private function window(MarketplacePlugin|false|null $plugin, array $service = [], int $people = 4): \DOMXPath
    {
        $assigned = [];
        $shown = '';
        $settings = new AppSettings;
        $settings->appVersion = '3.18.0';

        $controller = (new \ReflectionClass(Details::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($controller, 'tpl'))->setValue($controller, $this->make(Template::class, [
            'assign' => function (string $name, mixed $value) use (&$assigned): void {
                $assigned[$name] = $value;
            },
            'display' => function (string $template) use (&$shown): Response {
                $shown = $template;

                return new Response;
            },
        ]));
        (new \ReflectionProperty($controller, 'incomingRequest'))->setValue($controller, IncomingRequest::create('/plugins/details?id=acme_notes'));
        $controller->init(
            $this->make(Plugins::class, $service + [
                'marketplaceUrl' => 'https://store.example',
                'getMarketplacePlugin' => fn (): MarketplacePlugin|false => $plugin ?? throw new MarketplaceUnreachableException,
                'knownListing' => null,
                'installedFolder' => null,
                'hasStoredLicenseKey' => false,
                'showsStorePictures' => true,
                'isPluginFolderReadOnly' => false,
            ]),
            $this->make(Users::class, ['getNumberOfUsers' => $people]),
            $settings,
        );
        $controller->get();

        view()->share('tpl', $this->make(Template::class, ['dispatchTplEvent' => null, 'dispatchTplFilter' => fn (string $hook, mixed $payload) => $payload, 'convertRelativePaths' => fn (?string $text): ?string => $text]));
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.view(str_replace('plugins.', 'plugins::', $shown), $assigned + ['layout' => 'global::layouts.blank'])->render());

        return new \DOMXPath($dom);
    }

    private function text(\DOMXPath $window, string $query = '//body'): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) $window->query($query)->item(0)?->textContent));
    }

    public function test_it_shows_one_sentence_the_price_for_this_team_and_one_button(): void
    {
        $window = $this->window($this->plugin());

        $this->assertSame('Notes', $this->text($window, '//h1'));
        $this->assertSame('Keep notes.', $this->text($window, '//*[contains(@class, "plugin-window-text")]/p'));
        $this->assertSame('$59 a year', $this->text($window, '//*[@data-plugin-price]'));
        $this->assertStringContainsString('For up to 10 people.', $this->text($window));
        $this->assertStringContainsString('Your Leantime has 4 people.', $this->text($window));

        $store = $window->query('//a[@data-plugin-store]')->item(0);
        $this->assertSame('https://store.example/product/notes/?attribute_pa_users=tier10', $store->getAttribute('href'));
        $this->assertSame('noopener noreferrer', $store->getAttribute('rel'));

        // A size that is too small can't be picked.
        $this->assertTrue($window->query('//button[@data-plugin-size="3"]')->item(0)->hasAttribute('disabled'));
        $this->assertSame('true', $window->query('//button[@data-plugin-size="10"]')->item(0)->getAttribute('aria-current'));

        // The rest waits.
        $this->assertTrue($window->query('//*[@id="pluginWindowMore"]')->item(0)->hasAttribute('hidden'));
        $this->assertStringContainsString('Faster & better', $this->text($window, '//*[@id="pluginWindowMore"]'));
    }

    public function test_the_picture_marked_first_shows_and_only_that_one(): void
    {
        $shown = fn (\DOMXPath $window): array => array_map(fn (\DOMElement $picture): string => $picture->getAttribute('src'), iterator_to_array($window->query('//img[@data-plugin-picture and not(@hidden)]')));

        $window = $this->window($this->plugin());
        $this->assertSame(['https://store.example/two-1024.webp'], $shown($window));
        $this->assertSame(3, $window->query('//*[@data-plugin-dot]')->length);
        $this->assertSame('https://store.example/two-300.webp 300w, https://store.example/two-1024.webp 1024w', $window->query('//img[@data-plugin-picture]')->item(1)->getAttribute('srcset'));

        // None is marked: the first one. One picture needs no dots.
        $window = $this->window($this->plugin(['gallery' => [$this->picture('one')]]));
        $this->assertSame(['https://store.example/one-1024.webp'], $shown($window));
        $this->assertSame(0, $window->query('//*[@data-plugin-dot or @data-plugin-lightbox-step]')->length);
    }

    public function test_without_pictures_or_with_pictures_off_nothing_loads_from_the_store(): void
    {
        $this->assertSame(0, $this->window($this->plugin(['gallery' => []]))->query('//*[@data-plugin-pictures]')->length);

        $window = $this->window($this->plugin(['description' => '<p>Text <img src="https://store.example/a.png"></p>']), ['showsStorePictures' => false]);
        $this->assertSame(0, $window->query('//img')->length);
        $this->assertStringContainsString('Text', $this->text($window));
    }

    public function test_free_unknown_and_missing_prices_each_say_what_is_known(): void
    {
        $window = $this->window($this->plugin(['pricingTiers' => [['price' => '0', 'tier' => 'tier10', 'renews' => ['interval' => 1, 'period' => 'year']]]]));
        $this->assertStringContainsString('Free', $this->text($window));
        $this->assertStringNotContainsString('a year', $this->text($window));
        $this->assertStringNotContainsString('Renewing', $this->text($window));

        $window = $this->window($this->plugin(['pricingTiers' => []]));
        $this->assertSame(0, $window->query('//*[@data-plugin-prices]')->length);
        $this->assertSame('https://store.example/product/notes/', $window->query('//a[@data-plugin-store]')->item(0)->getAttribute('href'));

        $window = $this->window($this->plugin(), people: 20);
        $this->assertSame('', $this->text($window, '//*[@data-plugin-price]'));
        $this->assertStringContainsString(__('text.plugin_price_in_store'), $this->text($window));
    }

    public function test_an_installed_plugin_has_no_price_and_no_button(): void
    {
        $window = $this->window($this->plugin(), ['installedFolder' => 'Notes']);

        $this->assertStringContainsString('You have this. See it in Manage', $this->text($window));
        $this->assertSame(0, $window->query('//*[@data-plugin-price or @data-plugin-store]')->length);
        $this->assertSame(1, $window->query('//a[starts-with(@href, "'.BASE_URL.'/plugins/myapps")]')->length);
    }

    public function test_where_plugins_can_not_be_installed_there_is_no_price_and_no_way_to_buy(): void
    {
        $window = $this->window($this->plugin(), ['isPluginFolderReadOnly' => true]);

        $this->assertStringContainsString(__('text.plugins_read_only'), $this->text($window));
        $this->assertSame(0, $window->query('//*[@data-plugin-price or @data-plugin-store]')->length);
        $this->assertStringNotContainsString('Already bought it?', $this->text($window));
    }

    public function test_a_plugin_that_does_not_fit_says_so_in_place_of_the_button(): void
    {
        $window = $this->window($this->plugin(['compatibility' => []]));

        $this->assertStringContainsString('No version of this plugin works with Leantime 3.18.0 yet.', $this->text($window));
        $this->assertSame(0, $window->query('//a[@data-plugin-store]')->length);
        $this->assertStringNotContainsString('Already bought it?', $this->text($window));
    }

    public function test_a_bundle_has_no_versions_and_can_still_be_bought(): void
    {
        $window = $this->window($this->plugin(['compatibility' => [], 'categories' => [['slug' => 'bundles']]]));

        $this->assertStringNotContainsString('No version of this plugin', $this->text($window));
        $this->assertSame(1, $window->query('//a[@data-plugin-store]')->length);
        $this->assertSame(1, $window->query('//a[@href="'.BASE_URL.'/plugins/myapps"]')->length);
    }

    public function test_the_description_only_has_web_links_and_https_pictures(): void
    {
        $window = $this->window($this->plugin(['imageUrl' => 'http://store.example/icon.png', 'description' => '<p><a href="file:///etc/x">a</a> <a href="ftp://x.example">b</a> <a href="https://good.example/?a=1&amp;b=2">c</a> <a href="mailto:me@good.example">d</a>'
            .'<img src="http://x.example/a.png" srcset="http://x.example/b.png 2x"><img src="https://good.example/a.png" srcset="http://x.example/b.png 2x"></p>']));
        $values = fn (string $query): array => array_map(fn (\DOMNode $address) => $address->nodeValue, iterator_to_array($window->query($query)));

        $this->assertSame(['https://good.example/?a=1&b=2', 'mailto:me@good.example'], $values('//*[contains(@class, "plugin-window-description")]//@href'));
        $this->assertSame(['https://good.example/a.png'], $values('//*[contains(@class, "plugin-window-description")]//@src'));
        $this->assertSame([], $values('//*[contains(@class, "plugin-window-description")]//@srcset'));
        $this->assertSame([], $values('//img[starts-with(@src, "http://")]/@src'));
    }

    public function test_when_the_store_is_away_it_shows_what_was_known(): void
    {
        $known = new MarketplacePlugin;
        $known->identifier = 'acme_notes';
        $known->name = 'Notes';
        $known->excerpt = 'Keep notes. And more.';

        $window = $this->window(null, ['knownListing' => $known]);
        $this->assertStringContainsString('Keep notes.', $this->text($window));
        $this->assertStringContainsString(__('text.plugin_store_away'), $this->text($window));
        $this->assertSame(0, $window->query('//a[@data-plugin-store]')->length);

        $this->assertStringContainsString(__('notification.marketplace_unreachable'), $this->text($this->window(null)));
    }

    public function test_nothing_the_marketplace_sends_becomes_markup_or_script(): void
    {
        $window = $this->window($this->plugin([
            'name' => '<b>Notes</b><script>alert(1)</script>',
            'excerpt' => '<img src=x onerror=alert(1)>Keep "notes".',
            'description' => '<p onclick="alert(1)">Text</p><script>alert(1)</script><iframe src="https://x.example"></iframe><a href="javascript:alert(1)">x</a>',
            'marketplaceUrl' => 'javascript:alert(1)',
            'compatibility' => [['version_number' => '1"><script>alert(1)</script>', 'changelog' => '<script>alert(1)</script>Fixed']],
            'gallery' => [
                $this->picture('bad', ['sizes' => [['url' => 'javascript:alert(1)', 'width' => 1], ['url' => 'https://x.example/a.png" onerror="alert(1)', 'width' => 1], ['url' => 'http://x.example/plain.png', 'width' => 1]]]),
                $this->picture('good', ['caption' => '', 'alt' => '"><script>alert(1)</script>']),
                'junk', ['sizes' => 'junk'],
            ],
        ]));

        $this->assertSame(0, $window->query('//script|//iframe|//h1/b|//@onerror|//@onclick')->length);
        foreach (iterator_to_array($window->query('//@href|//@src')) as $address) {
            $this->assertStringStartsNotWith('javascript:alert', $address->nodeValue);
        }
        $this->assertSame(1, $window->query('//img[@data-plugin-picture]')->length);
        $this->assertSame(0, $window->query('//a[@data-plugin-store]')->length);
    }
}

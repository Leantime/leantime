<?php

namespace Unit\app\Core;

use Leantime\Core\Configuration\AppSettings;
use Leantime\Core\Events\EventDispatcher;
use Leantime\Core\Language;
use Unit\TestCase;

/**
 * The merged language strings are cached in the installation store, which only database updates
 * flush. The key must change with every release, otherwise strings added by a release without a
 * migration render as raw keys until the cache is cleared by hand.
 */
final class LanguageCacheKeyTest extends TestCase
{
    private array $dispatcherSnapshot = [];

    protected function setUp(): void
    {
        parent::setUp();

        $reflection = new \ReflectionClass(EventDispatcher::class);
        foreach (['filterRegistry', 'available_hooks', 'patternMatchCache', 'compiledPatternCache', 'filterRegistryVersion'] as $prop) {
            $this->dispatcherSnapshot[$prop] = $reflection->getProperty($prop)->getValue();
        }
    }

    protected function tearDown(): void
    {
        $reflection = new \ReflectionClass(EventDispatcher::class);
        foreach ($this->dispatcherSnapshot as $prop => $value) {
            $reflection->getProperty($prop)->setValue(null, $value);
        }

        parent::tearDown();
    }

    public function test_cache_key_contains_language_and_app_version(): void
    {
        $language = (new \ReflectionClass(Language::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Language::class, 'language'))->setValue($language, 'de-DE');

        $key = (new \ReflectionMethod(Language::class, 'languageCacheKey'))->invoke($language);

        $this->assertSame('languages.lang_de-DE_'.app(AppSettings::class)->appVersion, $key);
    }

    public function test_cache_key_for_builds_the_same_key_for_a_given_language(): void
    {
        $this->assertSame('languages.lang_en-US_'.app(AppSettings::class)->appVersion, Language::cacheKeyFor('en-US'));
    }

    public function test_forget_cached_language_clears_versioned_and_legacy_keys(): void
    {
        $store = new \Illuminate\Cache\Repository(new \Illuminate\Cache\ArrayStore);
        $store->put('languages.lang_de-DE', ['old' => 'legacy']);
        $store->put(Language::cacheKeyFor('de-DE'), ['new' => 'current']);
        $store->put(Language::cacheKeyFor('en-US'), ['other' => 'language']);

        \Illuminate\Support\Facades\Cache::shouldReceive('store')->with('installation')->andReturn($store);

        $this->assertTrue(Language::forgetCachedLanguage('de-DE'));

        $this->assertFalse($store->has('languages.lang_de-DE'));
        $this->assertFalse($store->has(Language::cacheKeyFor('de-DE')));
        $this->assertTrue($store->has(Language::cacheKeyFor('en-US')));
    }

    public function test_language_list_cache_key_contains_app_version(): void
    {
        $this->assertSame('languages.langlist_'.app(AppSettings::class)->appVersion, Language::languageListCacheKey());
    }

    /**
     * A list cached by an older release (under the unversioned key) must not hide languages a
     * release adds to languagelist.ini.
     */
    public function test_language_list_ignores_a_list_cached_by_an_older_release(): void
    {
        $store = new \Illuminate\Cache\Repository(new \Illuminate\Cache\ArrayStore);
        $store->put('languages.langlist', ['en-US' => 'English (US)']);

        \Illuminate\Support\Facades\Cache::shouldReceive('store')->with('installation')->andReturn($store);

        $language = (new \ReflectionClass(Language::class))->newInstanceWithoutConstructor();
        $languageList = $language->getLanguageList();

        $this->assertIsArray($languageList);
        $this->assertArrayHasKey('kaa', $languageList);
        $this->assertSame($languageList, $store->get(Language::languageListCacheKey()));
    }

    public function test_forget_cached_language_list_clears_versioned_and_legacy_keys(): void
    {
        $store = new \Illuminate\Cache\Repository(new \Illuminate\Cache\ArrayStore);
        $store->put('languages.langlist', ['en-US' => 'English (US)']);
        $store->put(Language::languageListCacheKey(), ['en-US' => 'English (US)']);

        \Illuminate\Support\Facades\Cache::shouldReceive('store')->with('installation')->andReturn($store);

        $this->assertTrue(Language::forgetCachedLanguageList());

        $this->assertFalse($store->has('languages.langlist'));
        $this->assertFalse($store->has(Language::languageListCacheKey()));
    }

    /**
     * Another request can clear the cache at any moment, also right after this one saw that the
     * strings are there. They then come from the language files again.
     */
    public function test_a_cache_cleared_while_it_is_read_loads_the_language_files(): void
    {
        $store = new class(new \Illuminate\Cache\ArrayStore) extends \Illuminate\Cache\Repository
        {
            public function has($key): bool
            {
                $found = parent::has($key);
                $this->forget($key);

                return $found;
            }

            public function get($key, $default = null): mixed
            {
                $value = parent::get($key, $default);
                $this->forget($key);

                return $value;
            }
        };
        \Illuminate\Support\Facades\Cache::shouldReceive('store')->with('installation')->andReturn($store);

        $language = (new \ReflectionClass(Language::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Language::class, 'language'))->setValue($language, 'en-US');

        $store->put(Language::cacheKeyFor('en-US'), ['cached' => 'text']);
        $this->assertNotEmpty($language->readIni());

        $store->put(Language::languageListCacheKey(), ['en-US' => 'English (US)']);
        $this->assertArrayHasKey('en-US', $language->getLanguageList());
    }

    public function test_cached_strings_are_used_while_they_are_there(): void
    {
        $store = new \Illuminate\Cache\Repository(new \Illuminate\Cache\ArrayStore);
        $store->put(Language::cacheKeyFor('en-US'), ['cached' => 'text']);
        \Illuminate\Support\Facades\Cache::shouldReceive('store')->with('installation')->andReturn($store);

        $language = (new \ReflectionClass(Language::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Language::class, 'language'))->setValue($language, 'en-US');

        $this->assertSame('text', $language->readIni()['cached'] ?? null);
    }

    /**
     * Every request reads the strings. Saving them back each time cost a write of the whole list, and
     * brought back strings that another request had cleared after this one read them.
     */
    public function test_reading_cached_strings_does_not_save_them_again(): void
    {
        $store = new class(new \Illuminate\Cache\ArrayStore) extends \Illuminate\Cache\Repository
        {
            public function get($key, $default = null): mixed
            {
                $value = parent::get($key, $default);
                $this->forget($key); // Cleared by another request, right after this one read it.

                return $value;
            }
        };
        $store->put(Language::cacheKeyFor('en-US'), ['cached' => 'text']);
        \Illuminate\Support\Facades\Cache::shouldReceive('store')->with('installation')->andReturn($store);

        $language = (new \ReflectionClass(Language::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Language::class, 'language'))->setValue($language, 'en-US');

        $this->assertSame(['cached' => 'text'], $language->readIni());
        $this->assertNull($store->get(Language::cacheKeyFor('en-US')), 'The cleared strings came back.');
    }

    /** The strings a listener adds are not in the cache, so the filter has to run on every read. */
    public function test_strings_added_by_a_listener_are_there_on_every_read(): void
    {
        $store = new \Illuminate\Cache\Repository(new \Illuminate\Cache\ArrayStore);
        $store->put(Language::cacheKeyFor('en-US'), ['cached' => 'text']);
        \Illuminate\Support\Facades\Cache::shouldReceive('store')->with('installation')->andReturn($store);
        EventDispatcher::addFilterListener(
            'leantime.core.language.readIni.language_resources',
            fn (array $strings): array => $strings + ['added' => 'by a listener']
        );

        $language = (new \ReflectionClass(Language::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Language::class, 'language'))->setValue($language, 'en-US');

        foreach ([1, 2] as $read) {
            $this->assertSame(['cached' => 'text', 'added' => 'by a listener'], $language->readIni(), "Read {$read}");
        }
    }
}

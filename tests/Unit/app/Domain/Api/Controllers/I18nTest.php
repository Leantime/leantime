<?php

namespace Unit\app\Domain\Api\Controllers;

use Leantime\Core\Configuration\Environment;
use Leantime\Core\Language;
use Leantime\Domain\Api\Controllers\I18n;
use Leantime\Domain\Api\Services\I18n as I18nService;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * The browser keeps the word list only at an address that names exactly this content, so a change of
 * language, settings, plugins or version is seen on the next page.
 */
final class I18nTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    public function test_the_browser_keeps_the_file_at_the_address_of_its_content(): void
    {
        $service = $this->service(['label.save' => 'Save']);

        $response = $this->request($service, ['v' => $service->jsDictionaryVersion()]);

        $this->assertSame('31536000', $response->headers->getCacheControlDirective('max-age'));
        $this->assertTrue($response->headers->hasCacheControlDirective('private'), 'it holds personal settings');
        $this->assertFalse($response->headers->hasCacheControlDirective('no-cache'));
        $this->assertStringContainsString('"label.save":"Save"', (string) $response->getContent());
    }

    /**
     * @dataProvider otherVersions
     */
    public function test_any_other_address_is_not_kept(array $params): void
    {
        $response = $this->request($this->service(['label.save' => 'Save']), $params);

        $this->assertTrue($response->headers->hasCacheControlDirective('no-cache'));
        $this->assertFalse($response->headers->hasCacheControlDirective('max-age'));
        $this->assertStringContainsString('"label.save":"Save"', (string) $response->getContent());
    }

    public static function otherVersions(): array
    {
        return [
            'none' => [[]],
            'a Leantime version' => [['v' => '3.18.0']],
            'not text' => [['v' => ['3.18.0']]],
        ];
    }

    /** A page built before the change asks with the old version and must not store the new words there. */
    public function test_the_address_of_older_content_is_not_kept(): void
    {
        $old = $this->service(['label.save' => 'Save'])->jsDictionaryVersion();

        $response = $this->request($this->service(['label.save' => 'Speichern']), ['v' => $old]);

        $this->assertFalse($response->headers->hasCacheControlDirective('max-age'));
    }

    private function request(I18nService $service, array $params): Response
    {
        $controller = (new \ReflectionClass(I18n::class))->newInstanceWithoutConstructor();
        $controller->init($service);

        return $controller->get($params);
    }

    /**
     * @param  array<string, string>  $words
     */
    private function service(array $words): I18nService
    {
        $language = $this->make(Language::class, ['ini_array' => $words, '__' => fn (string $index): string => $index]);
        $config = $this->make(Environment::class, ['get' => fn ($key, $default = null): string => 'UTC']);

        return new I18nService($language, $config);
    }
}

<?php

declare(strict_types=1);

namespace Unit\app\Domain\Connector\Controllers;

use Leantime\Core\Language;
use Leantime\Core\UI\Template;
use Leantime\Domain\Connector\Controllers\Show;
use Leantime\Domain\Connector\Models\Provider;
use Leantime\Domain\Connector\Services\Providers;
use Leantime\Domain\CsvImport\Services\Presets;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * The Import & export page: which tab is open, and which ways in it shows.
 */
final class ShowTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $assigned = [];

    /**
     * @dataProvider tabs
     *
     * @param  array<string, mixed>  $params
     */
    public function test_import_is_open_unless_export_is_asked_for(array $params, string $tab): void
    {
        $this->show($params);

        $this->assertSame($tab, $this->assigned['tab']);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function tabs(): array
    {
        return [
            'nothing' => [[], 'import'],
            'export' => [['tab' => 'export'], 'export'],
            'something unknown' => [['tab' => 'other'], 'import'],
            'a list' => [['tab' => ['export']], 'import'],
        ];
    }

    public function test_the_tools_with_steps_are_named(): void
    {
        $this->show([]);

        $this->assertArrayHasKey('jira', $this->assigned['tools']);
        $this->assertArrayHasKey('trello', $this->assigned['tools']);
    }

    public function test_what_plugins_add_stays_on_the_page(): void
    {
        $this->show([]);

        $this->assertSame(['from_a_plugin'], array_keys($this->assigned['providers']));
    }

    /** @param  array<string, mixed>  $params */
    private function show(array $params): void
    {
        $template = $this->createMock(Template::class);
        $template->method('assign')->willReturnCallback(function (string $name, mixed $value): void {
            $this->assigned[$name] = $value;
        });
        $template->method('display')->willReturn(new Response);
        $providers = $this->createMock(Providers::class);
        $providers->method('getProviders')->willReturn(['csv_importer' => new Provider, 'from_a_plugin' => new Provider]);

        $controller = (new \ReflectionClass(Show::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($controller, 'tpl'))->setValue($controller, $template);
        (new \ReflectionProperty($controller, 'language'))->setValue($controller, app()->make(Language::class));
        $controller->init($providers, new Presets);
        $controller->get($params);
    }
}

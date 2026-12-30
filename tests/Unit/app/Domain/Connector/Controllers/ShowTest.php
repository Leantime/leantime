<?php

declare(strict_types=1);

namespace Unit\app\Domain\Connector\Controllers;

use Leantime\Core\Language;
use Leantime\Core\UI\Template;
use Leantime\Domain\Connector\Controllers\Show;
use Leantime\Domain\Connector\Models\Provider;
use Leantime\Domain\Connector\Services\FullImportRun;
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

    /**
     * @dataProvider fullImport
     *
     * @param  array<string, mixed>  $params
     */
    public function test_only_the_owner_sees_the_full_import(string $role, array $params, ?string $whyNot, bool $shown): void
    {
        session(['userdata.role' => $role]);

        $this->show($params, $whyNot);

        $this->assertSame($shown, $this->assigned['showFullImport']);
    }

    /** @return array<string, array{string, array<string, mixed>, ?string, bool}> */
    public static function fullImport(): array
    {
        return [
            'owner' => ['owner', [], null, true],
            'owner of a Leantime with work, to see why not' => ['owner', [], 'notification.full_import_not_new', true],
            'turned off' => ['owner', [], 'notification.full_import_off', false],
            'on the other tab' => ['owner', ['tab' => 'export'], null, false],
            'admin' => ['admin', [], null, false],
        ];
    }

    /** @param  array<string, mixed>  $params */
    private function show(array $params, ?string $whyNot = null): void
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
        $fullImport = $this->createMock(FullImportRun::class);
        $fullImport->method('whyNot')->willReturn($whyNot);
        $controller->init($providers, new Presets, $fullImport);
        $controller->get($params);
    }
}

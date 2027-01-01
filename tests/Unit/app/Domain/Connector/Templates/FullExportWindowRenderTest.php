<?php

namespace Unit\app\Domain\Connector\Templates;

use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Plugins\Plugins;
use Leantime\Core\UI\Template;
use Leantime\Domain\Connector\Controllers\FullExport;
use Leantime\Domain\Connector\Services\FullExport as FullExportService;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * The window of "Export everything", rendered from the view the controller names.
 */
final class FullExportWindowRenderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Rendering a view asks both, and unit tests have no database.
        $plugins = $this->createMock(Plugins::class);
        $plugins->method('getEnabledPluginPaths')->willReturn([]);
        app()->instance(Plugins::class, $plugins);
        app()->instance(PermissionService::class, $this->createMock(PermissionService::class));
    }

    private function window(bool $asksForPassword): string
    {
        $assigned = [];
        $tpl = $this->createMock(Template::class);
        $tpl->method('assign')->willReturnCallback(function (string $name, mixed $value) use (&$assigned): void {
            $assigned[$name] = $value;
        });
        $tpl->method('displayPartial')->willReturnCallback(function (string $view) use (&$assigned): Response {
            return new Response(view($view, $assigned)->render());
        });
        $export = $this->createMock(FullExportService::class);
        $export->method('asksForPassword')->willReturn($asksForPassword);

        $controller = (new \ReflectionClass(FullExport::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($controller, 'tpl'))->setValue($controller, $tpl);
        (new \ReflectionProperty(FullExport::class, 'incomingRequest'))->setValue($controller, new \Leantime\Core\Http\IncomingRequest);
        session(['userdata.role' => 'admin']);
        $controller->init($export);

        return (string) $controller->get()->getContent();
    }

    public function test_it_asks_for_the_password_and_sends_a_plain_form(): void
    {
        $html = $this->window(true);

        $this->assertStringContainsString('/connector/fullExport"', $html);
        $this->assertStringContainsString('name="password"', $html);
        // Windows send a form with this class in the background, and the browser would never get the file.
        $this->assertStringNotContainsString('formModal', $html);
    }

    public function test_whoever_has_no_password_isnt_asked_for_one(): void
    {
        $html = $this->window(false);

        $this->assertStringNotContainsString('name="password"', $html);
        $this->assertStringContainsString(e(__('buttons.export_download')), $html);
    }
}

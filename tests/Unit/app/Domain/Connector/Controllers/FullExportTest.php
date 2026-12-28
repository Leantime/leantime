<?php

declare(strict_types=1);

namespace Unit\app\Domain\Connector\Controllers;

use Leantime\Core\Auth\Permissions\DefaultRolePermissions;
use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Core\UI\Template;
use Leantime\Domain\Connector\Controllers\FullExport;
use Leantime\Domain\Connector\Permissions\ConnectorPermissions;
use Leantime\Domain\Connector\Services\FullExport as FullExportService;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Unit\TestCase;

/**
 * The full export on the Integrations page: who may use it, and how the file is sent.
 */
final class FullExportTest extends TestCase
{
    public function test_only_admins_and_owners_may_use_it(): void
    {
        $rule = (new \ReflectionMethod(FullExport::class, 'post'))->getAttributes(RequiresPermission::class)[0]->newInstance();
        $this->assertSame([ConnectorPermissions::MANAGE, true], [$rule->permission, $rule->global]);

        foreach (['readonly' => false, 'commenter' => false, 'editor' => false, 'manager' => false, 'admin' => true, 'owner' => true] as $role => $allowed) {
            $this->assertSame($allowed, in_array(ConnectorPermissions::MANAGE, DefaultRolePermissions::grantsFor($role, (new ConnectorPermissions)->permissions()), true), $role);
        }
    }

    public function test_the_file_is_sent_as_a_download(): void
    {
        $file = tmpfile();
        fwrite($file, 'zip');
        rewind($file);
        $export = $this->createMock(FullExportService::class);
        $export->expects($this->once())->method('create')->with('right')
            ->willReturn(['name' => 'leantime-everything-2026-12-27.zip', 'type' => 'application/zip', 'file' => $file]);

        $response = $this->controller($export, $this->createMock(Template::class))->post(['password' => 'right']);

        $this->assertSame('application/zip', $response->headers->get('Content-Type'));
        $this->assertSame('3', $response->headers->get('Content-Length'));
        $this->assertSame('attachment; filename=leantime-everything-2026-12-27.zip', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        ob_start();
        $response->sendContent();
        $this->assertSame('zip', ob_get_clean());
    }

    public function test_a_refused_password_goes_back_to_the_page_with_the_reason(): void
    {
        $export = $this->createMock(FullExportService::class);
        $export->expects($this->once())->method('create')->with('')
            ->willThrowException(new ValidationException(['password' => ['notification.export_wrong_password']]));
        $tpl = $this->createMock(Template::class);
        $tpl->expects($this->once())->method('setNotification')->with('notification.export_wrong_password', 'error');

        $response = $this->controller($export, $tpl)->post(['password' => ['not text']]);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringEndsWith('/connector/show', $response->getTargetUrl());
    }

    private function controller(FullExportService $export, Template $tpl): FullExport
    {
        $controller = (new \ReflectionClass(FullExport::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(FullExport::class, 'tpl'))->setValue($controller, $tpl);
        $controller->init($export);

        return $controller;
    }
}

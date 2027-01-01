<?php

declare(strict_types=1);

namespace Unit\app\Domain\Connector\Controllers;

use Leantime\Core\Auth\Permissions\DefaultRolePermissions;
use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Core\Http\ApiRequest;
use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\UI\Template;
use Leantime\Domain\Connector\Controllers\FullExport;
use Leantime\Domain\Connector\Permissions\ConnectorPermissions;
use Leantime\Domain\Connector\Services\FullExport as FullExportService;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * The full export on the Import & export page: who may use it, and how the file is sent.
 */
final class FullExportTest extends TestCase
{
    public function test_only_admins_and_owners_may_use_it(): void
    {
        foreach (['get', 'post'] as $method) {
            $rule = (new \ReflectionMethod(FullExport::class, $method))->getAttributes(RequiresPermission::class)[0]->newInstance();
            $this->assertSame([ConnectorPermissions::MANAGE, true], [$rule->permission, $rule->global]);
        }

        foreach (['readonly' => false, 'commenter' => false, 'editor' => false, 'manager' => false, 'admin' => true, 'owner' => true] as $role => $allowed) {
            $this->assertSame($allowed, in_array(ConnectorPermissions::MANAGE, DefaultRolePermissions::grantsFor($role, (new ConnectorPermissions)->permissions()), true), $role);
        }
    }

    public function test_the_window_only_asks_for_a_password_when_there_is_one(): void
    {
        foreach ([true, false] as $asks) {
            $export = $this->createMock(FullExportService::class);
            $export->method('asksForPassword')->willReturn($asks);
            $tpl = $this->createMock(Template::class);
            $tpl->expects($this->once())->method('assign')->with('exportAsksForPassword', $asks);
            $tpl->expects($this->once())->method('displayPartial')->with('connector::partials.fullExportWindow')->willReturn(new Response);

            $this->controller($export, $tpl)->get();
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
        $this->assertSame('zip', $this->sent($response));
    }

    public function test_a_large_file_is_sent_in_parts(): void
    {
        $file = tmpfile();
        $content = random_bytes(3 * 1024 * 1024 + 7);
        fwrite($file, $content);
        rewind($file);
        $export = $this->createMock(FullExportService::class);
        $export->method('create')->willReturn(['name' => 'export.zip', 'type' => 'application/zip', 'file' => $file]);

        $largest = 0;
        $sent = $this->sent($this->controller($export, $this->createMock(Template::class))->post(['password' => 'right']), $largest);

        $this->assertSame(md5($content), md5($sent));
        $this->assertLessThanOrEqual(1024 * 1024, $largest, 'The whole file would have to fit into the memory.');
    }

    /** What a response sends, and the size of the largest part. */
    private function sent(Response $response, int &$largest = 0): string
    {
        $sent = '';
        ob_start(function (string $part) use (&$sent, &$largest): string {
            $sent .= $part;
            $largest = max($largest, strlen($part));

            return '';
        });
        $response->sendContent();
        ob_end_flush();

        return $sent;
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
        $this->assertStringEndsWith('/connector/show?tab=export', $response->getTargetUrl());
    }

    /** @dataProvider notAllowed */
    public function test_an_app_or_anyone_below_an_admin_gets_nothing(string $role, string $request): void
    {
        foreach (['get' => [], 'post' => [['password' => 'right']]] as $method => $arguments) {
            $export = $this->createMock(FullExportService::class);
            $export->expects($this->never())->method('create');
            $tpl = $this->createMock(Template::class);
            $tpl->expects($this->once())->method('display')->with('errors.error403')->willReturn(new Response(status: 403));
            $controller = $this->controller($export, $tpl, $role, $request);

            $this->assertSame(403, $controller->{$method}(...$arguments)->getStatusCode());
        }
    }

    /** @return array<string, array{string, class-string}> */
    public static function notAllowed(): array
    {
        return ['a token of an owner' => ['owner', ApiRequest::class], 'a manager' => ['manager', IncomingRequest::class]];
    }

    private function controller(FullExportService $export, Template $tpl, string $role = 'admin', string $request = IncomingRequest::class): FullExport
    {
        $controller = (new \ReflectionClass(FullExport::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(FullExport::class, 'tpl'))->setValue($controller, $tpl);
        (new \ReflectionProperty(FullExport::class, 'incomingRequest'))->setValue($controller, new $request);
        session(['userdata.role' => $role]);
        $controller->init($export);

        return $controller;
    }
}

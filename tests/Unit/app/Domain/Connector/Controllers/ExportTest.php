<?php

declare(strict_types=1);

namespace Unit\app\Domain\Connector\Controllers;

use Leantime\Core\Auth\Permissions\DefaultRolePermissions;
use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\UI\Template;
use Leantime\Domain\Connector\Controllers\Export;
use Leantime\Domain\Connector\Permissions\ConnectorPermissions;
use Leantime\Domain\Connector\Services\DataExport;
use Leantime\Domain\Users\Permissions\UsersPermissions;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * The "Export data" page: who may open it, what it asks for, and how the file is sent.
 */
final class ExportTest extends TestCase
{
    /** @var array<int, string>|null What the page shows as ticked; null when it wasn't shown. */
    private ?array $ticked = null;

    private ?string $notification = null;

    public function test_only_admins_and_owners_may_open_it_and_they_see_every_email(): void
    {
        foreach (['get', 'post'] as $method) {
            $rule = (new \ReflectionMethod(Export::class, $method))->getAttributes(RequiresPermission::class)[0]->newInstance();
            $this->assertSame([ConnectorPermissions::MANAGE, true], [$rule->permission, $rule->global]);
        }

        $catalog = [...(new ConnectorPermissions)->permissions(), ...(new UsersPermissions)->permissions()];
        foreach (['readonly' => false, 'commenter' => false, 'editor' => false, 'manager' => false, 'admin' => true, 'owner' => true] as $role => $allowed) {
            $grants = DefaultRolePermissions::grantsFor($role, $catalog);
            $this->assertSame($allowed, in_array(ConnectorPermissions::MANAGE, $grants, true), $role);
            $this->assertSame($allowed, in_array(UsersPermissions::VIEW, $grants, true), $role);
        }
    }

    public function test_the_page_opens_with_the_to_dos_ticked(): void
    {
        $this->assertSame(200, $this->controller($this->createMock(DataExport::class))->get([])->getStatusCode());
        $this->assertSame(['todos'], $this->ticked);
    }

    public function test_what_is_ticked_is_sent_as_a_file(): void
    {
        $file = tmpfile();
        fwrite($file, "ID\n11\n");
        rewind($file);
        $export = $this->createMock(DataExport::class);
        $export->expects($this->once())->method('create')->with(['todos', 'comments'])
            ->willReturn(['name' => 'leantime-export-2026-12-27.zip', 'type' => 'application/zip', 'file' => $file]);

        $response = $this->controller($export)->post(['contents' => ['comments', 'todos', 'users']]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('application/zip', $response->headers->get('Content-Type'));
        $this->assertSame('6', $response->headers->get('Content-Length'));
        $this->assertSame('attachment; filename=leantime-export-2026-12-27.zip', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        ob_start();
        $response->sendContent();
        $this->assertSame("ID\n11\n", ob_get_clean());
        $this->assertNull($this->ticked);
    }

    /**
     * @dataProvider nothingTicked
     *
     * @param  array<string, mixed>  $params
     */
    public function test_nothing_ticked_asks_to_tick_something(array $params): void
    {
        $export = $this->createMock(DataExport::class);
        $export->expects($this->never())->method('create');

        $this->assertSame(422, $this->controller($export)->post($params)->getStatusCode());
        $this->assertSame([], $this->ticked);
        $this->assertSame('notification.export_nothing_chosen', $this->notification);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function nothingTicked(): array
    {
        return [
            'nothing' => [[]],
            'emptied by the middleware' => [['contents' => null]],
            'something unknown' => [['contents' => ['users']]],
            'a list in the list' => [['contents' => [['todos']]]],
        ];
    }

    private function controller(DataExport&MockObject $export): Export
    {
        $template = $this->createMock(Template::class);
        $template->method('assign')->willReturnCallback(function (string $name, mixed $value): void {
            $this->ticked = $value;
        });
        $template->method('setNotification')->willReturnCallback(function (string $message): void {
            $this->notification = $message;
        });
        $template->method('display')->willReturnCallback(fn (string $template, string $layout = 'app', int $responseCode = 200) => new Response('', $responseCode));

        $controller = (new \ReflectionClass(Export::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($controller, 'tpl'))->setValue($controller, $template);
        $controller->init($export);

        return $controller;
    }
}

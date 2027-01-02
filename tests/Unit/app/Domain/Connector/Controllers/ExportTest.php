<?php

declare(strict_types=1);

namespace Unit\app\Domain\Connector\Controllers;

use Leantime\Core\Auth\Permissions\DefaultRolePermissions;
use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Domain\Connector\Controllers\Export;
use Leantime\Domain\Connector\Permissions\ConnectorPermissions;
use Leantime\Domain\Connector\Services\DataExport;
use Leantime\Domain\Users\Permissions\UsersPermissions;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * The export of the to-dos on the Import & export page: who may use it, and how the file is sent.
 */
final class ExportTest extends TestCase
{
    public function test_only_admins_and_owners_may_use_it_and_they_see_every_email(): void
    {
        $rule = (new \ReflectionMethod(Export::class, 'post'))->getAttributes(RequiresPermission::class)[0]->newInstance();
        $this->assertSame([ConnectorPermissions::MANAGE, true], [$rule->permission, $rule->global]);

        $catalog = [...(new ConnectorPermissions)->permissions(), ...(new UsersPermissions)->permissions()];
        foreach (['readonly' => false, 'commenter' => false, 'editor' => false, 'manager' => false, 'admin' => true, 'owner' => true] as $role => $allowed) {
            $grants = DefaultRolePermissions::grantsFor($role, $catalog);
            $this->assertSame($allowed, in_array(ConnectorPermissions::MANAGE, $grants, true), $role);
            $this->assertSame($allowed, in_array(UsersPermissions::VIEW, $grants, true), $role);
        }
    }

    public function test_the_file_is_sent(): void
    {
        $file = tmpfile();
        fwrite($file, "ID\n11\n");
        rewind($file);
        $export = $this->createMock(DataExport::class);
        $export->expects($this->once())->method('create')->with(['todos', 'comments'])
            ->willReturn(['name' => 'leantime-export-2026-12-27.zip', 'type' => 'application/zip', 'file' => $file]);

        $response = $this->controller($export)->post(['comments' => '1']);

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSame('application/zip', $response->headers->get('Content-Type'));
        $this->assertSame('6', $response->headers->get('Content-Length'));
        $this->assertSame('attachment; filename=leantime-export-2026-12-27.zip', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $this->assertSame("ID\n11\n", $this->sent($response));
    }

    public function test_a_large_file_is_sent_in_parts(): void
    {
        $file = tmpfile();
        $content = random_bytes(3 * 1024 * 1024 + 7);
        fwrite($file, $content);
        rewind($file);
        $export = $this->createMock(DataExport::class);
        $export->method('create')->willReturn(['name' => 'export.csv', 'type' => 'text/csv', 'file' => $file]);

        $largest = 0;
        $sent = $this->sent($this->controller($export)->post([]), $largest);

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

    /**
     * @dataProvider withoutComments
     *
     * @param  array<string, mixed>  $params
     */
    public function test_the_comments_only_come_along_when_ticked(array $params): void
    {
        $export = $this->createMock(DataExport::class);
        $export->expects($this->once())->method('create')->with(['todos'])->willReturn(['name' => 'export.csv', 'type' => 'text/csv', 'file' => tmpfile()]);

        $this->assertSame(Response::HTTP_OK, $this->controller($export)->post($params)->getStatusCode());
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function withoutComments(): array
    {
        return ['not ticked' => [[]], 'emptied by the middleware' => [['comments' => null]], 'a list' => [['comments' => ['1']]]];
    }

    private function controller(DataExport&MockObject $export): Export
    {
        $controller = (new \ReflectionClass(Export::class))->newInstanceWithoutConstructor();
        $controller->init($export);

        return $controller;
    }
}

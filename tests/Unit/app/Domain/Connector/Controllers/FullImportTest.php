<?php

declare(strict_types=1);

namespace Unit\app\Domain\Connector\Controllers;

use Illuminate\Http\UploadedFile;
use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\Language;
use Leantime\Core\UI\Template;
use Leantime\Domain\Auth\Services\Auth as AuthService;
use Leantime\Domain\Connector\Controllers\FullImport;
use Leantime\Domain\Connector\Permissions\ConnectorPermissions;
use Leantime\Domain\Connector\Services\FullImportRun;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * "Import everything" on the Integrations page: who may use it, and what happens to the uploaded file.
 */
final class FullImportTest extends TestCase
{
    private FullImportRun&MockObject $import;

    private AuthService&MockObject $auth;

    /** @var array<int, string> What the person was told. */
    private array $told = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->import = $this->createMock(FullImportRun::class);
        $this->auth = $this->createMock(AuthService::class);
        session()->flush();
        session(['userdata.role' => 'owner', 'userdata.id' => 1]);
    }

    protected function tearDown(): void
    {
        $this->controller()->post(['step' => 'cancel']);
        parent::tearDown();
    }

    public function test_only_owners_may_use_it(): void
    {
        foreach (['get', 'post'] as $method) {
            $rule = (new \ReflectionMethod(FullImport::class, $method))->getAttributes(RequiresPermission::class)[0]->newInstance();
            $this->assertSame([ConnectorPermissions::MANAGE, true], [$rule->permission, $rule->global]);
        }

        session(['userdata.role' => 'admin']);
        $this->import->expects($this->never())->method($this->anything());

        $this->assertSame(403, $this->controller()->get()->getStatusCode());
        $this->assertSame(403, $this->controller()->post(['step' => 'import', 'replace' => '1'])->getStatusCode());
        session(['userdata.role' => 'owner']);
    }

    public function test_a_file_is_kept_until_it_is_imported(): void
    {
        $this->upload();
        $this->assertCount(1, $this->kept());
        $this->import->expects($this->once())->method('run')->with($this->kept()[0])->willReturn(['imported' => [], 'skipped' => [], 'uploadsLeftOut' => []]);
        $this->auth->expects($this->once())->method('logout');

        $response = $this->controller()->post(['step' => 'import', 'replace' => '1']);

        $this->assertStringEndsWith('/auth/login', (string) $response->headers->get('Location'));
        $this->assertSame([], $this->kept());
        $this->assertSame(['notification.full_import_done'], $this->told);
    }

    public function test_nothing_is_replaced_without_the_checkbox(): void
    {
        $this->upload();
        $this->import->expects($this->never())->method('run');

        $this->controller()->post(['step' => 'import']);

        $this->assertSame(['notification.full_import_confirm'], $this->told);
        $this->assertCount(1, $this->kept(), 'the file is still there for the next try');
    }

    public function test_a_file_nobody_imported_is_removed_after_a_day(): void
    {
        $this->upload();
        FullImportRun::deleteExpired();
        $this->assertCount(1, $this->kept());

        touch($this->kept()[0], time() - 90000);
        FullImportRun::deleteExpired();
        $this->assertSame([], $this->kept());
    }

    /** @dataProvider problems */
    public function test_a_problem_is_explained_and_the_file_is_removed(\Throwable $problem, string $message): void
    {
        $this->upload();
        $this->import->method('run')->willThrowException($problem);
        $this->auth->expects($this->never())->method('logout');

        $this->controller()->post(['step' => 'import', 'replace' => '1']);

        $this->assertSame([$message], $this->told);
        $this->assertSame([], $this->kept());
    }

    /** @return array<string, array{\Throwable, string}> */
    public static function problems(): array
    {
        return [
            'one we know' => [new ValidationException(['file' => ['notification.full_import_damaged']]), 'notification.full_import_damaged'],
            'any other' => [new \RuntimeException('disk full at /srv/secret'), 'notification.full_import_failed'],
        ];
    }

    public function test_no_file_and_a_leantime_with_work_are_refused(): void
    {
        $this->controller()->post([]);
        $this->import->method('whyNot')->willReturn('notification.full_import_not_new');
        $this->upload();

        $this->assertSame(['notification.full_import_no_file', 'notification.full_import_not_new'], $this->told);
        $this->assertSame([], $this->kept());
    }

    private function upload(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'lt');
        file_put_contents($path, 'zip');
        $this->controller(new UploadedFile($path, 'export.zip', 'application/zip', null, true))->post([]);
    }

    /** @return array<int, string> */
    private function kept(): array
    {
        return glob(storage_path('app/full-import').'/*') ?: [];
    }

    private function controller(?UploadedFile $file = null): FullImport
    {
        $tpl = $this->createMock(Template::class);
        $tpl->method('setNotification')->willReturnCallback(function (string $message): void {
            $this->told[] = $message;
        });
        $tpl->method('display')->willReturnCallback(fn (string $page, string $layout = 'app', int $responseCode = 200): Response => new Response($page, $responseCode));
        $language = $this->createMock(Language::class);
        $language->method('__')->willReturnArgument(0);

        $controller = (new \ReflectionClass(FullImport::class))->newInstanceWithoutConstructor();
        foreach (['tpl' => $tpl, 'language' => $language, 'incomingRequest' => new IncomingRequest(files: $file === null ? [] : ['file' => $file])] as $name => $value) {
            (new \ReflectionProperty($controller, $name))->setValue($controller, $value);
        }
        $controller->init($this->import, $this->auth);

        return $controller;
    }
}

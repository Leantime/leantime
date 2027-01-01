<?php

declare(strict_types=1);

namespace Unit\app\Domain\Connector\Controllers;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\Language;
use Leantime\Core\UI\Template;
use Leantime\Domain\Auth\Services\Auth as AuthService;
use Leantime\Domain\Connector\Controllers\FullImport;
use Leantime\Domain\Connector\Permissions\ConnectorPermissions;
use Leantime\Domain\Connector\Services\FullImportRun;
use Leantime\Domain\Connector\Services\ImportStorage;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * "From another Leantime" on the Import & export page: who may use it, and what happens to the uploaded file.
 */
final class FullImportTest extends TestCase
{
    private const RESULT = ['imported' => [], 'skipped' => [], 'owner' => 4, 'missingRoles' => [], 'foundRoles' => [], 'uploadsLeftOut' => [], 'counted' => ['rows' => ['people' => [3, 3]], 'passwords' => 1, 'invitations' => 1]];

    private FullImportRun&MockObject $import;

    private AuthService&MockObject $auth;

    private string $folder;

    /** @var array<string, mixed> What the page got. */
    private array $assigned = [];

    /** @var array<int, string> What the person was told. */
    private array $told = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->import = $this->createMock(FullImportRun::class);
        $this->auth = $this->createMock(AuthService::class);
        $this->folder = sys_get_temp_dir().'/leantime-full-import-'.bin2hex(random_bytes(6));
        config(['filesystems.default' => 'here', 'filesystems.disks.here' => ['driver' => 'local', 'root' => $this->folder]]);
        session()->flush();
        session(['userdata.role' => 'owner', 'userdata.id' => 1]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->folder);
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
        $this->import->expects($this->once())->method('run')->with($this->kept()[0])->willReturn(self::RESULT);
        $this->auth->expects($this->once())->method('continueAs')->with(4)->willReturn(true);

        $response = $this->controller()->post(['step' => 'import', 'replace' => '1']);

        $this->assertStringEndsWith('/connector/fullImport', (string) $response->headers->get('Location'));
        $this->assertSame([], $this->kept());
        $this->assertSame([], $this->told);
        $this->assertSame(['counted' => self::RESULT['counted'], 'notes' => []], session('fullImport.done'));
    }

    public function test_the_page_shows_the_step_the_person_is_at(): void
    {
        $this->import->method('check')->willReturn(['counts' => []]);

        $this->controller()->get();
        $this->assertSame(1, $this->assigned['step']);

        $this->upload();
        $this->controller()->get();
        $this->assertSame(2, $this->assigned['step']);

        $this->import->method('run')->willReturn(self::RESULT);
        $this->auth->method('continueAs')->willReturn(true);
        $this->controller()->post(['step' => 'import', 'replace' => '1']);
        $this->controller()->get();
        $this->assertSame(3, $this->assigned['step']);
        $this->assertSame(self::RESULT['counted'], $this->assigned['done']['counted']);
    }

    public function test_a_leantime_with_work_has_no_page_for_it(): void
    {
        $this->import->method('whyNot')->willReturn('notification.full_import_not_new');

        $this->assertStringEndsWith('/connector/show', (string) $this->controller()->get()->headers->get('Location'));
    }

    public function test_whoever_has_no_account_anymore_signs_in_again(): void
    {
        $this->upload();
        $this->import->method('run')->willReturn(self::RESULT);
        $this->auth->method('continueAs')->willReturn(false);

        $response = $this->controller()->post(['step' => 'import', 'replace' => '1']);

        $this->assertStringEndsWith('/auth/login', (string) $response->headers->get('Location'));
        $this->assertFalse(session()->has('fullImport.done'));
    }

    public function test_a_storage_problem_after_the_import_still_changes_the_session(): void
    {
        $this->upload();
        $this->import->method('run')->willReturnCallback(function (): array {
            // Every use of the storage fails from now on.
            config(['filesystems.default' => 'gone']);

            return self::RESULT;
        });
        $this->auth->expects($this->once())->method('continueAs')->willReturn(true);

        $response = $this->controller()->post(['step' => 'import', 'replace' => '1']);
        $this->assertStringEndsWith('/connector/fullImport', (string) $response->headers->get('Location'));
    }

    public function test_a_problem_with_the_session_is_no_error_page(): void
    {
        $this->upload();
        $this->import->method('run')->willReturn(self::RESULT);
        $this->auth->method('continueAs')->willThrowException(new \RuntimeException('no database'));

        $response = $this->controller()->post(['step' => 'import', 'replace' => '1']);

        $this->assertStringEndsWith('/auth/login', (string) $response->headers->get('Location'));
        $this->assertSame(['notification.full_import_done'], $this->told);
    }

    public function test_a_second_click_leaves_the_running_import_its_file(): void
    {
        $this->upload();
        $this->import->method('run')->willThrowException(new ValidationException(['file' => ['notification.full_import_running']]));

        $this->controller()->post(['step' => 'import', 'replace' => '1']);

        $this->assertNotSame([], $this->kept());
        $this->assertSame(['notification.full_import_running'], $this->told);
    }

    public function test_going_back_after_an_import_shows_the_result_without_an_error(): void
    {
        session(['fullImport.done' => ['counted' => null, 'notes' => []]]);

        $response = $this->controller()->post(['step' => 'import', 'replace' => '1']);

        $this->assertStringEndsWith('/connector/fullImport', (string) $response->headers->get('Location'));
        $this->assertSame([], $this->told);
    }

    public function test_what_was_left_out_is_named(): void
    {
        $this->upload();
        $this->import->method('run')->willReturn(['skipped' => ['budgets' => 12], 'missingRoles' => [], 'foundRoles' => [], 'uploadsLeftOut' => ['a.php']] + self::RESULT);
        $this->auth->method('continueAs')->willReturn(true);

        $this->controller()->post(['step' => 'import', 'replace' => '1']);

        $this->assertCount(2, session('fullImport.done')['notes']);
    }

    public function test_nothing_is_replaced_without_the_checkbox(): void
    {
        $this->upload();
        $this->import->expects($this->never())->method('run');

        $this->controller()->post(['step' => 'import']);

        $this->assertSame(['notification.full_import_confirm'], $this->told);
        $this->assertCount(1, $this->kept(), 'the file is still there for the next try');
    }

    public function test_a_file_in_shared_storage_reaches_every_server(): void
    {
        $this->upload();

        $this->assertCount(1, (new ImportStorage)->disk()->files(ImportStorage::FOLDER), 'the daily clean-up looks there');
        $this->import->expects($this->once())->method('check')->with($this->callback(fn (string $path): bool => file_get_contents($path) === 'zip'))->willReturn(['counts' => []]);
        $this->assertSame(200, $this->controller()->get()->getStatusCode());
    }

    public function test_the_log_has_no_values_of_a_failed_import(): void
    {
        $this->upload();
        $this->import->method('run')->willThrowException(new \RuntimeException('insert into zp_user values (secret-hash)'));
        Log::shouldReceive('error')->once()->withArgs(fn (mixed ...$logged): bool => ! str_contains(serialize($logged), 'secret-hash'));

        $this->controller()->post(['step' => 'import', 'replace' => '1']);
        $this->assertSame(['notification.full_import_failed'], $this->told);
    }

    /** @dataProvider problems */
    public function test_a_problem_is_explained_and_the_file_is_removed(\Throwable $problem, string $message): void
    {
        $this->upload();
        $this->import->method('run')->willThrowException($problem);
        $this->auth->expects($this->never())->method('continueAs');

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
        return glob($this->folder.'/imports/*') ?: [];
    }

    private function controller(?UploadedFile $file = null): FullImport
    {
        $tpl = $this->createMock(Template::class);
        $tpl->method('setNotification')->willReturnCallback(function (string $message): void {
            $this->told[] = $message;
        });
        $tpl->method('assign')->willReturnCallback(function (string $name, mixed $value): void {
            $this->assigned[$name] = $value;
        });
        $tpl->method('display')->willReturnCallback(fn (string $page, string $layout = 'app', int $responseCode = 200): Response => new Response($page, $responseCode));
        $language = $this->createMock(Language::class);
        $language->method('__')->willReturnArgument(0);

        $controller = (new \ReflectionClass(FullImport::class))->newInstanceWithoutConstructor();
        foreach (['tpl' => $tpl, 'language' => $language, 'incomingRequest' => new IncomingRequest(files: $file === null ? [] : ['file' => $file])] as $name => $value) {
            (new \ReflectionProperty($controller, $name))->setValue($controller, $value);
        }
        $controller->init($this->import, $this->auth, new ImportStorage);

        return $controller;
    }
}

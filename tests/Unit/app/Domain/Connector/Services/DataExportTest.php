<?php

declare(strict_types=1);

namespace Unit\app\Domain\Connector\Services;

use Codeception\Test\Feature\Stub;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Domain\Audit\Repositories\Audit as AuditRepository;
use Leantime\Domain\Connector\Services\DataExport;
use Leantime\Domain\Tickets\Services\TodoExport;
use PHPUnit\Framework\MockObject\MockObject;
use Unit\TestCase;

/**
 * One thing ticked is a CSV file, two are a ZIP with both, and a file that fails is no file at all.
 */
final class DataExportTest extends TestCase
{
    use Stub;

    private TodoExport&MockObject $todoExport;

    private AuditRepository&MockObject $audit;

    protected function setUp(): void
    {
        parent::setUp();

        session(['userdata.id' => 7]);
        $this->audit = $this->createMock(AuditRepository::class);
        $this->todoExport = $this->createMock(TodoExport::class);
        $this->todoExport->method('todos')->willReturnCallback(fn () => self::file("ID\n11\n"));
    }

    public function test_one_thing_is_a_csv_file(): void
    {
        $this->todoExport->expects($this->never())->method('comments');
        $this->audit->expects($this->once())->method('storeEvent')->with('connector.export', 'todos', 'export', 0, 7);

        $export = $this->service()->create(['todos']);

        $this->assertMatchesRegularExpression('/^leantime-to-dos-\d{4}-\d\d-\d\d\.csv$/', $export['name']);
        $this->assertSame('text/csv; charset=utf-8', $export['type']);
        $this->assertSame("ID\n11\n", stream_get_contents($export['file']));
    }

    public function test_two_things_are_a_zip_with_both_files(): void
    {
        $before = self::leftBehind();
        $this->todoExport->method('comments')->willReturnCallback(fn () => self::file("To-do ID\n11\n"));

        $export = $this->service()->create(['todos', 'comments']);

        $this->assertMatchesRegularExpression('/^leantime-export-\d{4}-\d\d-\d\d\.zip$/', $export['name']);
        $this->assertSame('application/zip', $export['type']);
        $this->assertSame($before, self::leftBehind(), 'the ZIP is readable, but no longer in the temporary folder');

        $copy = self::file((string) stream_get_contents($export['file']));
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open(stream_get_meta_data($copy)['uri'], \ZipArchive::CHECKCONS));
        $this->assertSame(2, $zip->numFiles);
        $this->assertMatchesRegularExpression('/^leantime-to-dos-.+\.csv$/', (string) $zip->getNameIndex(0));
        $this->assertSame("ID\n11\n", $zip->getFromIndex(0));
        $this->assertMatchesRegularExpression('/^leantime-comments-.+\.csv$/', (string) $zip->getNameIndex(1));
        $this->assertSame("To-do ID\n11\n", $zip->getFromIndex(1));
    }

    public function test_when_the_second_file_fails_there_is_no_file(): void
    {
        $this->audit->expects($this->never())->method('storeEvent');
        $this->todoExport->method('comments')->willThrowException(new \RuntimeException('Could not write the export file.'));

        $this->expectException(\RuntimeException::class);
        $this->service()->create(['todos', 'comments']);
    }

    public function test_a_zip_that_cannot_be_written_is_an_error_and_leaves_nothing_behind(): void
    {
        $before = self::leftBehind();
        $gone = self::file('');
        unlink(stream_get_meta_data($gone)['uri']);
        $this->todoExport->method('comments')->willReturn($gone);

        try {
            @$this->service()->create(['todos', 'comments']);
            $this->fail('A ZIP without one of its files was handed over.');
        } catch (\RuntimeException) {
            $this->assertSame($before, self::leftBehind());
        }
    }

    public function test_without_the_right_to_manage_integrations_there_is_no_file(): void
    {
        $this->todoExport->expects($this->never())->method('todos');

        $this->expectException(AuthorizationException::class);
        $this->service(allowed: false)->create(['todos']);
    }

    /** @return array<int, string> */
    private static function leftBehind(): array
    {
        return glob(sys_get_temp_dir().'/lt-export*') ?: [];
    }

    /** @return resource */
    private static function file(string $content)
    {
        $file = tmpfile();
        fwrite($file, $content);
        rewind($file);

        return $file;
    }

    private function service(bool $allowed = true): DataExport
    {
        $service = new DataExport($this->todoExport, $this->audit);
        $service->setPermissionService($this->make(PermissionService::class, [
            'authorize' => function (string $permission) use ($allowed): void {
                if (! $allowed && $permission === 'connector.manage') {
                    throw new AuthorizationException;
                }
            },
        ]));

        return $service;
    }
}

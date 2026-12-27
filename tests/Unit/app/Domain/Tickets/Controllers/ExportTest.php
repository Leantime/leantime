<?php

declare(strict_types=1);

namespace Unit\app\Domain\Tickets\Controllers;

use Leantime\Domain\Tickets\Controllers\Export;
use Leantime\Domain\Tickets\Services\TodoExport;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * The download address: which file it asks for, how it is sent, and what it refuses.
 */
final class ExportTest extends TestCase
{
    public function test_a_project_s_to_dos_are_sent_as_a_file(): void
    {
        $export = $this->createMock(TodoExport::class);
        $export->expects($this->once())->method('todos')->with(5)->willReturn($this->file("ID\n11\n"));

        $response = $this->open($export, ['content' => 'todos', 'projectId' => '5']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('text/csv; charset=utf-8', $response->headers->get('Content-Type'));
        $this->assertMatchesRegularExpression('/^attachment; filename="leantime-to-dos-project-5-\d{4}-\d\d-\d\d\.csv"$/', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        ob_start();
        $response->sendContent();
        $this->assertSame("ID\n11\n", ob_get_clean());
    }

    public function test_without_a_project_it_is_every_project(): void
    {
        $export = $this->createMock(TodoExport::class);
        $export->expects($this->once())->method('comments')->with(null)->willReturn($this->file(''));

        $response = $this->open($export, ['content' => 'comments']);

        $this->assertStringContainsString('leantime-comments-all-projects-', (string) $response->headers->get('Content-Disposition'));
    }

    /**
     * @dataProvider badRequests
     *
     * @param  array<string, mixed>  $params
     */
    public function test_a_bad_address_never_becomes_every_project(array $params): void
    {
        $export = $this->createMock(TodoExport::class);
        $export->expects($this->never())->method('todos');
        $export->expects($this->never())->method('comments');

        $this->assertSame(400, $this->open($export, $params)->getStatusCode());
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function badRequests(): array
    {
        return [
            'not a number' => [['projectId' => 'abc']],
            // The middleware turns an empty value into null.
            'empty' => [['projectId' => null]],
            'zero' => [['projectId' => '0']],
            'a list' => [['projectId' => ['5']]],
            'unknown content' => [['content' => 'users']],
        ];
    }

    /** @param array<string, mixed> $params */
    private function open(TodoExport&MockObject $export, array $params): Response
    {
        $controller = (new \ReflectionClass(Export::class))->newInstanceWithoutConstructor();
        $controller->init($export);

        return $controller->get($params);
    }

    /** @return resource */
    private function file(string $content)
    {
        $file = fopen('php://temp', 'w+b');
        fwrite($file, $content);
        rewind($file);

        return $file;
    }
}

<?php

namespace Unit\app\Domain\Files\Tools;

use Laravel\Mcp\Request;
use Leantime\Domain\Files\Services\Files;
use Leantime\Domain\Files\Tools\AttachFileTool;
use Unit\TestCase;

/**
 * attachFile maps to-do/project onto the Files modules and wraps attachFileContent() or
 * attachFileFromUrl(); size, types, rights and safe downloading are the service's.
 */
final class AttachFileToolTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /** @var list<array{0: string, 1: array<int, mixed>}> */
    private array $calls = [];

    public function test_content_and_links_go_to_their_service_methods(): void
    {
        $tool = new AttachFileTool($this->files());

        $fromContent = $tool->handle(new Request(['attachTo' => 'task', 'id' => 41, 'fileName' => 'quote.pdf', 'content' => 'JVBERi0=']));
        $fromLink = $tool->handle(new Request(['attachTo' => 'project', 'id' => 7, 'url' => 'https://example.test/receipt.jpg']));

        $this->assertSame([
            ['attachFileContent', ['ticket', 41, 'quote.pdf', 'JVBERi0=']],
            ['attachFileFromUrl', ['project', 7, 'https://example.test/receipt.jpg', null]],
        ], $this->calls);
        $this->assertStringContainsString('File ID: 77', (string) $fromContent->content());
        $this->assertFalse($fromLink->isError());
    }

    public function test_unclear_requests_are_refused_without_calling_the_service(): void
    {
        $tool = new AttachFileTool($this->files());

        $this->assertTrue($tool->handle(new Request(['attachTo' => 'idea', 'id' => 1, 'url' => 'https://example.test/a.png']))->isError());
        $this->assertTrue($tool->handle(new Request(['attachTo' => 'doc', 'id' => 1, 'url' => 'https://example.test/a.png']))->isError());
        $neither = $tool->handle(new Request(['attachTo' => 'task', 'id' => 1]));
        $this->assertTrue($neither->isError());
        $this->assertStringContainsString('Send the file as content', (string) $neither->content(), 'neither sent: not the "not both" message');
        $both = $tool->handle(new Request(['attachTo' => 'task', 'id' => 1, 'content' => 'aGk=', 'fileName' => 'a.txt', 'url' => 'https://example.test/a.png']));
        $this->assertStringContainsString('not both', (string) $both->content());
        $this->assertTrue($tool->handle(new Request(['attachTo' => 'task', 'id' => 1, 'content' => 'aGk=']))->isError());
        $this->assertSame([], $this->calls);
    }

    public function test_the_services_reason_is_passed_on(): void
    {
        $files = $this->make(Files::class, ['attachFileFromUrl' => fn (): string => 'That link can\'t be used: it has to be a public http or https address.']);

        $response = (new AttachFileTool($files))->handle(new Request(['attachTo' => 'task', 'id' => 1, 'url' => 'http://10.0.0.1/x']));

        $this->assertTrue($response->isError());
        $this->assertStringContainsString('public http or https address', (string) $response->content());
    }

    private function files(): Files
    {
        $record = function (string $method): \Closure {
            return function (...$args) use ($method): array {
                $this->calls[] = [$method, $args];

                return ['realName' => 'quote.pdf', 'fileId' => '77'];
            };
        };

        return $this->make(Files::class, ['attachFileContent' => $record('attachFileContent'), 'attachFileFromUrl' => $record('attachFileFromUrl')]);
    }
}

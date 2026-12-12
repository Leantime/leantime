<?php

namespace Unit\app\Domain\Tickets\Tools;

use Laravel\Mcp\Request;
use Leantime\Core\Language;
use Leantime\Domain\Tickets\Services\Tickets;
use Leantime\Domain\Tickets\Tools\ArchiveTaskTool;
use Leantime\Domain\Tickets\Tools\DeleteTaskTool;
use Unit\TestCase;

/**
 * archiveTask sets the Archived status through patchTicket(); deleteTask wraps Tickets::delete()
 * and only runs once the person has confirmed.
 */
class ArchiveDeleteTaskToolsTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /** @var list<array{0: string, 1: array<int, mixed>}> */
    private array $calls = [];

    public function test_archive_sets_the_archived_status(): void
    {
        $tickets = $this->make(Tickets::class, ['patchTicket' => function ($id, $values) {
            $this->calls[] = ['patchTicket', [$id, $values]];

            return true;
        }]);

        $response = (new ArchiveTaskTool($tickets))->handle(new Request(['id' => 41]));

        $this->assertFalse($response->isError());
        $this->assertSame([['patchTicket', [41, ['status' => -1]]]], $this->calls);
    }

    public function test_delete_needs_confirm_and_reports_the_services_refusal(): void
    {
        $tickets = $this->make(Tickets::class, ['delete' => function ($id) {
            $this->calls[] = ['delete', [$id]];

            return $id === 41 ? true : ['msg' => 'notifications.ticket_delete_has_time', 'type' => 'error'];
        }]);
        $language = $this->make(Language::class, ['__' => fn (string $key) => $key === 'notifications.ticket_delete_has_time' ? 'This To-Do has time logged.' : $key]);
        $tool = new DeleteTaskTool($tickets, $language);

        $unconfirmed = $tool->handle(new Request(['id' => 41]));
        $deleted = $tool->handle(new Request(['id' => 41, 'confirm' => true]));
        $refused = $tool->handle(new Request(['id' => 42, 'confirm' => true]));

        $this->assertTrue($unconfirmed->isError());
        $this->assertFalse($deleted->isError());
        $this->assertTrue($refused->isError());
        $this->assertSame('This To-Do has time logged.', (string) $refused->content());
        $this->assertSame([['delete', [41]], ['delete', [42]]], $this->calls);
    }

    /**
     * confirm is optional in the schema, so a client that validates against it still reaches the
     * "ask first" answer; a refusal the service throws comes back as a tool error.
     */
    public function test_delete_confirm_is_optional_and_a_thrown_refusal_is_reported(): void
    {
        $tickets = $this->make(Tickets::class, ['delete' => function () {
            throw new \Leantime\Core\Exceptions\AuthorizationException('You are not allowed to delete this To-Do');
        }]);
        $tool = new DeleteTaskTool($tickets, $this->make(Language::class, ['__' => fn (string $key) => $key]));

        $schema = new \Illuminate\JsonSchema\JsonSchemaTypeFactory;
        $this->assertNotContains('confirm', \Illuminate\JsonSchema\JsonSchema::object($tool->schema($schema))->toArray()['required'] ?? []);

        $refused = $tool->handle(new Request(['id' => 41, 'confirm' => true]));
        $this->assertTrue($refused->isError());
        $this->assertStringContainsString('not allowed', (string) $refused->content());
    }
}

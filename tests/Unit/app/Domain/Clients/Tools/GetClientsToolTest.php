<?php

namespace Unit\app\Domain\Clients\Tools;

use Laravel\Mcp\Request;
use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Domain\Clients\Permissions\ClientsPermissions;
use Leantime\Domain\Clients\Services\Clients;
use Leantime\Domain\Clients\Tools\GetClientsTool;
use Unit\TestCase;

/**
 * getClients wraps Clients::getAll(), so it follows that method's permission (clients.view,
 * administrators by default). The check itself runs centrally for every tool call.
 */
final class GetClientsToolTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    public function test_lists_the_clients_with_their_ids(): void
    {
        $clients = $this->make(Clients::class, ['getAll' => fn (): array => [
            ['id' => 1, 'name' => 'Acme', 'internet' => 'acme.test', 'numberOfProjects' => 4],
            ['id' => 7, 'name' => 'Riverside Bakery', 'internet' => '', 'numberOfProjects' => 0],
        ]]);

        $text = (string) (new GetClientsTool($clients))->handle(new Request([]))->content();

        // Each client is a labelled record: the id can't be mistaken for the project count.
        $this->assertMatchesRegularExpression('/id\W+1\b.*?name\W+Acme.*?projects\W+4\b/si', $text);
        $this->assertMatchesRegularExpression('/id\W+7\b.*?name\W+Riverside Bakery.*?projects\W+0\b/si', $text);
        $this->assertStringNotContainsString('**1:**', $text);
    }

    public function test_says_so_when_there_are_no_clients(): void
    {
        $clients = $this->make(Clients::class, ['getAll' => fn (): array => []]);

        $this->assertSame('There are no clients yet.', (string) (new GetClientsTool($clients))->handle(new Request([]))->content());
    }

    public function test_the_wrapped_method_needs_clients_view(): void
    {
        $attributes = (new \ReflectionMethod(Clients::class, 'getAll'))->getAttributes(RequiresPermission::class);
        $this->assertCount(1, $attributes, 'Clients::getAll() needs exactly one RequiresPermission attribute.');
        $attribute = $attributes[0]->newInstance();

        $this->assertSame(ClientsPermissions::VIEW, $attribute->permission);
    }

    /**
     * A long client list is cut at MAX_CLIENTS and says how many there are, so the answer stays
     * a readable size and the assistant knows it hasn't seen them all.
     */
    public function test_a_long_list_is_cut_and_says_so(): void
    {
        $clients = $this->make(Clients::class, ['getAll' => fn (): array => array_map(fn (int $i): array => ['id' => $i, 'name' => "Client {$i}"], range(1, GetClientsTool::MAX_CLIENTS + 5))]);

        $text = (string) (new GetClientsTool($clients))->handle(new Request([]))->content();

        $this->assertSame(GetClientsTool::MAX_CLIENTS, preg_match_all('/\bClient \d+\b/', $text));
        $this->assertStringContainsString('Showing the first '.GetClientsTool::MAX_CLIENTS.' of '.(GetClientsTool::MAX_CLIENTS + 5).' clients.', $text);
    }
}

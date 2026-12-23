<?php

namespace Unit\app\Domain\Clients\Tools;

use Laravel\Mcp\Request;
use Leantime\Core\Exceptions\EntityExistsException;
use Leantime\Domain\Clients\Services\Clients;
use Leantime\Domain\Clients\Tools\CreateClientTool;
use Unit\TestCase;

/**
 * createClient wraps Clients::createClient(). The name rules and the permission are the
 * service's job.
 */
final class CreateClientToolTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    public function test_the_values_go_to_the_service_and_its_refusal_comes_back(): void
    {
        $calls = [];
        $tool = new CreateClientTool($this->make(Clients::class, ['createClient' => function (array $values) use (&$calls): int {
            $calls[] = $values;
            if ($values['name'] === 'Harbor Coffee') {
                throw new EntityExistsException('A client with this name already exists.');
            }

            return 12;
        }]));

        $this->assertSame('Created client #12.', (string) $tool->handle(new Request(['name' => 'Acme', 'website' => ' acme.test ', 'phone' => '555']))->content());
        $this->assertSame(['name' => 'Acme', 'phone' => '555', 'internet' => 'acme.test'], $calls[0]);

        $refused = $tool->handle(new Request(['name' => 'Harbor Coffee']));
        $this->assertTrue($refused->isError());
        $this->assertSame('A client with this name already exists.', (string) $refused->content());

        foreach ([['name' => ''], ['name' => ['Acme']], ['name' => 'Acme', 'email' => ['a@b.test']]] as $bad) {
            $this->assertTrue($tool->handle(new Request($bad))->isError(), json_encode($bad));
        }
        $this->assertCount(2, $calls);
    }

    public function test_the_description_states_facts_without_naming_tools(): void
    {
        $tool = new CreateClientTool($this->make(Clients::class));
        $text = $tool->description().' '.json_encode($tool->toArray()['inputSchema']);

        $this->assertDoesNotMatchRegularExpression('/\b(get|create)Clients?\b|addProject/', $text);
    }
}

<?php

namespace Unit\app\Domain\Projects\Tools;

use Laravel\Mcp\Request;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Domain\Modulemanager\Services\Modulemanager;
use Leantime\Domain\Projects\Services\Projects;
use Leantime\Domain\Projects\Tools\AddProjectTool;
use Unit\TestCase;

/**
 * addProject works for someone who doesn't know a client: clientId is optional, and the
 * tool tells the assistant to ask about a client first.
 */
final class AddProjectToolTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    public function test_client_id_is_optional_and_left_to_the_service_when_not_given(): void
    {
        $sent = [];
        $tool = new AddProjectTool(
            $this->make(Projects::class, ['addProject' => function (array $values) use (&$sent): int {
                $sent[] = $values;

                return 50;
            }]),
            $this->make(Modulemanager::class),
        );

        $this->assertSame(['name'], $tool->toArray()['inputSchema']['required']);

        $response = $tool->handle(new Request(['name' => 'Bathroom refresh']));

        $this->assertFalse($response->isError());
        $this->assertNull($sent[0]['clientId'], 'left out: the service uses the default client');
        $this->assertStringContainsString('ask the person whether the project is for a client', $tool->description());
        $this->assertStringContainsString('default client', $tool->description());

        $tool->handle(new Request(['name' => 'Website', 'clientId' => '7']));
        $this->assertSame('7', $sent[1]['clientId'], 'passed as given, for the service to check');
    }

    public function test_a_client_id_no_client_has_comes_back_as_the_services_message(): void
    {
        $tool = new AddProjectTool(
            $this->make(Projects::class, ['addProject' => function (): never {
                throw new ValidationException(['clientId' => ['There is no client with ID 99.']], 'There is no client with ID 99.');
            }]),
            $this->make(Modulemanager::class),
        );

        $response = $tool->handle(new Request(['name' => 'Enmotiv', 'clientId' => 99]));

        $this->assertTrue($response->isError());
        $this->assertStringContainsString('There is no client with ID 99.', (string) $response->content());
    }
}

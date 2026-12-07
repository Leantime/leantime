<?php

namespace Unit\app\Domain\Projects\Tools;

use Laravel\Mcp\Request;
use Leantime\Domain\Modulemanager\Services\Modulemanager;
use Leantime\Domain\Projects\Services\Projects;
use Leantime\Domain\Projects\Tools\AddProjectTool;
use Unit\TestCase;

/**
 * addProject works for someone who doesn't know a client: clientId is optional, and the
 * tool tells the assistant to ask about a client first.
 */
class AddProjectToolTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    public function test_client_id_is_optional_and_left_to_the_service_when_not_given(): void
    {
        $sent = [];
        $tool = new AddProjectTool(
            $this->make(Projects::class, ['addProject' => function (array $values) use (&$sent) {
                $sent[] = $values;

                return 50;
            }]),
            $this->make(Modulemanager::class),
        );

        $this->assertSame(['name'], $tool->toArray()['inputSchema']['required']);

        $response = $tool->handle(new Request(['name' => 'Bathroom refresh']));

        $this->assertFalse($response->isError());
        $this->assertSame(0, $sent[0]['clientId']);
        $this->assertStringContainsString('ask the person whether the project is for a client', $tool->description());
    }
}

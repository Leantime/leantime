<?php

namespace Unit\app\Domain\Projects\Controllers;

use Leantime\Core\Language;
use Leantime\Core\UI\Template;
use Leantime\Domain\Clients\Services\Clients;
use Leantime\Domain\Projects\Controllers\ShowProject;
use Leantime\Domain\Projects\Services\Projects;
use Leantime\Domain\Tickets\Services\Tickets;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * Project settings, Integrations: an emptied Slack or Mattermost address is saved as empty. Empty
 * form fields arrive as null, which used to end in a server error with the old address kept.
 */
final class ClearChatWebhookTest extends TestCase
{
    protected function tearDown(): void
    {
        $_POST = [];
        parent::tearDown();
    }

    /**
     * @dataProvider apps
     */
    public function test_the_address_is_saved_as_sent(string $button, string $field, string $method, ?string $sent, string $saved): void
    {
        session(['userdata.id' => 5, 'userdata.role' => 'owner', 'currentProject' => 8]);
        $_POST = [$button => '1', $field => $sent];

        $projects = $this->createMock(Projects::class);
        $projects->method('getProject')->willReturn(['id' => 8]);
        $projects->method('isUserAssignedToProject')->willReturn(true);
        $projects->expects($this->once())->method($method)->with(8, $saved);

        $tpl = $this->createMock(Template::class);
        $tpl->method('display')->willReturn(new Response);

        $controller = (new \ReflectionClass(ShowProject::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(ShowProject::class, 'tpl'))->setValue($controller, $tpl);
        (new \ReflectionProperty(ShowProject::class, 'language'))->setValue($controller, $this->createMock(Language::class));
        $controller->init($projects, $this->createMock(Tickets::class), $this->createMock(Clients::class));
        $controller->post(['id' => '8']);
    }

    /**
     * @return array<string, array{string, string, string, ?string, string}>
     */
    public static function apps(): array
    {
        return [
            'Slack, emptied' => ['slackSave', 'slackWebhookURL', 'saveSlackWebhook', null, ''],
            'Slack, filled in' => ['slackSave', 'slackWebhookURL', 'saveSlackWebhook', 'https://example.com/a', 'https://example.com/a'],
            'Mattermost, emptied' => ['mattermostSave', 'mattermostWebhookURL', 'saveMattermostWebhook', null, ''],
            'Mattermost, filled in' => ['mattermostSave', 'mattermostWebhookURL', 'saveMattermostWebhook', 'https://example.com/b', 'https://example.com/b'],
        ];
    }
}

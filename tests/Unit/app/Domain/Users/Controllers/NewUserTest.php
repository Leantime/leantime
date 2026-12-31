<?php

namespace Unit\app\Domain\Users\Controllers;

use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\Language;
use Leantime\Core\Plugins\Plugins;
use Leantime\Core\UI\Template;
use Leantime\Domain\Clients\Services\Clients as ClientService;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Users\Controllers\NewUser;
use Leantime\Domain\Users\Services\Users as UserService;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * The invite screen shows the message for whatever inviteUser() reports, so a refusal (a
 * project that's gone, a role above your own) is never shown as a successful invite.
 */
final class NewUserTest extends TestCase
{
    /** @var list<array{0: string, 1: string}> */
    private array $notifications = [];

    /** @var array<string, mixed> */
    private array $assigned = [];

    private array $originalPost = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }

        $plugins = $this->createMock(Plugins::class);
        $plugins->method('getEnabledPluginPaths')->willReturn([]);
        app()->instance(Plugins::class, $plugins);

        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('currentUserCan')->willReturn(true);
        app()->instance(PermissionService::class, $permissions);

        $this->originalPost = $_POST;
        $this->notifications = [];
    }

    protected function tearDown(): void
    {
        $_POST = $this->originalPost;

        parent::tearDown();
    }

    /** Someone you invite usually has work to do, so the window starts on Editor. */
    public function test_a_new_person_starts_as_editor(): void
    {
        app()->instance(UserService::class, $this->createMock(UserService::class));
        app()->instance(ProjectService::class, $this->createMock(ProjectService::class));
        app()->instance(ClientService::class, $this->createMock(ClientService::class));

        $assigned = [];
        $tpl = $this->createMock(Template::class);
        $tpl->method('assign')->willReturnCallback(function (string $name, mixed $value) use (&$assigned): void {
            $assigned[$name] = $value;
        });
        $tpl->method('displayPartial')->willReturn(new Response(''));

        (new NewUser($this->createMock(IncomingRequest::class), $tpl, $this->createMock(Language::class)))->get([]);

        $this->assertSame(20, $assigned['values']['role']);
    }

    public function test_each_status_shows_its_own_message(): void
    {
        foreach (['invite_project_not_found', 'user_exists', 'role_not_allowed'] as $status) {
            $this->submitInvite($status);
        }
        $this->submitInvite('success');

        $this->assertSame([
            ['notification.invite_project_not_found', 'error'],
            ['notification.user_exists', 'error'],
            ['notification.role_not_allowed', 'error'],
            ['notification.user_invited_successfully', 'success'],
        ], $this->notifications);
    }

    /** The window closes once the invite is out; after a refusal it stays, with what was typed. */
    public function test_only_a_sent_invite_closes_the_window(): void
    {
        $this->submitInvite('user_exists');
        $this->assertArrayNotHasKey('invited', $this->assigned);
        $this->assertSame('sam@example.com', $this->assigned['values']['user']);

        $this->submitInvite('success');
        $this->assertTrue($this->assigned['invited']);

        $template = (string) file_get_contents(APP_ROOT.'/app/Domain/Users/Templates/newUser.blade.php');
        $this->assertMatchesRegularExpression('/@if \(\$invited \?\? false\).*?leantime\.modals\.closeModal\(\).*?@endif/s', $template);
    }

    private function submitInvite(string $status): void
    {
        $users = $this->createMock(UserService::class);
        $users->method('inviteUser')->willReturn($status);
        $users->method('invitesStayInOwnClient')->willReturn(true);
        app()->instance(UserService::class, $users);
        app()->instance(ProjectService::class, $this->createMock(ProjectService::class));
        app()->instance(ClientService::class, $this->createMock(ClientService::class));

        $tpl = $this->createMock(Template::class);
        $tpl->method('setNotification')->willReturnCallback(function (string $message, string $type): void {
            $this->notifications[] = [$message, $type];
        });
        $this->assigned = [];
        $tpl->method('assign')->willReturnCallback(function (string $name, mixed $value): void {
            $this->assigned[$name] = $value;
        });
        $tpl->method('displayPartial')->willReturn(new Response(''));

        $language = $this->createMock(Language::class);
        $language->method('__')->willReturnArgument(0);

        $_POST = ['save' => '1', 'firstname' => 'Sam', 'lastname' => '', 'user' => 'sam@example.com', 'phone' => '', 'role' => '20', 'jobTitle' => '', 'jobLevel' => '', 'department' => '', 'client' => ''];

        (new NewUser($this->createMock(IncomingRequest::class), $tpl, $language))->post([]);
    }
}

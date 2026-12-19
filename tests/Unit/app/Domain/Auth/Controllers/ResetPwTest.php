<?php

namespace Unit\app\Domain\Auth\Controllers;

use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\Language;
use Leantime\Core\Plugins\Plugins;
use Leantime\Core\UI\Template;
use Leantime\Domain\Auth\Controllers\ResetPw;
use Leantime\Domain\Auth\Services\Auth as AuthService;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * Opening a reset link: a working one shows the new-password form; one that expired or was
 * already used shows the request form with a line saying why. Opening it never uses it up.
 */
class ResetPwTest extends TestCase
{
    /** @var list<array{0: string, 1: string}> */
    private array $notifications = [];

    /** @var list<string> */
    private array $shown = [];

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

        $this->notifications = [];
        $this->shown = [];
    }

    private function open(array $params, bool $linkWorks): void
    {
        $auth = $this->createMock(AuthService::class);
        $auth->method('validateResetLink')->willReturn($linkWorks);
        $auth->expects($this->never())->method('changePw');
        app()->instance(AuthService::class, $auth);

        $tpl = $this->createMock(Template::class);
        $tpl->method('setNotification')->willReturnCallback(function (string $message, string $type): void {
            $this->notifications[] = [$message, $type];
        });
        $tpl->method('display')->willReturnCallback(function (string $template) {
            $this->shown[] = $template;

            return new Response('');
        });

        $language = $this->createMock(Language::class);
        $language->method('__')->willReturnArgument(0);

        (new ResetPw($this->createMock(IncomingRequest::class), $tpl, $language))->get($params);
    }

    public function test_a_working_link_shows_the_new_password_form(): void
    {
        $this->open(['id' => 'abc'], true);

        $this->assertSame(['auth.resetPw'], $this->shown);
        $this->assertSame([], $this->notifications);
    }

    public function test_an_expired_or_used_link_says_why_on_the_request_form(): void
    {
        $this->open(['id' => 'abc'], false);

        $this->assertSame(['auth.requestPwLink'], $this->shown);
        $this->assertSame([['notifications.reset_link_expired', 'info']], $this->notifications);
    }

    public function test_the_plain_request_page_has_no_notice(): void
    {
        $this->open([], false);

        $this->assertSame(['auth.requestPwLink'], $this->shown);
        $this->assertSame([], $this->notifications);
    }
}

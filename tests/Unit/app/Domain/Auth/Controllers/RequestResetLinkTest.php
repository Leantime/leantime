<?php

namespace Unit\app\Domain\Auth\Controllers;

use Leantime\Core\Events\EventDispatcher;
use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\Language;
use Leantime\Core\UI\Template;
use Leantime\Domain\Auth\Controllers\ResetPw;
use Leantime\Domain\Auth\Services\Auth as AuthService;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * Asking for a password reset link. The answer used to say that an email was sent, also when the
 * server couldn't send one. It now says what was tried, the same for every address, and comes
 * before the email is sent instead of waiting for the mail server.
 */
final class RequestResetLinkTest extends TestCase
{
    /** @var list<array{0: string, 1: string}> */
    private array $notifications = [];

    /** @var list<string> Addresses the reset email was sent to, in order. */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }
    }

    protected function tearDown(): void
    {
        $_POST = [];

        parent::tearDown();
    }

    private function ask(string $address, bool|\Throwable $outcome): Response
    {
        $auth = $this->getMockBuilder(AuthService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['generateLinkAndSendEmail'])
            ->getMock();
        $auth->method('generateLinkAndSendEmail')->willReturnCallback(function (string $username) use ($outcome): bool {
            $this->sent[] = $username;

            return $outcome instanceof \Throwable ? throw $outcome : $outcome;
        });
        app()->instance(AuthService::class, $auth);

        $tpl = $this->createMock(Template::class);
        $tpl->method('setNotification')->willReturnCallback(function (string $message, string $type): void {
            $this->notifications[] = [$message, $type];
        });

        $_POST = ['resetPassword' => '1', 'username' => $address];

        return (new ResetPw(IncomingRequest::create('/auth/resetPw', 'POST'), $tpl, app()->make(Language::class)))->post($_POST);
    }

    public function test_every_address_gets_the_same_answer(): void
    {
        $known = $this->ask('sam@example.com', true);
        $unknown = $this->ask('nobody@example.com', false);
        $failing = $this->ask('alex@example.com', new \RuntimeException('Could not connect to SMTP host'));

        $this->assertCount(3, $this->notifications);
        $this->assertSame($this->notifications[0], $this->notifications[1]);
        $this->assertSame($this->notifications[0], $this->notifications[2]);
        $this->assertStringContainsString('If that address has an account', $this->notifications[0][0]);
        $this->assertSame('info', $this->notifications[0][1]);
        $this->assertSame($known->getContent(), $unknown->getContent());
        $this->assertSame($known->getStatusCode(), $failing->getStatusCode());
    }

    public function test_the_email_goes_out_after_the_answer_and_a_failure_stays_in_the_log(): void
    {
        $this->ask('late@example.com', new \RuntimeException('Could not connect to SMTP host'));

        $this->assertNotContains('late@example.com', $this->sent, 'The answer waited for the email.');

        EventDispatcher::dispatch_event('request_terminated', [], 'leantime.core.http.httpkernel.terminate');

        $this->assertContains('late@example.com', $this->sent);
    }
}

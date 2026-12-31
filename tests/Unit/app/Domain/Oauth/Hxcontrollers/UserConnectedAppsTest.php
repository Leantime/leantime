<?php

namespace Unit\app\Domain\Oauth\Hxcontrollers;

use Codeception\Test\Feature\Stub;
use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\UI\Template;
use Leantime\Domain\Oauth\Hxcontrollers\UserConnectedApps;
use Leantime\Domain\Oauth\Services\ConnectedApps;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * Disconnecting someone's app from the edit user page changes something only on DELETE.
 */
final class UserConnectedAppsTest extends TestCase
{
    use Stub;

    /** @var array<int, array{0: int, 1: string}> */
    private array $disconnected = [];

    private function controller(string $method): UserConnectedApps
    {
        $controller = (new \ReflectionClass(UserConnectedApps::class))->newInstanceWithoutConstructor();
        $controller->tpl = $this->make(Template::class, [
            'assign' => null,
            'setNotification' => null,
            'emptyResponse' => fn (int $code = 200) => new Response('', $code),
        ]);
        (new \ReflectionProperty($controller, 'incomingRequest'))->setValue($controller, IncomingRequest::create('/hx/oauth/userConnectedApps/disconnect/2?id=2&clientId=claude', $method));
        $controller->init($this->make(ConnectedApps::class, [
            'getConnectedAppsOfUser' => [],
            'disconnectAppOfUser' => function (int $userId, string $clientId): bool {
                $this->disconnected[] = [$userId, $clientId];

                return true;
            },
        ]));

        return $controller;
    }

    public function test_only_a_delete_request_disconnects(): void
    {
        foreach (['GET', 'POST'] as $method) {
            $this->assertSame(405, $this->controller($method)->disconnect()->getStatusCode(), $method);
        }
        $this->assertSame([], $this->disconnected);

        $this->assertNull($this->controller('DELETE')->disconnect());
        $this->assertSame([[2, 'claude']], $this->disconnected);
    }
}

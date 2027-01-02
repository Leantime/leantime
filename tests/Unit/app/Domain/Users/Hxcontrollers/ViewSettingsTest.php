<?php

namespace Unit\app\Domain\Users\Hxcontrollers;

use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\UI\Template;
use Leantime\Domain\Users\Hxcontrollers\ViewSettings;
use Leantime\Domain\Users\Services\Users;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

final class ViewSettingsTest extends TestCase
{
    public function test_only_a_posted_known_timeframe_is_saved(): void
    {
        $this->assertSame([200, [['views', 'roadmap', 'Week']]], $this->save('POST', ['view' => 'roadmap', 'value' => 'Week']));
        $this->assertSame([405, []], $this->save('GET', ['view' => 'roadmap', 'value' => 'Week']));
        $this->assertSame([422, []], $this->save('POST', ['view' => 'roadmap', 'value' => 'Year']));
        $this->assertSame([422, []], $this->save('POST', ['view' => 'modals', 'value' => 'Week']));
        $this->assertSame([422, []], $this->save('POST', []));
    }

    /** @return array{int, list<array{string, string, string}>} The answer's status and what was saved. */
    private function save(string $method, array $parameters): array
    {
        $saved = [];
        $users = $this->createMock(Users::class);
        $users->method('updateUserSettings')->willReturnCallback(function (string $category, string $setting, string $value) use (&$saved): bool {
            $saved[] = [$category, $setting, $value];

            return true;
        });
        $tpl = $this->createMock(Template::class);
        $tpl->method('emptyResponse')->willReturnCallback(fn (int $code = 200): Response => new Response('', $code));

        $class = new \ReflectionClass(ViewSettings::class);
        $controller = $class->newInstanceWithoutConstructor();
        foreach (['incomingRequest' => IncomingRequest::create('/hx/users/viewSettings/save', $method, $parameters), 'tpl' => $tpl, 'userService' => $users] as $name => $value) {
            $class->getProperty($name)->setValue($controller, $value);
        }

        return [$controller->save()->getStatusCode(), $saved];
    }
}

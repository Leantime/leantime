<?php

namespace Unit\app\Domain\Widgets\Hxcontrollers;

use Leantime\Core\Events\EventDispatcher;
use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\UI\SideApps\SideAppRegistry;
use Leantime\Core\UI\Template;
use Leantime\Domain\Api\Services\Api as ApiService;
use Leantime\Domain\Calendar\Events\CalendarDisplayUpdated;
use Leantime\Domain\Calendar\Services\Calendar as CalendarService;
use Leantime\Domain\Widgets\Hxcontrollers\Calendar;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * The "hide done To-Dos" toggle (#3236) changes a saved preference, so it must only act on POST:
 * the Frontcontroller dispatches GET to custom actions too and the origin check skips GET.
 */
final class CalendarToggleDoneTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /**
     * @param  \ArrayObject  $savedStates  Records [submenu, state] pairs persisted
     */
    private function controllerFor(string $method, \ArrayObject $savedStates, string|false $currentState = false): Calendar
    {
        $request = IncomingRequest::create('/widgets/calendar/toggleDone', $method);

        $tpl = $this->make(Template::class, [
            'getToggleState' => fn (string $name) => $currentState,
            'emptyResponse' => fn ($code = 200): Response => new Response('', $code),
            'assign' => fn (): null => null,
        ]);

        $apiService = $this->make(ApiService::class, [
            'setSubmenuState' => function (string $submenu, string $state) use ($savedStates): void {
                $savedStates->append([$submenu, $state]);
            },
        ]);

        $calendarService = $this->make(CalendarService::class, [
            'getMyExternalCalendars' => fn (): array => [],
            'getCalendar' => fn (): array => [],
        ]);

        $controller = (new \ReflectionClass(Calendar::class))->newInstanceWithoutConstructor();
        foreach (['incomingRequest' => $request, 'tpl' => $tpl] as $property => $value) {
            $reflection = new \ReflectionProperty(Calendar::class, $property);
            $reflection->setValue($controller, $value);
        }
        $controller->init($calendarService, $apiService);

        return $controller;
    }

    public function test_get_is_rejected_without_changing_the_preference(): void
    {
        $savedStates = new \ArrayObject;

        $response = $this->controllerFor('GET', $savedStates)->toggleDone();

        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame(Response::HTTP_METHOD_NOT_ALLOWED, $response->getStatusCode());
        $this->assertCount(0, $savedStates);
    }

    public function test_post_flips_the_preference(): void
    {
        $savedStates = new \ArrayObject;

        $this->assertNull($this->controllerFor('POST', $savedStates)->toggleDone());
        $this->assertNull($this->controllerFor('POST', $savedStates, 'hide')->toggleDone());

        $this->assertSame(
            [[Calendar::HIDE_DONE_TOGGLE, 'hide'], [Calendar::HIDE_DONE_TOGGLE, 'show']],
            $savedStates->getArrayCopy()
        );
    }

    public function test_the_side_panels_calendar_is_told_when_the_preference_changes(): void
    {
        $announced = 0;
        EventDispatcher::add_event_listener(CalendarDisplayUpdated::class, function () use (&$announced): void {
            $announced++;
        });

        $this->controllerFor('GET', new \ArrayObject)->toggleDone();
        $this->assertSame(0, $announced);

        $this->controllerFor('POST', new \ArrayObject)->toggleDone();
        $this->assertSame(1, $announced);

        $registry = new SideAppRegistry;
        $this->app->instance(SideAppRegistry::class, $registry);
        require APP_ROOT.'/app/Domain/Calendar/register.php';
        $this->assertContains(CalendarDisplayUpdated::class, array_values($registry->all())[0]->refreshOn);
    }
}

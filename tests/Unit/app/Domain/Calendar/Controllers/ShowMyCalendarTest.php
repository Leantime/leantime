<?php

namespace Unit\app\Domain\Calendar\Controllers;

use Leantime\Core\UI\Template;
use Leantime\Domain\Calendar\Controllers\ShowMyCalendar;
use Leantime\Domain\Calendar\Services\Calendar;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * A link can open My Calendar on a day. Anything that isn't a real day opens it on today.
 */
final class ShowMyCalendarTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /** @var array<string, mixed> */
    private array $assigned = [];

    public function test_it_opens_on_the_day_in_the_link(): void
    {
        $this->assertSame('2026-11-25', $this->openOn(['date' => '2026-11-25']));
    }

    public function test_without_a_real_day_it_opens_on_today(): void
    {
        foreach ([[], ['date' => ''], ['date' => '2026-02-30'], ['date' => '25.11.2026'], ['date' => "2026-11-25'"], ['date' => ['2026-11-25']]] as $params) {
            $this->assertNull($this->openOn($params), json_encode($params));
        }
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function openOn(array $params): ?string
    {
        session(['userdata' => ['id' => 7]]);

        $controller = (new \ReflectionClass(ShowMyCalendar::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($controller, 'tpl'))->setValue($controller, $this->make(Template::class, [
            'assign' => function (string $name, mixed $value): void {
                $this->assigned[$name] = $value;
            },
            'display' => new Response,
        ]));
        $controller->init($this->make(Calendar::class, ['getCalendar' => [], 'getMyExternalCalendars' => []]));
        $controller->get($params);

        return $this->assigned['openOn'];
    }
}

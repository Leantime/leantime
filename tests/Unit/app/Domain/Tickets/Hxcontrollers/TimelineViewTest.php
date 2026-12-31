<?php

namespace Unit\app\Domain\Tickets\Hxcontrollers;

use Leantime\Core\Http\IncomingRequest;
use Leantime\Domain\Tickets\Hxcontrollers\TimelineView;
use Leantime\Domain\Tickets\Services\TimelineViewSettings;
use Unit\TestCase;

final class TimelineViewTest extends TestCase
{
    public function test_a_save_loads_the_page_again_without_an_old_show_tasks_link(): void
    {
        $this->assertSame(['true', null], $this->saveOn('/tickets/roadmap'));
        $this->assertSame(['true', null], $this->saveOn('/tickets/roadmap?type=bug'));
        $this->assertSame([null, BASE_URL.'/tickets/roadmap'], $this->saveOn('/tickets/roadmap?showTasks=true'));
        $this->assertSame([null, BASE_URL.'/tickets/roadmap?users=3'], $this->saveOn('/tickets/roadmap?showTasks=true&users=3'));
    }

    /** @return array{?string, ?string} The answer's HX-Refresh and HX-Redirect. */
    private function saveOn(string $page): array
    {
        $settings = $this->createMock(TimelineViewSettings::class);
        $settings->expects($this->once())->method('saveForCurrentUser')->with(5, 'milestones', true, false)->willReturn(true);
        $request = IncomingRequest::create('/hx/tickets/timelineView/save', 'POST', ['projectId' => '5', 'show' => 'milestones', 'finished' => '1']);
        $request->headers->set('HX-Current-URL', BASE_URL.$page);

        $class = new \ReflectionClass(TimelineView::class);
        $controller = $class->newInstanceWithoutConstructor();
        $class->getProperty('incomingRequest')->setValue($controller, $request);
        $class->getProperty('timelineViewSettings')->setValue($controller, $settings);
        $headers = $controller->save()->headers;

        return [$headers->get('HX-Refresh'), $headers->get('HX-Redirect')];
    }
}

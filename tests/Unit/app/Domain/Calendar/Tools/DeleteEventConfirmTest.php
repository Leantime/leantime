<?php

namespace Unit\app\Domain\Calendar\Tools;

use Laravel\Mcp\Request;
use Leantime\Domain\Calendar\Services\Calendar;
use Leantime\Domain\Calendar\Tools\DeleteCalendarEventTool;
use Unit\TestCase;

/**
 * deleteEvent deletes nothing until the call says the person confirmed, like deleteTask.
 */
final class DeleteEventConfirmTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    public function test_an_event_is_deleted_only_with_confirm(): void
    {
        $deleted = [];
        $tool = new DeleteCalendarEventTool($this->make(Calendar::class, ['delEvent' => function ($id) use (&$deleted): int {
            $deleted[] = $id;

            return 1;
        }]));

        foreach ([['id' => 4], ['id' => 4, 'confirm' => false], ['id' => 4, 'confirm' => 'true']] as $arguments) {
            $response = $tool->handle(new Request($arguments));
            $this->assertTrue($response->isError(), json_encode($arguments));
            $this->assertStringContainsString('Nothing was deleted. Ask the person to confirm', (string) $response->content());
        }
        $this->assertSame([], $deleted);

        $this->assertSame('Event deleted successfully.', (string) $tool->handle(new Request(['id' => 4, 'confirm' => true]))->content());
        $this->assertSame([4], $deleted);
        $this->assertStringContainsString('Nothing is deleted without confirm: true.', $tool->description());
    }
}

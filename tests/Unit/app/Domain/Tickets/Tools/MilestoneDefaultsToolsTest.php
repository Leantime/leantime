<?php

namespace Unit\app\Domain\Tickets\Tools;

use Laravel\Mcp\Request;
use Leantime\Domain\Tickets\Services\Tickets;
use Leantime\Domain\Tickets\Tools\AddMilestonesForProjectTool;
use Leantime\Domain\Tickets\Tools\AddMilestoneTool;
use Unit\TestCase;

/**
 * A milestone's colour and owner are optional for assistants: left out, the milestone takes the
 * theme's colour and the caller as owner (quickAddMilestone()'s default), as on the web.
 */
final class MilestoneDefaultsToolsTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    public function test_add_milestone_without_colour_or_owner_uses_the_defaults(): void
    {
        $sent = [];
        $tickets = $this->make(Tickets::class, [
            'quickAddMilestone' => function (array $params) use (&$sent): int {
                $sent[] = $params;

                return 41;
            },
        ]);
        $tool = new AddMilestoneTool($tickets);

        $text = (string) $tool->handle(new Request(['headline' => 'Launch', 'projectId' => 5, 'editFrom' => '2027-01-04', 'editTo' => '2027-01-29']))->content();

        $this->assertStringContainsString('ID: 41', $text);
        $this->assertSame('', $sent[0]['tags'], 'no colour: the theme colour');
        $this->assertArrayNotHasKey('editorId', $sent[0], 'no owner: the service makes the caller the owner');

        $tool->handle(new Request(['headline' => 'Launch', 'projectId' => 5, 'editFrom' => '2027-01-04', 'editTo' => '2027-01-29', 'color' => '#1b75bb', 'editorId' => 7]));
        $this->assertSame('#1b75bb', $sent[1]['tags']);
        $this->assertSame(7, $sent[1]['editorId']);
    }

    public function test_add_milestones_for_project_needs_no_colour_or_owner(): void
    {
        $sent = [];
        $tickets = $this->make(Tickets::class, [
            'quickAddMilestone' => function (array $params) use (&$sent): int {
                $sent[] = $params;

                return 40 + count($sent);
            },
        ]);

        $text = (string) (new AddMilestonesForProjectTool($tickets))->handle(new Request(['projectId' => 5, 'milestones' => [
            ['headline' => 'Phase 1', 'editFrom' => '2027-01-04', 'editTo' => '2027-01-15'],
            ['headline' => 'Phase 2', 'editFrom' => '2027-01-18', 'editTo' => '2027-01-29', 'color' => '#FF0000'],
        ]]))->content();

        $this->assertCount(2, $sent, $text);
        $this->assertSame('', $sent[0]['tags']);
        $this->assertSame('#FF0000', $sent[1]['tags']);
        $this->assertArrayNotHasKey('editorId', $sent[0]);
    }
}

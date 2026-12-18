<?php

namespace Unit\app\Domain\Goalcanvas\Controllers;

use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\Language;
use Leantime\Core\UI\Template;
use Leantime\Domain\Comments\Repositories\Comments as CommentRepository;
use Leantime\Domain\Goalcanvas\Controllers\EditCanvasItem;
use Leantime\Domain\Goalcanvas\Repositories\Goalcanvas as GoalcanvasRepository;
use Leantime\Domain\Goalcanvas\Services\Goalcanvas as GoalcanvasService;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Tickets\Services\Tickets as TicketService;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * Removing the last linked milestone changes both the readout value and whether
 * currentValue is manually editable, so the fragment response must opt into the
 * readout's out-of-band refresh.
 */
class EditCanvasItemMilestoneUnlinkTest extends TestCase
{
    public function test_unlink_fragment_reloads_the_goal_and_requests_a_readout_refresh(): void
    {
        $assigned = [];
        $removed = [];

        $goalService = $this->createMock(GoalcanvasService::class);
        $goalService->method('removeMilestoneFromGoal')->willReturnCallback(function (int $goalId, int $milestoneId) use (&$removed): bool {
            $removed = [$goalId, $milestoneId];

            return true;
        });
        $goalService->method('getGoalItem')->willReturn([
            'id' => 5,
            'projectId' => 7,
            'metricType' => 'percent',
            'startValue' => 0,
            'currentValue' => 0,
            'endValue' => 100,
            'setting' => 'linkonly',
        ]);
        $goalService->method('getGoalMilestones')->willReturn([
            'milestones' => [],
            'summary' => ['total' => 0, 'done' => 0, 'inProgress' => 0, 'notStarted' => 0],
        ]);
        app()->instance(GoalcanvasService::class, $goalService);

        $ticketService = $this->createMock(TicketService::class);
        $ticketService->method('getAllMilestones')->willReturn([]);
        app()->instance(TicketService::class, $ticketService);
        app()->instance(GoalcanvasRepository::class, $this->createMock(GoalcanvasRepository::class));
        app()->instance(CommentRepository::class, $this->createMock(CommentRepository::class));
        app()->instance(ProjectService::class, $this->createMock(ProjectService::class));

        $tpl = $this->createMock(Template::class);
        $tpl->method('assign')->willReturnCallback(function (string $name, mixed $value) use (&$assigned): void {
            $assigned[$name] = $value;
        });
        $tpl->method('displayPartial')->willReturnCallback(
            fn (string $template, int $responseCode = 200) => new Response($template, $responseCode)
        );

        $controller = new EditCanvasItem(
            $this->createMock(IncomingRequest::class),
            $tpl,
            $this->createMock(Language::class),
        );

        $_POST['removeMilestone'] = 10;
        try {
            $response = $controller->post(['id' => 5]);
        } finally {
            unset($_POST['removeMilestone']);
        }

        $this->assertSame([5, 10], $removed);
        $this->assertSame('goalcanvas::partials.milestonesSection', $response->getContent());
        $this->assertTrue($assigned['refreshGoalReadout'] ?? false);
        $this->assertArrayNotHasKey('currentValueSource', $assigned['canvasItem']);
    }
}

<?php

namespace Leantime\Domain\Goalcanvas\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Core\Exceptions\Contracts\LeantimeExceptionInterface;
use Leantime\Domain\Goalcanvas\Services\Goalcanvas;

/**
 * Unlink one milestone from a goal, keeping the goal's other milestones.
 * Wraps Goalcanvas::removeMilestoneFromGoal().
 */
#[IsReadOnly(false)]
#[IsDestructive(true)]
#[IsIdempotent]
#[IsOpenWorld(false)]
class UnlinkGoalFromMilestoneTool extends Tool
{
    public function __construct(
        private readonly Goalcanvas $goalcanvasService,
    ) {}

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'goalId' => $schema->integer()
                ->description('ID of the goal (from getAllGoals).')
                ->required(),
            'milestoneId' => $schema->integer()
                ->description('ID of the milestone to unlink (from findMilestones).')
                ->required(),
        ];
    }

    public function name(): string
    {
        return 'unlinkGoalFromMilestone';
    }

    public function title(): string
    {
        return 'Unlink Goal From Milestone';
    }

    public function description(): string
    {
        return 'Unlinks one milestone from a goal. The goal\'s other milestones stay linked, and the milestone itself isn\'t changed.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $goalId = (int) $request->get('goalId', 0);
        $milestoneId = (int) $request->get('milestoneId', 0);

        try {
            $unlinked = $this->goalcanvasService->removeMilestoneFromGoal($goalId, $milestoneId);
        } catch (LeantimeExceptionInterface $e) {
            return Response::error($e->getClientMessage());
        }

        if (! $unlinked) {
            return Response::text("Milestone #{$milestoneId} wasn't linked to goal #{$goalId}, so nothing changed.");
        }

        return Response::text("Milestone #{$milestoneId} is no longer linked to goal #{$goalId}.");
    }
}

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
 * Link a milestone to a goal, keeping the goal's other milestones.
 * Wraps Goalcanvas::addMilestoneToGoal().
 */
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsIdempotent]
#[IsOpenWorld(false)]
class LinkGoalToMilestoneTool extends Tool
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
                ->description('ID of the milestone (from findMilestones). It must be in the same project as the goal.')
                ->required(),
        ];
    }

    public function name(): string
    {
        return 'linkGoalToMilestone';
    }

    public function title(): string
    {
        return 'Link Goal To Milestone';
    }

    public function description(): string
    {
        return 'Links a milestone to a goal, so the goal shows that milestone\'s progress. A goal can have several milestones: the ones already linked stay linked. The milestone must be in the same project as the goal. Linking a milestone that is already linked changes nothing.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $goalId = (int) $request->get('goalId', 0);
        $milestoneId = (int) $request->get('milestoneId', 0);

        try {
            $linked = $this->goalcanvasService->addMilestoneToGoal($goalId, $milestoneId);
        } catch (LeantimeExceptionInterface $e) {
            return Response::error($e->getClientMessage());
        }

        if (! $linked) {
            return Response::error("Milestone #{$milestoneId} wasn't linked: it isn't a milestone in the same project as goal #{$goalId}. Use findMilestones with the goal's project to see its milestones.");
        }

        return Response::text("Milestone #{$milestoneId} is linked to goal #{$goalId}.");
    }
}

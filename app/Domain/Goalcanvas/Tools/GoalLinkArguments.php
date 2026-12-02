<?php

namespace Leantime\Domain\Goalcanvas\Tools;

use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Domain\Goalcanvas\Services\Goalcanvas;

/**
 * The parentGoalId and childLinking arguments of createGoal and editGoal. They map to a
 * goal's `kpi` column (the goal it rolls up to) and its `setting` column (whether goals in
 * child projects can roll up to it).
 */
final class GoalLinkArguments
{
    public const PARENT_GOAL_DESCRIPTION = 'ID of a goal in the parent program that this goal rolls up to. It must be one of the goals getParentKPIs returns for this goal\'s project.';

    public const CHILD_LINKING_DESCRIPTION = 'Whether goals in child projects can roll up to this goal: "linkonly" (they can link to it; it keeps its own current value), "linkAndReport" (they can link to it, and its current value becomes the sum of theirs) or "nolink".';

    /**
     * Turn the arguments into the columns to write.
     *
     * @param  array<string, mixed>  $arguments  Tool arguments
     * @param  callable(): int  $projectId  Resolves the goal's project. Called only when a parent goal is given; throws AuthorizationException when the goal or board is unknown or not visible.
     * @return array<string, mixed>|string The `kpi`/`setting` columns to write, or an error message for the AI.
     *
     * @throws AuthorizationException
     */
    public static function columns(array $arguments, Goalcanvas $goals, callable $projectId): array|string
    {
        $columns = [];

        $childLinking = $arguments['childLinking'] ?? null;
        if ($childLinking !== null) {
            if (! is_string($childLinking) || ! in_array($childLinking, $goals->reportingSettings, true)) {
                return 'childLinking must be one of: '.implode(', ', $goals->reportingSettings).'.';
            }
            $columns['setting'] = $childLinking;
        }

        $parentGoalId = $arguments['parentGoalId'] ?? null;
        if ($parentGoalId === null) {
            return $columns;
        }

        $parentGoalId = is_scalar($parentGoalId) ? filter_var($parentGoalId, FILTER_VALIDATE_INT) : false;
        if ($parentGoalId === false || $parentGoalId < 0) {
            return 'parentGoalId must be a goal ID, or 0 to remove the link.';
        }

        if ($parentGoalId === 0) {
            $columns['kpi'] = null;

            return $columns;
        }

        $project = $projectId();
        if (! $goals->isLinkableParentGoal($project, $parentGoalId)) {
            // Same message whether the goal is missing, in another program or not linkable,
            // so it doesn't reveal goals the caller can't see.
            return "Goal {$parentGoalId} can't be this goal's parent. A goal can only roll up to a goal in its parent program that allows linking. Call getParentKPIs with projectId {$project} to list them.";
        }

        $columns['kpi'] = $parentGoalId;

        return $columns;
    }
}

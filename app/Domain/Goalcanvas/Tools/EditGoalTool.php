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
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Domain\Goalcanvas\Services\Goalcanvas;

/**
 * Update an existing goal.
 */
#[IsReadOnly(false)]
#[IsDestructive(true)]
#[IsIdempotent]
#[IsOpenWorld(false)]
class EditGoalTool extends Tool
{
    public function __construct(
        private Goalcanvas $goalcanvasService,
    ) {}

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()
                ->description('ID of the goal to update.')
                ->required(),
            'title' => $schema->string()
                ->description('Updated title of the goal.'),
            'description' => $schema->string()
                ->description('Updated description of what the goal is measuring.'),
            'startValue' => $schema->number()
                ->description('Updated starting value for the goal metric.'),
            'currentValue' => $schema->number()
                ->description('Updated current value of the goal metric.'),
            'endValue' => $schema->number()
                ->description('Updated target value for the goal metric.'),
            'startDate' => $schema->string()
                ->description('Updated start date: YYYY-MM-DD (the start of that day in the user\'s timezone) or an ISO8601 date and time.'),
            'endDate' => $schema->string()
                ->description('Updated end date: YYYY-MM-DD (the end of that day in the user\'s timezone) or an ISO8601 date and time.'),
            'milestoneId' => $schema->integer()
                ->description('Updated ID of a milestone to attach to this goal.'),
            'metricType' => $schema->string()
                ->description('Updated type of metric (e.g., "percent", "currency", "number").'),
            'status' => $schema->string()
                ->description('Updated status of the goal (e.g., "status_ontrack", "status_atrisk", "status_miss").'),
            'parentGoalId' => $schema->integer()
                ->description(GoalLinkArguments::PARENT_GOAL_DESCRIPTION.' Use 0 to remove the link.'),
            'childLinking' => $schema->string()
                ->enum(['linkonly', 'linkAndReport', 'nolink'])
                ->description(GoalLinkArguments::CHILD_LINKING_DESCRIPTION),
        ];
    }

    public function name(): string
    {
        return 'editGoal';
    }

    public function title(): string
    {
        return 'Edit Goal';
    }

    public function description(): string
    {
        return 'Updates an existing goal with the specified details.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $arguments = $request->all();

        $id = (int) ($arguments['id'] ?? 0);
        if ($id <= 0) {
            return Response::error('A valid goal id is required.');
        }

        $optionalFields = [
            'title', 'description', 'startValue', 'currentValue', 'endValue',
            'startDate', 'endDate', 'milestoneId', 'metricType', 'status',
        ];

        $params = [];
        foreach ($optionalFields as $field) {
            $value = $arguments[$field] ?? null;
            if ($value !== null) {
                $params[$field] = $value;
            }
        }

        try {
            $link = GoalLinkArguments::columns($arguments, $this->goalcanvasService, function () use ($id): int {
                $goal = $this->goalcanvasService->getGoalItem($id);
                if (! is_array($goal)) {
                    throw new AuthorizationException;
                }

                return (int) $goal['projectId'];
            });
            if (is_string($link)) {
                return Response::error($link);
            }
            $params += $link;

            if ($params === []) {
                return Response::error('Provide at least one field to update.');
            }

            $updated = $this->goalcanvasService->patchGoalItem($id, $params);
        } catch (AuthorizationException) {
            // Unknown, foreign, or unauthorized goal id — one message for all three, so the
            // response does not leak whether a goal id exists in another project.
            return Response::error("Goal with ID {$id} not found.");
        } catch (ValidationException $e) {
            return Response::error($e->getClientMessage());
        }

        if ($updated) {
            return Response::text('Goal updated successfully.');
        }

        return Response::error('Failed to update goal.');
    }
}

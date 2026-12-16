<?php

namespace Leantime\Domain\Goalcanvas\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Domain\Goalcanvas\Services\Goalcanvas;

/**
 * Create a new goal.
 */
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class CreateGoalTool extends Tool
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
            'title' => $schema->string()
                ->description('The goal as an outcome statement, e.g. "Increase early-detection screenings". NOT the metric — must differ from description.')
                ->required(),
            'description' => $schema->string()
                ->description('The metric being tracked, e.g. "Screenings at clinic walk-ins" (shown as "What are you tracking?"). Must differ from the title.')
                ->required(),
            'startValue' => $schema->number()
                ->description('Starting value for the goal metric.')
                ->required(),
            'currentValue' => $schema->number()
                ->description('Current value of the goal metric.')
                ->required(),
            'endValue' => $schema->number()
                ->description('Target value for the goal metric.')
                ->required(),
            'canvasId' => $schema->integer()
                ->description('Canvas ID this goal belongs to.')
                ->required(),
            'startDate' => $schema->string()
                ->description('Start date: YYYY-MM-DD (the start of that day in the user\'s timezone) or an ISO8601 date and time.'),
            'endDate' => $schema->string()
                ->description('End date: YYYY-MM-DD (the end of that day in the user\'s timezone) or an ISO8601 date and time.'),
            'milestoneId' => $schema->integer()
                ->description('ID of a milestone to attach to this goal.'),
            'metricType' => $schema->string()
                ->description('Type of metric (e.g., "percent", "currency", "number").'),
            'status' => $schema->string()
                ->description('Status of the goal (e.g., "status_ontrack", "status_atrisk", "status_miss").'),
            'parentGoalId' => $schema->integer()
                ->description(GoalLinkArguments::PARENT_GOAL_DESCRIPTION),
            'childLinking' => $schema->string()
                ->enum(['linkonly', 'linkAndReport', 'nolink'])
                ->description(GoalLinkArguments::CHILD_LINKING_DESCRIPTION),
        ];
    }

    public function name(): string
    {
        return 'createGoal';
    }

    public function title(): string
    {
        return 'Create Goal';
    }

    public function description(): string
    {
        return 'Creates a new goal with the specified details.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $arguments = $request->all();

        $missing = self::missingText($arguments);
        if ($missing !== null) {
            return Response::error($missing);
        }

        $values = [
            'title' => $arguments['title'],
            'description' => $arguments['description'],
            'box' => 'goal',
            'author' => session('userdata.id'),
            'canvasId' => (int) ($arguments['canvasId'] ?? 0),
            'startValue' => ($arguments['startValue'] ?? null),
            'currentValue' => ($arguments['currentValue'] ?? null),
            'endValue' => ($arguments['endValue'] ?? null),
            'metricType' => ($arguments['metricType'] ?? 'number'),
            'status' => ($arguments['status'] ?? 'status_ontrack'),
        ];

        $startDate = ($arguments['startDate'] ?? null);
        if ($startDate !== null) {
            $values['startDate'] = $startDate;
        }

        $endDate = ($arguments['endDate'] ?? null);
        if ($endDate !== null) {
            $values['endDate'] = $endDate;
        }

        $milestoneId = ($arguments['milestoneId'] ?? null);
        if ($milestoneId !== null) {
            $values['milestoneId'] = $milestoneId;
        }

        try {
            $link = GoalLinkArguments::columns($arguments, $this->goalcanvasService, function () use ($values): int {
                $board = $this->goalcanvasService->getSingleCanvas($values['canvasId']);
                if (! is_array($board)) {
                    throw new AuthorizationException;
                }

                return (int) $board['projectId'];
            });
            if (is_string($link)) {
                return Response::error($link);
            }

            $goalId = $this->goalcanvasService->createGoal($values + $link);
        } catch (AuthorizationException) {
            // Unknown, foreign, or unauthorized board — one message for all three.
            return Response::error("Goal board with ID {$values['canvasId']} not found.");
        } catch (ValidationException $e) {
            return Response::error($e->getClientMessage());
        }

        if ($goalId) {
            return Response::text("Goal created successfully with ID: {$goalId}");
        }

        return Response::error('Failed to create goal. Please check the provided information.');
    }

    /**
     * The refusal for a missing or empty title or description, or null when both are given.
     * Both are required: the title is the goal and the description is what it tracks.
     *
     * @param  array<string, mixed>  $arguments  The tool arguments.
     */
    private static function missingText(array $arguments): ?string
    {
        if (! self::hasText($arguments['title'] ?? null)) {
            return 'Give title: the goal as an outcome, e.g. "Increase early-detection screenings".';
        }

        if (! self::hasText($arguments['description'] ?? null)) {
            return 'Give description: what you\'re tracking, e.g. "Screenings at clinic walk-ins".';
        }

        return null;
    }

    /**
     * Whether a value is a string with something other than whitespace in it.
     */
    private static function hasText(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '';
    }
}

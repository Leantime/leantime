<?php

namespace Leantime\Domain\Goalcanvas\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Domain\Goalcanvas\Services\Goalcanvas;

/**
 * Get all goals for a project.
 */
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class GetAllGoalsTool extends Tool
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
            'projectId' => $schema->integer()
                ->description('Project ID to get goals for.')
                ->required(),
            'boardId' => $schema->integer()
                ->description('Specific goal board ID to filter by.'),
        ];
    }

    public function name(): string
    {
        return 'getAllGoals';
    }

    public function title(): string
    {
        return 'Get All Goals';
    }

    public function description(): string
    {
        return 'Lists a project\'s goal boards, empty ones too, with how many goals each has, then its goals, each with its progress towards the target (from its start, current and target values, as on the goal board) and its linked milestones. Check the boards before making a new one with createGoalboard.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $arguments = $request->all();

        $projectId = (int) ($arguments['projectId'] ?? 0);
        $boardId = ($arguments['boardId'] ?? null);

        $boards = $projectId > 0 ? $this->goalcanvasService->getGoalBoards($projectId) : [];
        $goals = $this->goalcanvasService->pollGoals($projectId, $boardId);

        // The boards come first, empty ones too: without them an assistant sees "no goals" on a
        // project with an empty board and makes a second one.
        $response = "## Goal boards\n";
        foreach ($boards as $board) {
            $count = (int) ($board['boxItems'] ?? 0);
            $response .= '- Board '.(int) $board['id'].': '.Str::sanitizeForLLM((string) $board['title'], true)
                .' ('.$count.' '.($count === 1 ? 'goal' : 'goals').")\n";
        }
        if ($boards === []) {
            $response .= "No goal boards in project {$projectId}.\n";
        }

        if (empty($goals)) {
            return Response::text($response."\n## Goals\nNo goals found for project ID: {$projectId}");
        }

        // Milestone links come from the tracked_by edge model (many-to-many),
        // hydrated in ONE batched call — the legacy milestoneId column goes
        // stale after edits and misses every link beyond the first.
        $milestonesByGoal = $this->goalcanvasService->getMilestonesForGoals(
            array_map(static fn (array $g): int => (int) $g['id'], $goals)
        );

        $response .= "\n## Goals\n";
        foreach ($goals as $goal) {
            $milestones = array_map(
                static fn (array $m): string => ($m['headline'] ?? '').' ('.((int) ($m['percentDone'] ?? 0)).'%)',
                $milestonesByGoal[(int) $goal['id']] ?? []
            );
            $result = [
                'id' => $goal['id'],
                'title' => Str::sanitizeForLLM($goal['title']),
                'description' => Str::sanitizeForLLM($goal['description']),
                'startValue' => $goal['startValue'],
                'currentValue' => $goal['currentValue'],
                'endValue' => $goal['endValue'],
                'progress' => ((int) round((float) ($goal['goalProgress'] ?? 0))).'%',
                'metricType' => $goal['metricType'],
                'canvasId' => $goal['canvasId'],
                'milestones' => $milestones !== [] ? Str::sanitizeForLLM(implode('; ', $milestones)) : 'None',
                'startDate' => $goal['startDate'],
                'endDate' => $goal['endDate'],
                'status' => $goal['status'],
                'setting' => $goal['setting'],
            ];
            $response .= Str::toMarkdown($result)."\n";
        }

        return Response::text($response);
    }
}

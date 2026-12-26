<?php

namespace Leantime\Domain\Tickets\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Core\Exceptions\Contracts\LeantimeExceptionInterface;
use Leantime\Domain\Tickets\Services\Tickets;

/**
 * Create multiple milestones for a project in a single operation.
 */
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class AddMilestonesForProjectTool extends Tool
{
    public function __construct(
        private readonly Tickets $ticketsService,
    ) {}

    /**
     * Get the tool name.
     */
    public function name(): string
    {
        return 'addMilestonesForProject';
    }

    /**
     * Get the tool's display title.
     */
    public function title(): string
    {
        return 'Add Milestones For Project';
    }

    /**
     * Get the tool description.
     */
    public function description(): string
    {
        return 'Creates multiple milestones for a project in a single operation. This is the primary tool for project setup and should be used instead of multiple addMilestone calls. Each milestone needs headline, editFrom and editTo, and can have color and dependentMilestone. Much more efficient than individual milestone creation for project planning phases.';
    }

    /**
     * Define the tool input schema.
     *
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'projectId' => $schema->integer()
                ->description('Project ID where milestones will be created.')
                ->required(),
            'editorId' => $schema->integer()
                ->description('The user who owns these milestones, someone on the project team. Left out, it is you.'),
            'milestones' => $schema->array()->items($schema->object())
                ->description('Array of milestone definitions. Each element contains headline, editFrom (ISO8601) and editTo (ISO8601), and optionally color (hex; left out, the theme\'s milestone colour) and dependentMilestone (ID). Example: [{"headline": "Phase 1", "color": "#FF0000", "editFrom": "2024-01-01T09:00:00Z", "editTo": "2024-01-31T17:00:00Z"}]')
                ->required(),
        ];
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $arguments = $request->all();

        $projectId = (int) ($arguments['projectId'] ?? 0);
        $editorId = isset($arguments['editorId']) ? (int) $arguments['editorId'] : null;
        $milestones = ($arguments['milestones'] ?? []);

        $results = [];
        $successCount = 0;
        $failureCount = 0;

        foreach ($milestones as $milestoneData) {
            try {
                if (! isset($milestoneData['headline']) || ! isset($milestoneData['editFrom']) || ! isset($milestoneData['editTo'])) {
                    $failureCount++;
                    $results[] = [
                        'headline' => $milestoneData['headline'] ?? 'Unknown',
                        'status' => 'error',
                        'message' => 'Missing required fields (headline, editFrom, editTo)',
                    ];

                    continue;
                }

                $params = [
                    'headline' => $milestoneData['headline'],
                    'projectId' => $projectId,
                    'dependentMilestone' => $milestoneData['dependentMilestone'] ?? null,
                    'tags' => (string) ($milestoneData['color'] ?? ''),
                    'editFrom' => $milestoneData['editFrom'],
                    'editTo' => $milestoneData['editTo'],
                    'origin' => 'mcp',
                ];
                // No owner: quickAddMilestone() makes the caller the owner.
                if ($editorId !== null) {
                    $params['editorId'] = $editorId;
                }

                $result = $this->ticketsService->quickAddMilestone($params);

                if ($result) {
                    $successCount++;
                    $results[] = [
                        'headline' => $milestoneData['headline'],
                        'status' => 'success',
                        'id' => $result,
                    ];
                } else {
                    $failureCount++;
                    $results[] = [
                        'headline' => $milestoneData['headline'],
                        'status' => 'error',
                        'message' => 'Failed to create milestone',
                    ];
                }
            } catch (LeantimeExceptionInterface $e) {
                $failureCount++;
                $results[] = [
                    'headline' => $milestoneData['headline'] ?? 'Unknown',
                    'status' => 'error',
                    'message' => ToolErrorMessage::for($e),
                ];
            } catch (\Exception $e) {
                $failureCount++;
                $results[] = [
                    'headline' => $milestoneData['headline'] ?? 'Unknown',
                    'status' => 'error',
                    'message' => $e->getMessage(),
                ];
            }
        }

        return Response::text(
            "Milestone creation completed. Success: {$successCount}, Failed: {$failureCount}\n\n".
            Str::toMarkdown($results)
        );
    }
}

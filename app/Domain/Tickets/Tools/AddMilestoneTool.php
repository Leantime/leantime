<?php

namespace Leantime\Domain\Tickets\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Core\Exceptions\Contracts\LeantimeExceptionInterface;
use Leantime\Domain\Tickets\Services\Tickets;

/**
 * Add a new milestone to a project.
 */
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class AddMilestoneTool extends Tool
{
    public function __construct(
        private readonly Tickets $ticketsService,
    ) {}

    /**
     * Get the tool name.
     */
    public function name(): string
    {
        return 'addMilestone';
    }

    /**
     * Get the tool's display title.
     */
    public function title(): string
    {
        return 'Add Milestone';
    }

    /**
     * Get the tool description.
     */
    public function description(): string
    {
        return 'Adds a new milestone to the project. Milestones are used as hierarchical element to group tasks.';
    }

    /**
     * Define the tool input schema.
     *
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'headline' => $schema->string()
                ->description('Title of the milestone.')
                ->required(),
            'color' => $schema->string()
                ->description('The milestone\'s colour as a hex code, for example #1b75bb. Left out, it takes the theme\'s milestone colour.'),
            'editFrom' => $schema->string()
                ->description('Start date of the milestone in ISO8601 format (example: 2024-04-30T15:00:00-04:00).')
                ->required(),
            'editTo' => $schema->string()
                ->description('End date of the milestone in ISO8601 format (example: 2024-04-30T15:00:00-04:00).')
                ->required(),
            'projectId' => $schema->integer()
                ->description('Project ID.')
                ->required(),
            'editorId' => $schema->integer()
                ->description('The user who owns the milestone, someone on the project team. Left out, it is you.'),
            'dependentMilestone' => $schema->integer()
                ->description('Dependent milestone ID.'),
        ];
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $arguments = $request->all();

        $params = [
            'headline' => $arguments['headline'],
            'projectId' => (int) ($arguments['projectId'] ?? 0),
            'dependentMilestone' => ($arguments['dependentMilestone'] ?? null),
            // No colour: the milestone shows the theme's colour, as when none is picked on the web.
            'tags' => (string) ($arguments['color'] ?? ''),
            'editFrom' => $arguments['editFrom'],
            'editTo' => $arguments['editTo'],
            'origin' => 'mcp',
        ];
        // No owner: quickAddMilestone() makes the caller the owner.
        if (isset($arguments['editorId'])) {
            $params['editorId'] = (int) $arguments['editorId'];
        }

        try {
            $result = $this->ticketsService->quickAddMilestone($params);
        } catch (LeantimeExceptionInterface $e) {
            return Response::error(ToolErrorMessage::for($e));
        }

        if ($result) {
            return Response::text("Milestone created successfully with ID: {$result}");
        }

        return Response::error('Failed to create milestone.');
    }
}

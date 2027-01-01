<?php

namespace Leantime\Domain\Projects\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Core\Exceptions\Contracts\LeantimeExceptionInterface;
use Leantime\Domain\Modulemanager\Services\Modulemanager;
use Leantime\Domain\Projects\Services\Projects;

/**
 * Updates an existing project with the specified details.
 */
#[IsReadOnly(false)]
#[IsDestructive(true)]
#[IsIdempotent]
#[IsOpenWorld(false)]
class EditProjectTool extends Tool
{
    public function __construct(
        private readonly Projects $projectService,
        private readonly Modulemanager $moduleManager,
    ) {}

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()
                ->description('ID of the project to update.')
                ->required(),
            'name' => $schema->string()
                ->description('Name of the project.'),
            'details' => $schema->string()
                ->description('Project description.'),
            'clientId' => $schema->integer()
                ->description('ID of an existing client for this project. Never guess it: an ID no client has is refused.'),
            'start' => $schema->string()
                ->description('Start date: YYYY-MM-DD (that day in the user\'s timezone) or an ISO8601 date and time.'),
            'end' => $schema->string()
                ->description('End date: YYYY-MM-DD (that day in the user\'s timezone) or an ISO8601 date and time.'),
            'hourBudget' => $schema->integer()
                ->description('Hour budget for the project.'),
            'dollarBudget' => $schema->integer()
                ->description('Money budget for the project, as a whole number (the app calls it Budget Cost).'),
            'state' => $schema->integer()
                ->description('Project state (0=open, 1=closed).'),
            'parent' => $schema->integer()
                ->description('ID of the parent program or plan (only works if PgmPro plugin is active).'),
        ];
    }

    public function name(): string
    {
        return 'editProject';
    }

    public function title(): string
    {
        return 'Edit Project';
    }

    public function description(): string
    {
        return 'Updates an existing project with the specified details.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $arguments = $request->all();

        $id = (int) ($arguments['id'] ?? 0);

        // Get current project to ensure it exists
        $currentProject = $this->projectService->getProject($id);
        if (! $currentProject) {
            return Response::error('Project not found.');
        }

        // Only the fields given: editProject() keeps the stored value of every field not sent.
        $values = [];
        foreach (['name', 'details', 'clientId', 'start', 'end', 'hourBudget', 'dollarBudget', 'state'] as $field) {
            if (($arguments[$field] ?? null) !== null) {
                $values[$field] = $arguments[$field];
            }
        }

        // Check if PgmPro plugin is active and parent is specified
        $parent = ($arguments['parent'] ?? null);
        if ($parent !== null && $this->moduleManager->isModuleAvailable('pgmPro')) {
            $values['parent'] = $parent;
        }

        // If no values were provided, return early
        if ($values === []) {
            return Response::text('No changes provided for the project.');
        }

        // A client id no client has is refused with a message the assistant can act on.
        try {
            $this->projectService->editProject($values, $id);
        } catch (LeantimeExceptionInterface $e) {
            return Response::error($e->getClientMessage());
        }

        return Response::text('Project updated successfully.');
    }
}

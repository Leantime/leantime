<?php

namespace Leantime\Domain\Projects\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Core\Exceptions\Contracts\LeantimeExceptionInterface;
use Leantime\Domain\Modulemanager\Services\Modulemanager;
use Leantime\Domain\Projects\Services\Projects;

/**
 * Creates a new project with the specified details.
 */
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class AddProjectTool extends Tool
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
            'name' => $schema->string()
                ->description('Name of the project.')
                ->required(),
            'clientId' => $schema->integer()
                ->description('ID of an existing client for this project. Never guess it: an ID no client has is refused. Leave it out to use the organization\'s default client (set in Company settings; no client if none is set).'),
            'details' => $schema->string()
                ->description('Project description.'),
            'start' => $schema->string()
                ->description('Start date: YYYY-MM-DD (that day in the user\'s timezone) or an ISO8601 date and time.'),
            'end' => $schema->string()
                ->description('End date: YYYY-MM-DD (that day in the user\'s timezone) or an ISO8601 date and time.'),
            'hourBudget' => $schema->integer()
                ->description('Hour budget for the project.'),
            'dollarBudget' => $schema->integer()
                ->description('Money budget for the project, as a whole number (the app calls it Budget Cost).'),
            'parent' => $schema->integer()
                ->description('ID of the parent program or plan (only works if PgmPro plugin is active).'),
        ];
    }

    public function name(): string
    {
        return 'addProject';
    }

    public function title(): string
    {
        return 'Add Project';
    }

    public function description(): string
    {
        return 'Creates a new project with the specified details.'.
            ' Before creating it, ask the person whether the project is for a client. If it is, pass that client\'s ID.'.
            ' If not, leave clientId out: the project goes under the organization\'s default client, or no client if none is set.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $arguments = $request->all();

        $values = [
            'name' => $arguments['name'] ?? null,
            'details' => ($arguments['details'] ?? ''),
            // Passed as given so the service can check it; left out, addProject() uses the default client.
            'clientId' => $arguments['clientId'] ?? null,
            'hourBudget' => ($arguments['hourBudget'] ?? null),
            'dollarBudget' => ($arguments['dollarBudget'] ?? null),
            'start' => ($arguments['start'] ?? null),
            'end' => ($arguments['end'] ?? null),
        ];

        // Check if PgmPro plugin is active and parent is specified
        $parent = ($arguments['parent'] ?? null);
        if ($parent && $this->moduleManager->isModuleAvailable('pgmPro')) {
            $values['parent'] = $parent;
        }

        // A client id no client has is refused with a message the assistant can act on.
        try {
            $projectId = $this->projectService->addProject($values);
        } catch (LeantimeExceptionInterface $e) {
            return Response::error($e->getClientMessage());
        }

        if ($projectId) {
            return Response::text("Project created successfully with ID: $projectId");
        }

        return Response::error('Failed to create project. Please check the provided information.');
    }
}

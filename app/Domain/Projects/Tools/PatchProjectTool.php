<?php

namespace Leantime\Domain\Projects\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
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
 * Updates specific fields of an existing project.
 */
#[IsReadOnly(false)]
#[IsDestructive(true)]
#[IsIdempotent]
#[IsOpenWorld(false)]
class PatchProjectTool extends Tool
{
    /** The fields this tool changes, the same ones editProject takes. */
    private const FIELDS = ['name', 'details', 'clientId', 'start', 'end', 'hourBudget', 'dollarBudget', 'state', 'parent'];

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
            'params' => $schema->object()
                ->description('Key-value pairs of fields to update. Example: {"name": "New name", "state": 0}. Fields: '.implode(', ', self::FIELDS).'.')
                ->required(),
        ];
    }

    public function name(): string
    {
        return 'patchProject';
    }

    public function title(): string
    {
        return 'Patch Project';
    }

    public function description(): string
    {
        return 'Updates specific fields of an existing project.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $arguments = $request->all();

        $id = (int) ($arguments['id'] ?? 0);
        $params = ($arguments['params'] ?? null);

        // Get current project to ensure it exists
        $currentProject = $this->projectService->getProject($id);
        if (! $currentProject) {
            return Response::error('Project not found.');
        }

        // One object wrapped in a list is read as that object (AI sometimes does this).
        if (is_array($params) && count($params) === 1 && is_array($params[0] ?? null)) {
            $params = $params[0];
        }

        if (! is_array($params)) {
            return Response::error('The params parameter is not a valid object. Please provide an object of key-value pairs.');
        }

        // A field this tool doesn't change is refused by name, and nothing is saved.
        $unknown = array_diff(array_map(strval(...), array_keys($params)), self::FIELDS);
        if ($unknown !== []) {
            return Response::error(
                'Nothing was changed. patchProject can\'t change: '.Str::sanitizeForLLM(implode(', ', $unknown), true)
                .'. It takes: '.implode(', ', self::FIELDS).'. Other project settings are changed in Leantime itself.'
            );
        }

        // Handle parent field if PgmPro plugin is active
        if (isset($params['parent']) && ! $this->moduleManager->isModuleAvailable('pgmPro')) {
            unset($params['parent']);
        }

        if ($params === []) {
            return Response::text('No changes provided for the project.');
        }

        // A date that can't be read is refused with a message the assistant can act on.
        try {
            $result = $this->projectService->patch($id, $params);
        } catch (LeantimeExceptionInterface $e) {
            return Response::error($e->getClientMessage());
        }

        if ($result) {
            return Response::text('Project updated successfully.');
        }

        return Response::error('Failed to update project. Please check the provided information.');
    }
}

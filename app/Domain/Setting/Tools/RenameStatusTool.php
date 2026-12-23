<?php

namespace Leantime\Domain\Setting\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Core\Exceptions\Contracts\LeantimeExceptionInterface;
use Leantime\Domain\Setting\Services\Setting;

/**
 * Renames one to-do status in a project. Wraps Setting::saveProjectLabel().
 */
#[IsReadOnly(false)]
#[IsDestructive(true)]
#[IsOpenWorld(false)]
class RenameStatusTool extends Tool
{
    public function __construct(
        private readonly Setting $settingService,
    ) {}

    /**
     * Get the tool name.
     */
    public function name(): string
    {
        return 'renameStatus';
    }

    /**
     * Get the tool's display title.
     */
    public function title(): string
    {
        return 'Rename Status';
    }

    /**
     * Get the tool description.
     */
    public function description(): string
    {
        return 'Renames one to-do status in a project, for example "Waiting for Approval" to "Submitted". Only that project changes; its to-dos keep their status. Find the status ID with getStatusLabels. Archived can\'t be renamed.';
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
                ->description('The project the status belongs to.')
                ->required(),
            'statusId' => $schema->integer()
                ->description('The status ID, from getStatusLabels.')
                ->required(),
            'name' => $schema->string()
                ->description('The new name, 1 to 100 characters.')
                ->required(),
        ];
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $projectId = (int) $request->get('projectId', 0);
        // Passed as given (as text), so the service refuses "not-a-status" or 2.5 instead of
        // renaming status 0 or 2.
        $raw = $request->get('statusId');
        $statusId = is_scalar($raw) && ! is_bool($raw) ? trim((string) $raw) : '';
        $name = (string) $request->get('name', '');

        try {
            $this->settingService->saveProjectLabel('ticketlabels', $statusId, $name, $projectId);
        } catch (LeantimeExceptionInterface $e) {
            return Response::error($e->getClientMessage());
        }

        return Response::text("Renamed status {$statusId} in project #{$projectId} to \"".trim(strip_tags($name)).'".');
    }
}

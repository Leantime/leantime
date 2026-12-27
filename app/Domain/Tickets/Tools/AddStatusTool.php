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
 * Adds one to-do status to a project. Wraps Tickets::addStatusLabel().
 */
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class AddStatusTool extends Tool
{
    public function __construct(
        private readonly Tickets $ticketsService,
    ) {}

    /**
     * Get the tool name.
     */
    public function name(): string
    {
        return 'addStatus';
    }

    /**
     * Get the tool's display title.
     */
    public function title(): string
    {
        return 'Add Status';
    }

    /**
     * Get the tool description.
     */
    public function description(): string
    {
        return 'Adds a to-do status to one project, for example "Submitted" or "Awarded" in a grant applications project. Each project has its own statuses (see getStatusLabels); this adds one after the statuses of its group (an in-progress one goes before Done) and keeps the others in their order. Needs the right to edit projects.';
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
                ->description('The project to add the status to.')
                ->required(),
            'name' => $schema->string()
                ->description('What the status is called, 1 to 100 characters. Must not match one the project already has.')
                ->required(),
            'statusType' => $schema->string()
                ->enum(['NEW', 'INPROGRESS', 'DONE'])
                ->description('Which group it counts in: NEW (not started), INPROGRESS (being worked on, including blocked or waiting) or DONE (finished, for example Awarded or Declined). Default NEW.'),
            'colour' => $schema->string()
                ->enum(array_keys(Tickets::STATUS_COLOURS))
                ->description('The colour of the status. Default grey.'),
            'showOnBoard' => $schema->boolean()
                ->description('Whether it is a column on the kanban board. Default true.'),
        ];
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $projectId = (int) $request->get('projectId', 0);
        $name = (string) $request->get('name', '');

        try {
            $id = $this->ticketsService->addStatusLabel(
                $projectId,
                $name,
                (string) $request->get('statusType', 'NEW'),
                (string) $request->get('colour', 'grey'),
                // "false" or 0 means false; anything that isn't a yes or no keeps the default (on the board).
                filter_var($request->get('showOnBoard', true), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true,
            );
        } catch (LeantimeExceptionInterface $e) {
            return Response::error($e->getClientMessage());
        }

        return Response::text('Added the status "'.trim(strip_tags($name))."\" (status ID {$id}) to project #{$projectId}. Use that ID as a to-do's status.");
    }
}

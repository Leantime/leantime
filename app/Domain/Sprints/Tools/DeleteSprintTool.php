<?php

namespace Leantime\Domain\Sprints\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Core\Exceptions\Contracts\LeantimeExceptionInterface;
use Leantime\Domain\Sprints\Services\Sprints;

/**
 * Deletes a sprint; its to-dos stay, without a sprint. Wraps Sprints::deleteSprint() after
 * Sprints::getSprint() has found it.
 */
#[IsReadOnly(false)]
#[IsDestructive(true)]
#[IsOpenWorld(false)]
class DeleteSprintTool extends Tool
{
    public function __construct(
        private readonly Sprints $sprintsService,
    ) {}

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()
                ->description('ID of the sprint to delete.')
                ->required(),
            'confirm' => $schema->boolean()
                ->description('Whether the person has confirmed deleting this sprint. Without true, nothing is deleted.'),
        ];
    }

    public function name(): string
    {
        return 'deleteSprint';
    }

    public function title(): string
    {
        return 'Delete Sprint';
    }

    public function description(): string
    {
        return 'Deletes a sprint for good; it can\'t be undone. Its to-dos are kept and go back to no sprint. Nothing is deleted without confirm: true.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $id = filter_var($request->get('id'), FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);
        if ($id === null || $id <= 0) {
            return Response::error('Give id: the sprint to delete. getSprints lists them.');
        }

        if ($request->get('confirm') !== true) {
            return Response::error('Nothing was deleted. Ask the person to confirm, then call deleteSprint again with confirm: true.');
        }

        try {
            // deleteSprint() says nothing about an unknown id, so find the sprint first.
            $sprint = $this->sprintsService->getSprint($id);
            if (! $sprint) {
                return Response::error("There is no sprint with ID {$id}.");
            }

            $this->sprintsService->deleteSprint($id);
        } catch (LeantimeExceptionInterface $e) {
            return Response::error($e->getClientMessage());
        }

        return Response::text("Deleted sprint #{$id}. Its to-dos are kept, without a sprint.");
    }
}

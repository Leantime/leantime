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
 * One sprint and how it is going. Wraps Sprints::getSprint() and Sprints::getSprintBurndown().
 */
#[IsReadOnly]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class GetSprintTool extends Tool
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
                ->description('ID of the sprint.')
                ->required(),
        ];
    }

    public function name(): string
    {
        return 'getSprint';
    }

    public function title(): string
    {
        return 'Get Sprint';
    }

    public function description(): string
    {
        return 'One sprint: its dates, whether it is current, and how it is going (to-dos at the start, still open, and whether that is on track for an even pace).';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $id = filter_var($request->get('id'), FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);
        if ($id === null || $id <= 0) {
            return Response::error('Give id: the sprint. getSprints lists them.');
        }

        try {
            $sprint = $this->sprintsService->getSprint($id);
            $burndown = $sprint ? $this->sprintsService->getSprintBurndown($sprint) : false;
        } catch (LeantimeExceptionInterface $e) {
            return Response::error($e->getClientMessage());
        }

        if (! $sprint) {
            return Response::error("There is no sprint with ID {$id}.");
        }

        return Response::text(implode("\n", [
            SprintText::line($sprint).' · project '.(int) $sprint->projectId,
            SprintText::progress($sprint, $burndown ?: []),
        ]));
    }
}

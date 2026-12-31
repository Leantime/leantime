<?php

namespace Leantime\Domain\Comments\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Core\Exceptions\Contracts\LeantimeExceptionInterface;
use Leantime\Domain\Comments\Services\Comments;

/**
 * Records finished work as one summary comment. Wraps Comments::logWorkSummary().
 */
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsOpenWorld(true)]
class LogWorkSummaryTool extends Tool
{
    public function __construct(
        private readonly Comments $commentsService,
    ) {}

    /**
     * Get the tool name.
     */
    public function name(): string
    {
        return 'logWorkSummary';
    }

    /**
     * Get the tool's display title.
     */
    public function title(): string
    {
        return 'Log Work Summary';
    }

    /**
     * Get the tool description.
     */
    public function description(): string
    {
        return 'Records finished work as one comment, marked Summary, on a to-do, milestone or project: what changed, where the result is, and optionally how many minutes it took. The comment can notify the project.';
    }

    /**
     * Define the tool input schema.
     *
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'module' => $schema->string()
                ->enum(['ticket', 'project'])
                ->description('ticket for a to-do or milestone, project for the whole project.')
                ->required(),
            'entityId' => $schema->integer()
                ->description('The to-do, milestone or project ID.')
                ->required(),
            'summary' => $schema->string()
                ->description('What changed and where the result is (a link, a PR, a doc).')
                ->required(),
            'minutes' => $schema->integer()
                ->description('How long the work took, in minutes.'),
        ];
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $module = (string) $request->get('module', '');
        $entityId = (int) $request->get('entityId', 0);
        $minutes = $request->get('minutes');

        try {
            $recorded = $this->commentsService->logWorkSummary(
                $module,
                $entityId,
                (string) $request->get('summary', ''),
                $minutes === null || $minutes === '' ? null : (int) $minutes,
            );
        } catch (LeantimeExceptionInterface $e) {
            return Response::error($e->getClientMessage());
        }

        if (! $recorded) {
            return Response::error('The summary could not be saved. Nothing was recorded; try again.');
        }

        return Response::text("Summary recorded on {$module} #{$entityId} as comment #{$recorded}.");
    }
}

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
 * Records a decision made in the chat as one decision comment. Wraps Comments::logDecision().
 */
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsOpenWorld(true)]
class LogDecisionTool extends Tool
{
    public function __construct(
        private readonly Comments $commentsService,
    ) {}

    /**
     * Get the tool name.
     */
    public function name(): string
    {
        return 'logDecision';
    }

    /**
     * Get the tool's display title.
     */
    public function title(): string
    {
        return 'Log Decision';
    }

    /**
     * Get the tool description.
     */
    public function description(): string
    {
        return 'Records a decision in the decision log: one comment, marked Decision, on a to-do, milestone or project, with the question, every option that was on the table, the option picked and why. The comment can notify the project.';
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
            'question' => $schema->string()
                ->description('What had to be decided.')
                ->required(),
            'options' => $schema->array()
                ->items($schema->string())
                ->description('Every option that was on the table, each with what it would mean (1 to 10).')
                ->required(),
            'chosen' => $schema->string()
                ->description('The option picked.')
                ->required(),
            'reason' => $schema->string()
                ->description('Why it was picked.'),
        ];
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $module = (string) $request->get('module', '');
        $entityId = (int) $request->get('entityId', 0);
        $options = $request->get('options', []);

        try {
            $recorded = $this->commentsService->logDecision(
                $module,
                $entityId,
                (string) $request->get('question', ''),
                is_array($options) ? $options : [],
                (string) $request->get('chosen', ''),
                (string) $request->get('reason', ''),
            );
        } catch (LeantimeExceptionInterface $e) {
            return Response::error($e->getClientMessage());
        }

        if (! $recorded) {
            return Response::error('The decision could not be saved. Nothing was recorded; try again.');
        }

        return Response::text("Decision recorded on {$module} #{$entityId} as comment #{$recorded}.");
    }
}

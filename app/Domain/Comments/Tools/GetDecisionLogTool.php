<?php

namespace Leantime\Domain\Comments\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Core\Exceptions\Contracts\LeantimeExceptionInterface;
use Leantime\Core\Support\PeopleText;
use Leantime\Domain\Comments\Services\Comments;

/**
 * A project's decision log. Wraps Comments::getDecisionLog().
 */
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class GetDecisionLogTool extends Tool
{
    public function __construct(
        private readonly Comments $commentsService,
    ) {}

    /**
     * Get the tool name.
     */
    public function name(): string
    {
        return 'getDecisionLog';
    }

    /**
     * Get the tool's display title.
     */
    public function title(): string
    {
        return 'Get Decision Log';
    }

    /**
     * Get the tool description.
     */
    public function description(): string
    {
        return 'Returns a project\'s decision log, newest first: each decision recorded on the project or on one of its to-dos and milestones, with the question, the options, what was picked and why, who recorded it, when, and a link.';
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
                ->description('The project ID.')
                ->required(),
            'from' => $schema->string()
                ->description('Only decisions on or after this date. ISO 8601.'),
            'until' => $schema->string()
                ->description('Only decisions on or before this date. ISO 8601.'),
            'limit' => $schema->integer()
                ->description('Most decisions to return (1-200). Default 50.'),
        ];
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $projectId = (int) $request->get('projectId', 0);
        if ($projectId <= 0) {
            return Response::error('Give the project ID.');
        }

        try {
            $decisions = $this->commentsService->getDecisionLog(
                $projectId,
                $request->get('from'),
                $request->get('until'),
                (int) $request->get('limit', 50),
            );
        } catch (LeantimeExceptionInterface $e) {
            return Response::error($e->getClientMessage());
        }

        if ($decisions === []) {
            return Response::text("No decisions recorded in project #{$projectId}.");
        }

        $entries = array_map(function (array $decision): string {
            $on = $decision['module'] === 'ticket'
                ? 'to-do #'.$decision['entityId'].' '.$decision['entityHeadline']
                : 'the project';

            return Str::sanitizeForLLM("### {$decision['date']}, {$decision['author']}, on {$on}")."\n".PeopleText::wrap($decision['text'])."\nLink: {$decision['link']}";
        }, $decisions);

        // Decision text, headlines and names are text people typed.
        return Response::text("## Decision log for project #{$projectId}\n\n".implode("\n\n", $entries));
    }
}

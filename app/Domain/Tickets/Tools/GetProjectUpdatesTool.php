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
use Leantime\Domain\Tickets\Services\Standup;

/**
 * The project updates (posts on a project's overview) of a period, for summaries and "what was
 * decided this week".
 */
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class GetProjectUpdatesTool extends Tool
{
    public function __construct(
        private readonly Standup $standup,
    ) {}

    /**
     * Get the tool name.
     */
    public function name(): string
    {
        return 'getProjectUpdates';
    }

    /**
     * Get the tool's display title.
     */
    public function title(): string
    {
        return 'Get Project Updates';
    }

    /**
     * Get the tool description.
     */
    public function description(): string
    {
        return 'The project updates posted on a project in a period, newest first, as JSON: date, author, status (green, yellow or red) and text. Use it for decisions and news in a weekly summary. Default period: the last 7 days.';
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
                ->description('The project.')
                ->required(),
            'since' => $schema->string()
                ->description('Start of the period, ISO8601 in your timezone. Default: 7 days ago.'),
            'until' => $schema->string()
                ->description('End of the period, ISO8601 in your timezone. Default: now.'),
        ];
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $arguments = $request->all();

        try {
            $updates = $this->standup->getProjectUpdates(
                projectId: (int) ($arguments['projectId'] ?? 0),
                since: $arguments['since'] ?? null,
                until: $arguments['until'] ?? null,
            );
        } catch (LeantimeExceptionInterface $e) {
            return Response::error($e->getClientMessage());
        }

        if ($updates === []) {
            return Response::text('No project updates in this period.');
        }

        return Response::text(GetStandupTool::json($updates));
    }
}

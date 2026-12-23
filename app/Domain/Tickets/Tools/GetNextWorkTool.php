<?php

namespace Leantime\Domain\Tickets\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Core\Exceptions\Contracts\LeantimeExceptionInterface;
use Leantime\Domain\Tickets\Services\Tickets;

/**
 * The open to-dos to work on next, in order. Wraps Tickets::getNextWork().
 */
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class GetNextWorkTool extends Tool
{
    public function __construct(
        private readonly Tickets $ticketsService,
    ) {}

    /**
     * Get the tool name.
     */
    public function name(): string
    {
        return 'getNextWork';
    }

    /**
     * Get the tool's display title.
     */
    public function title(): string
    {
        return 'Get Next Work';
    }

    /**
     * Get the tool description.
     */
    public function description(): string
    {
        return 'Lists open to-dos in the order to work on them: to-dos in a milestone that is in progress first, then to-dos in progress, then the rest, each group by priority, effort and due date. Done to-dos and to-dos whose Work Start date is ahead are left out; blocked ones come last. Filter by project, by tag (an agent\'s tag is its queue) or by assignee.';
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
                ->description('Limit to one project. Omit for every project you can access.'),
            'tag' => $schema->string()
                ->description('Only to-dos with this tag, for example claude-docs. Several tags comma-separated match any of them.'),
            'userId' => $schema->integer()
                ->description('Only to-dos assigned to this user. 0 for yourself.'),
            'limit' => $schema->integer()
                ->min(1)
                ->max(50)
                ->description('How many to return (1-50). Default 10.'),
        ];
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $projectId = (int) $request->get('projectId', 0);
        $userId = $request->get('userId');
        $tag = $request->get('tag');

        try {
            $next = $this->ticketsService->getNextWork(
                projectId: $projectId > 0 ? $projectId : null,
                tag: is_string($tag) ? $tag : null,
                userId: $userId === null || $userId === '' ? null : (int) $userId,
                limit: (int) $request->get('limit', 10),
            );
        } catch (LeantimeExceptionInterface $e) {
            return Response::error($e->getClientMessage());
        }

        if ($next['items'] === []) {
            return Response::text('No open to-dos match.');
        }

        $lines = [];
        foreach ($next['items'] as $position => $item) {
            $details = array_filter([
                $item['reason'],
                $item['status'],
                $item['milestone'] !== null ? 'milestone "'.$item['milestone']['headline'].'"' : null,
                $item['priority'] !== null ? 'priority '.$item['priority'] : null,
                $item['effort'] !== null ? 'effort '.$item['effort'] : null,
                $item['dueDate'] !== null ? 'due '.$item['dueDate'] : null,
                $item['tags'] !== '' ? 'tags: '.str_replace(',', ', ', $item['tags']) : null,
            ]);
            $lines[] = ($position + 1).'. #'.$item['id'].' '.$item['headline'].' ('.$item['projectName'].'): '.implode('; ', $details);
        }

        $shown = count($next['items']);
        $more = $next['total'] > $shown ? " Showing the first {$shown} of {$next['total']}." : '';

        // Headlines, milestone names and tags are text people typed.
        return Response::text(Str::sanitizeForLLM("Next work, in order:{$more}\n".implode("\n", $lines)));
    }
}

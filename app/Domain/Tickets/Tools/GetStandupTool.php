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
use Leantime\Core\Support\PeopleText;
use Leantime\Domain\Tickets\Services\Standup;

/**
 * A project's standup or weekly summary in one call: done, open work by status, coming up,
 * overdue, milestones, project updates and time logged.
 */
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class GetStandupTool extends Tool
{
    public function __construct(
        private readonly Standup $standup,
    ) {}

    /**
     * Get the tool name.
     */
    public function name(): string
    {
        return 'getStandup';
    }

    /**
     * Get the tool's display title.
     */
    public function title(): string
    {
        return 'Get Project Standup';
    }

    /**
     * Get the tool description.
     */
    public function description(): string
    {
        return 'Everything for a project standup or weekly summary in one call. Returns JSON with: '
            .'done (to-dos moved to a Done status or added in one in the period, from the status history, with who closed them); '
            .'open (to-dos in in-progress statuses such as Blocked, In Progress and Waiting for Approval, grouped by status name, with assignee, hours logged and the latest comment with who wrote it and when; the comment may not say why something is blocked, so quote it and say no reason is recorded unless it gives one); '
            .'comingUp (open to-dos due in the 7 days after the period) and overdue; '
            .'milestones (not done, with progress and end date); '
            .'projectUpdates (posted in the period); '
            .'time (hours per person on the days of the period; scope "you" means only your own time is visible to you). '
            .'Latest comments are null and projectUpdates is empty when you can\'t view comments in the project. '
            .'For a daily standup leave since and until out (since = start of the previous working day). For a weekly summary, set since to Monday 00:00.';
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
                ->description('Start of the period, ISO8601 in your timezone. Default: start of the previous working day.'),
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
            $standup = $this->standup->getStandup(
                projectId: (int) ($arguments['projectId'] ?? 0),
                since: $arguments['since'] ?? null,
                until: $arguments['until'] ?? null,
            );
        } catch (LeantimeExceptionInterface $e) {
            return Response::error($e->getClientMessage());
        }

        return Response::text(self::json($standup));
    }

    /**
     * JSON with every string passed through the LLM sanitizer (to-do titles and comments are user
     * text), and comment and update text in a marked people-text block.
     */
    public static function json(array $data): string
    {
        array_walk_recursive($data, function (&$value, $key): void {
            if (is_string($value)) {
                $value = $key === 'text' ? PeopleText::wrap($value) : Str::sanitizeForLLM($value);
            }
        });

        return (string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}

<?php

namespace Leantime\Domain\Tickets\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Core\Exceptions\Contracts\LeantimeExceptionInterface;
use Leantime\Domain\Tickets\Services\Tickets;

/**
 * Add or remove single tags on one or more to-dos, keeping their other tags.
 * Wraps Tickets::changeTags() once per to-do.
 */
#[IsReadOnly(false)]
#[IsDestructive(true)]
#[IsIdempotent]
#[IsOpenWorld(false)]
class ChangeTaskTagsTool extends Tool
{
    public function __construct(
        private readonly Tickets $ticketsService,
    ) {}

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'ids' => $schema->array()
                ->items($schema->integer())
                ->description('IDs of the to-dos to change (from findTasks).')
                ->required(),
            'add' => $schema->array()
                ->items($schema->string())
                ->description('Tags to add. Tags a to-do already has are left as they are.'),
            'remove' => $schema->array()
                ->items($schema->string())
                ->description('Tags to remove, matched without regard to upper or lower case.'),
        ];
    }

    public function name(): string
    {
        return 'changeTaskTags';
    }

    public function title(): string
    {
        return 'Change Task Tags';
    }

    public function description(): string
    {
        return 'Adds or removes tags on one or more to-dos and keeps their other tags. Use this instead of editTask or bulkEditTasks for tags: those replace the whole tag list, so a tag someone added in the meantime would be lost. Returns each to-do\'s tags after the change.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $ids = $request->get('ids', []);
        // Whole positive numbers only: "abc" or 4.5 would otherwise be read as #0 or #4.
        $ids = is_array($ids)
            ? array_values(array_unique(array_filter(
                array_map(fn ($id) => is_bool($id) ? false : filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]), $ids),
                fn ($id): bool => $id !== false
            )))
            : [];
        if ($ids === []) {
            return Response::error('Give the IDs of the to-dos to change.');
        }

        $add = $request->get('add', []);
        $remove = $request->get('remove', []);

        $lines = [];
        $failed = 0;
        foreach ($ids as $id) {
            try {
                $tags = $this->ticketsService->changeTags($id, $add, $remove);
            } catch (LeantimeExceptionInterface $e) {
                $lines[] = "- #{$id}: not changed. ".ToolErrorMessage::for($e);
                $failed++;

                continue;
            }

            // Tags are text people typed, so they're cleaned like every other value shown to the model.
            $lines[] = "- #{$id}: ".($tags === [] ? 'no tags' : Str::sanitizeForLLM(implode(', ', $tags)));
        }

        $text = "Tags after the change:\n".implode("\n", $lines);

        return $failed === count($ids) ? Response::error($text) : Response::text($text);
    }
}

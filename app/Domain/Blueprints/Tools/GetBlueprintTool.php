<?php

namespace Leantime\Domain\Blueprints\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Leantime\Domain\Blueprints\Services\Blueprints;

/**
 * Shows one Blueprints board with its items, box by box. Wraps Blueprints::getBlueprint().
 */
#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class GetBlueprintTool extends Tool
{
    public function __construct(
        private Blueprints $blueprints,
    ) {}

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()
                ->description('Board ID.')
                ->required(),
        ];
    }

    public function name(): string
    {
        return 'getBlueprint';
    }

    public function title(): string
    {
        return 'Get Blueprint';
    }

    public function description(): string
    {
        return 'Shows one Blueprints board: its title and type, then each box with its items. '
            .'An item has an id, its text, a status, a "relates to" label, the type\'s text fields, its author, the number of comments and its dates (UTC). '
            .'Status and "relates to" show the name with the key in brackets.';
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $id = filter_var($request->get('id'), FILTER_VALIDATE_INT);
        $result = is_int($id) ? $this->blueprints->getBlueprint($id) : false;

        if ($result === false) {
            return Response::error('Board not found, or you can\'t view it.');
        }

        $type = $result['type'];
        $label = static fn (array $labels, string $key): string => $key === '' ? '' : (($labels[$key] ?? $key).' ('.$key.')');

        $text = '# '.Str::sanitizeForLLM($result['board']['title'], true)
            .' ('.$type['name'].', type '.$type['type'].', board '.$result['board']['id'].")\n";

        $byBox = [];
        foreach ($result['items'] as $item) {
            $byBox[$item['box']][] = $item;
        }

        // The type's boxes in their order, then any box the type no longer has.
        foreach (array_unique([...array_keys($type['boxes']), ...array_keys($byBox)]) as $box) {
            $text .= "\n## ".($type['boxes'][$box] ?? $box).' ('.$box.")\n";
            if (($byBox[$box] ?? []) === []) {
                $text .= "No items.\n";

                continue;
            }

            foreach ($byBox[$box] as $item) {
                $entry = ['id' => $item['id'], 'text' => $item['description']];
                if ($type['statuses'] !== []) {
                    $entry['status'] = $label($type['statuses'], $item['status']);
                }
                if ($type['relates'] !== []) {
                    $entry['relates to'] = $label($type['relates'], $item['relates']);
                }
                foreach ($type['fields'] as $field => $title) {
                    $entry[$title] = $item[$field] ?? '';
                }
                $entry['author'] = $item['author'];
                $entry['comments'] = $item['comments'];
                $entry['modified (UTC)'] = $item['modified'];

                $text .= Str::toMarkdown($entry)."\n\n";
            }
        }

        return Response::text($text);
    }
}

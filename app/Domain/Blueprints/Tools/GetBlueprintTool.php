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
use Leantime\Core\Support\PeopleText;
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
        private readonly Blueprints $blueprints,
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
            .'An item has an id, its title, a status, a "relates to" label, the type\'s text fields, its author, the number of comments and when it was created and last changed (UTC). '
            .'Boxes, statuses, "relates to" labels and text fields show their name with the key in brackets. Text fields hold the HTML people wrote.';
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
        // Box, status and relates keys are stored as sent (patchCanvasItem takes any string), so a
        // key the type doesn't have is cleaned like the text people wrote, name and key together.
        $clean = static fn (string $value): string => trim(Str::sanitizeForLLM($value, true));
        $label = static fn (array $labels, string $key): string => $key === '' ? '' : $clean(($labels[$key] ?? $key).' ('.$key.')');

        $text = '# '.Str::sanitizeForLLM($result['board']['title'], true)
            .' ('.$type['name'].', type '.$type['type'].', board '.$result['board']['id'].")\n";

        $byBox = [];
        foreach ($result['items'] as $item) {
            $byBox[$item['box']][] = $item;
        }

        // The type's boxes in their order, then any box the type no longer has.
        foreach (array_unique([...array_keys($type['boxes']), ...array_keys($byBox)]) as $box) {
            $text .= "\n## ".($label($type['boxes'], (string) $box) ?: 'No box')."\n";
            if (($byBox[$box] ?? []) === []) {
                $text .= "No items.\n";

                continue;
            }

            foreach ($byBox[$box] as $item) {
                $text .= '- Item '.$item['id'].': '.Str::sanitizeForLLM($item['description'], true)."\n";
                if ($type['statuses'] !== []) {
                    $text .= '  - Status: '.($label($type['statuses'], $item['status']) ?: 'none')."\n";
                }
                if ($type['relates'] !== []) {
                    $text .= '  - Relates to: '.($label($type['relates'], $item['relates']) ?: 'none')."\n";
                }
                // The type's text fields hold longer text people wrote: in a marked block, as the
                // other tools return descriptions and comments. Titles and names stay one line.
                foreach ($type['fields'] as $field => $title) {
                    $written = PeopleText::wrap((string) ($item[$field] ?? ''));
                    $text .= '  - '.$title.' ('.$field.'):'.($written === '' ? " empty\n" : "\n".$written."\n");
                }
                $text .= '  - By '.Str::sanitizeForLLM($item['author'], true).', '.$item['comments'].' comments, created '
                    .$item['created'].' UTC, changed '.$item['modified']." UTC\n";
            }
        }

        return Response::text($text);
    }
}
